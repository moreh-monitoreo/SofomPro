<?php

namespace App\Providers;

use Google\Cloud\Storage\StorageClient;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter;
use League\Flysystem\GoogleCloudStorage\UniformBucketLevelAccessVisibility;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Proveedor de timbrado de CFDI según la configuración (FacturaCenter por defecto)
        $this->app->bind(\App\Services\Cfdi\Pac::class, fn ($app) => config('promas.cfdi.pac') === 'facturapi'
            ? $app->make(\App\Services\Cfdi\FacturapiPac::class)
            : $app->make(\App\Services\Cfdi\FacturaCenterPac::class));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Contraseñas: al menos 12 caracteres con mayúsculas, minúsculas y números (alta, cambio y restablecimiento)
        Password::defaults(fn () => Password::min(12)->letters()->mixedCase()->numbers());

        // Bitácora de accesos: inicios de sesión, intentos fallidos, bloqueos, cierres y restablecimientos
        Event::subscribe(\App\Services\Auditing\AuthenticationAuditSubscriber::class);

        // /up (monitoreo de disponibilidad) responde 500 si la base de datos no contesta, no solo si PHP arranca
        Event::listen(DiagnosingHealth::class, function () {
            DB::connection()->getPdo();
            DB::select('select 1');
        });

        Storage::extend('gcs', function ($app, array $config) {
            $client = new StorageClient(array_filter([
                'projectId' => $config['project_id'] ?? null,
                'keyFile' => self::gcsCredentials($config['credentials'] ?? null),
            ]));

            // Los buckets de Firebase usan acceso uniforme: no se permiten ACL por archivo
            $adapter = new GoogleCloudStorageAdapter(
                $client->bucket($config['bucket']),
                $config['prefix'] ?? '',
                new UniformBucketLevelAccessVisibility(),
            );

            $disk = new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
            $disk->buildTemporaryUrlsUsing(
                fn ($path, $expiration, $options) => $adapter->temporaryUrl($path, $expiration, new Config($options))
            );

            return $disk;
        });
    }

    /** Acepta el JSON de la cuenta de servicio, el JSON en base64 o la ruta al archivo (absoluta o relativa al proyecto). */
    private static function gcsCredentials(?string $value): ?array
    {
        if (blank($value)) {
            return null;
        }

        $value = trim($value);
        $isPath = strlen($value) < 1024;
        $json = match (true) {
            str_starts_with($value, '{') => $value,
            $isPath && is_file($value) => file_get_contents($value),
            $isPath && is_file(base_path($value)) => file_get_contents(base_path($value)),
            default => base64_decode($value, true),
        };

        $credentials = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($credentials)) {
            throw new RuntimeException('FIREBASE_CREDENTIALS no contiene un JSON de cuenta de servicio válido.');
        }

        return $credentials;
    }
}
