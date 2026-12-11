<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Respaldo lógico de la base de datos (estructura + datos en SQL), comprimido y, si hay BACKUP_PASSWORD, cifrado con
 * AES-256. Se guarda en un disco privado (por defecto el de documentos, Firebase en producción), fuera del servidor
 * de la aplicación, y se borran los respaldos con más de BACKUP_KEEP_DAYS días.
 *
 *   php artisan backup:database                         # respalda
 *   php artisan backup:database --decrypt=archivo.enc   # descifra un respaldo descargado (deja el .sql.gz junto)
 *
 * Para restaurar: descifrar, `gunzip respaldo.sql.gz` y cargarlo con `mysql -u usuario -p base < respaldo.sql`.
 */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--decrypt= : Ruta local de un respaldo .enc para descifrarlo}';

    protected $description = 'Respalda la base de datos completa en el almacenamiento privado';

    private const MAGIC = 'SOFOMBK1';

    public function handle(): int
    {
        if ($file = $this->option('decrypt')) {
            return $this->decrypt($file);
        }

        $disk = $this->disk();
        $tmp = tempnam(sys_get_temp_dir(), 'bk');
        $gz = gzopen($tmp, 'wb6');
        if (! $gz) {
            throw new RuntimeException('No se pudo crear el archivo temporal del respaldo.');
        }

        try {
            $tables = $this->dump($gz);
        } finally {
            gzclose($gz);
        }

        $password = (string) config('backup.password');
        $payload = file_get_contents($tmp);
        @unlink($tmp);
        $extension = 'sql.gz';
        if ($password !== '') {
            $payload = $this->encrypt($payload, $password);
            $extension = 'sql.gz.enc';
        }

        $path = 'backups/'.now()->format('Y/m').'/db-'.now()->format('Ymd-His').'.'.$extension;
        $disk->put($path, $payload);
        $deleted = $this->prune($disk);

        AuditLogger::record('backup.created', after: [
            'path' => $path,
            'tables' => $tables,
            'bytes' => strlen($payload),
            'encrypted' => $password !== '',
            'pruned' => $deleted,
        ]);

        $this->info("Respaldo guardado en {$path} (".number_format(strlen($payload) / 1024, 1).' KB, '.$tables.' tablas).');
        if ($password === '') {
            $this->warn('El respaldo NO está cifrado: define BACKUP_PASSWORD para cifrarlo.');
        }

        return self::SUCCESS;
    }

    /** Disco donde se guardan los respaldos. Nunca el disco "public": sus archivos se pueden descargar desde el sitio. */
    private function disk(): Filesystem
    {
        $name = (string) (config('backup.disk') ?: config('filesystems.documents'));
        if ($name === 'public') {
            $name = 'local';
        }

        return Storage::disk($name);
    }

    /** Escribe estructura y datos de todas las tablas. Devuelve cuántas tablas respaldó. */
    private function dump($gz): int
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $pdo = $connection->getPdo();

        gzwrite($gz, '-- Respaldo de '.config('app.name').' generado el '.now()->toDateTimeString()." ({$driver})\n");
        if ($driver === 'mysql' || $driver === 'mariadb') {
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
        }

        $tables = match ($driver) {
            'mysql', 'mariadb' => array_map(fn ($row) => array_values((array) $row)[0], $connection->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")),
            'sqlite' => array_map(fn ($row) => $row->name, $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")),
            default => throw new RuntimeException("El respaldo no soporta la base {$driver}."),
        };

        $quote = fn (string $name) => $driver === 'sqlite' ? '"'.str_replace('"', '""', $name).'"' : '`'.str_replace('`', '``', $name).'`';

        foreach ($tables as $table) {
            $ddl = $driver === 'sqlite'
                ? $connection->selectOne('SELECT sql FROM sqlite_master WHERE type = ? AND name = ?', ['table', $table])->sql
                : array_values((array) $connection->selectOne('SHOW CREATE TABLE '.$quote($table)))[1];

            gzwrite($gz, "DROP TABLE IF EXISTS {$quote($table)};\n{$ddl};\n");

            $statement = $pdo->query('SELECT * FROM '.$quote($table));
            $batch = [];
            $columns = null;
            while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
                $columns ??= implode(', ', array_map($quote, array_keys($row)));
                $batch[] = '('.implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)).')';
                if (count($batch) === 200) {
                    gzwrite($gz, "INSERT INTO {$quote($table)} ({$columns}) VALUES\n".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO {$quote($table)} ({$columns}) VALUES\n".implode(",\n", $batch).";\n");
            }
            gzwrite($gz, "\n");
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 1;\n");
        }

        return count($tables);
    }

    private function encrypt(string $data, string $password): string
    {
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $password, $salt, 200000, 32, true);
        $cipher = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('No se pudo cifrar el respaldo.');
        }

        return self::MAGIC.$salt.$iv.$tag.$cipher;
    }

    private function decrypt(string $file): int
    {
        $password = (string) config('backup.password');
        $data = is_file($file) ? file_get_contents($file) : false;
        if ($data === false || ! str_starts_with($data, self::MAGIC)) {
            $this->error('El archivo no existe o no es un respaldo cifrado.');

            return self::FAILURE;
        }
        if ($password === '') {
            $this->error('Define BACKUP_PASSWORD con la contraseña con la que se cifró el respaldo.');

            return self::FAILURE;
        }

        $offset = strlen(self::MAGIC);
        $salt = substr($data, $offset, 16);
        $iv = substr($data, $offset + 16, 12);
        $tag = substr($data, $offset + 28, 16);
        $key = hash_pbkdf2('sha256', $password, $salt, 200000, 32, true);
        $plain = openssl_decrypt(substr($data, $offset + 44), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            $this->error('La contraseña no es correcta o el archivo está dañado.');

            return self::FAILURE;
        }

        $target = preg_replace('/\.enc$/', '', $file);
        file_put_contents($target, $plain);
        $this->info("Respaldo descifrado en {$target}");

        return self::SUCCESS;
    }

    /** Borra los respaldos más viejos que BACKUP_KEEP_DAYS. */
    private function prune(Filesystem $disk): int
    {
        $keepDays = (int) config('backup.keep_days', 30);
        if ($keepDays <= 0) {
            return 0;
        }
        $limit = now()->subDays($keepDays)->format('Ymd');
        $deleted = 0;

        foreach ($disk->allFiles('backups') as $path) {
            if (preg_match('/db-(\d{8})-\d{6}\.sql\.gz(\.enc)?$/', $path, $m) && $m[1] < $limit) {
                $disk->delete($path);
                $deleted++;
            }
        }

        return $deleted;
    }
}
