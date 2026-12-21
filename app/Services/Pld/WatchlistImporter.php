<?php

namespace App\Services\Pld;

use App\Models\WatchlistEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Carga de listas de personas sancionadas o bloqueadas:
 * - OFAC (lista SDN de EE. UU., solo personas físicas, con sus alias) y ONU (lista consolidada del Consejo de
 *   Seguridad): son públicas y se descargan solas.
 * - Lista 69-B del SAT (contribuyentes con operaciones inexistentes, presuntos y definitivos): pública, se descarga sola.
 * - Personas Bloqueadas de la UIF: el oficial de cumplimiento la sube en CSV (no es pública).
 * Cada carga reemplaza la lista anterior de la misma fuente.
 */
class WatchlistImporter
{
    /** Listas públicas que se descargan solas, con el método que las carga. */
    public const AUTOMATIC = ['OFAC' => 'importOfac', 'ONU' => 'importUn', 'SAT69B' => 'importSat69b'];

    /** Situaciones de la lista 69-B que siguen señaladas (normalizadas). */
    private const SAT_69B_LISTED = ['PRESUNTO', 'DEFINITIVO'];

    /** Actualiza las listas públicas si la última carga correcta es más vieja que refresh_hours. */
    public function refreshIfDue(): array
    {
        if (! config('promas.pld.auto_refresh', true)) {
            return [];
        }
        $hours = (int) config('promas.pld.refresh_hours', 20);
        $results = [];
        foreach (self::AUTOMATIC as $source => $method) {
            $last = DB::table('watchlist_imports')->where('source', $source)->where('status', 'ok')->max('created_at');
            if ($last && now()->diffInHours($last, true) < $hours) {
                continue;
            }
            $results[$source] = $this->run($source, fn () => $this->{$method}());
        }

        return $results;
    }

    /** Descarga ya todas las listas públicas (botón del oficial o --force). */
    public function importAll(?int $userId = null): array
    {
        $results = [];
        foreach (self::AUTOMATIC as $source => $method) {
            $results[$source] = $this->run($source, fn () => $this->{$method}(), $userId);
        }

        return $results;
    }

    /** Ejecuta una carga y deja constancia del resultado. */
    public function run(string $source, callable $import, ?int $userId = null): array
    {
        try {
            $count = $import();
            DB::table('watchlist_imports')->insert(['source' => $source, 'status' => 'ok', 'entries' => $count, 'imported_by' => $userId, 'created_at' => now()]);

            return ['ok' => true, 'entries' => $count];
        } catch (\Throwable $e) {
            report($e);
            DB::table('watchlist_imports')->insert(['source' => $source, 'status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 500), 'imported_by' => $userId, 'created_at' => now()]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function importOfac(): int
    {
        $sdn = $this->download(config('promas.pld.ofac_sdn_url'));
        $alt = $this->download(config('promas.pld.ofac_alt_url'));

        $aliases = [];
        foreach ($this->csvRows($alt) as $row) {
            // ent_num, alt_num, alt_type, alt_name, alt_remarks
            if (count($row) >= 4 && trim($row[3]) !== '' && trim($row[3]) !== '-0-') {
                $aliases[trim($row[0])][] = $this->ofacName($row[3]);
            }
        }

        $entries = [];
        foreach ($this->csvRows($sdn) as $row) {
            // ent_num, SDN_Name, SDN_Type, Program, Title, Call_Sign, Vess_type, Tonnage, GRT, Vess_flag, Vess_owner, Remarks
            if (count($row) < 4 || trim($row[2]) !== 'individual') {
                continue;
            }
            $remarks = $row[11] ?? '';
            $entries[] = $this->entry('OFAC', trim($row[0]), $this->ofacName($row[1]), $aliases[trim($row[0])] ?? [], [
                'birth_years' => $this->years($remarks),
                'rfc' => preg_match('/R\.F\.C\.\s*#?\s*([A-Z&Ñ]{3,4}\d{6}[A-Z0-9]{3})/u', $remarks, $m) ? $m[1] : null,
                'curp' => preg_match('/C\.U\.R\.P\.\s*#?\s*([A-Z]{4}\d{6}[A-Z]{6}[A-Z0-9]\d)/', $remarks, $m) ? $m[1] : null,
                'program' => trim($row[3]),
            ]);
        }

        return $this->replace('OFAC', $entries);
    }

    public function importUn(): int
    {
        $xml = simplexml_load_string($this->download(config('promas.pld.un_url')));
        if (! $xml || ! isset($xml->INDIVIDUALS)) {
            throw new RuntimeException('La lista de la ONU no tiene el formato esperado.');
        }

        $entries = [];
        foreach ($xml->INDIVIDUALS->INDIVIDUAL as $person) {
            $name = trim(implode(' ', array_filter([(string) $person->FIRST_NAME, (string) $person->SECOND_NAME, (string) $person->THIRD_NAME, (string) $person->FOURTH_NAME])));
            if ($name === '') {
                continue;
            }
            $aliases = [];
            foreach ($person->INDIVIDUAL_ALIAS as $alias) {
                if (trim((string) $alias->ALIAS_NAME) !== '') {
                    $aliases[] = (string) $alias->ALIAS_NAME;
                }
            }
            $years = [];
            foreach ($person->INDIVIDUAL_DATE_OF_BIRTH as $dob) {
                foreach ([(string) $dob->YEAR, substr((string) $dob->DATE, 0, 4), (string) $dob->FROM_YEAR, (string) $dob->TO_YEAR] as $year) {
                    if (preg_match('/^\d{4}$/', $year)) {
                        $years[] = (int) $year;
                    }
                }
            }
            $entries[] = $this->entry('ONU', (string) $person->DATAID, $name, $aliases, [
                'birth_years' => array_values(array_unique($years)),
                'program' => trim((string) $person->UN_LIST_TYPE.' '.(string) $person->REFERENCE_NUMBER),
            ]);
        }

        return $this->replace('ONU', $entries);
    }

    /**
     * Lista del artículo 69-B del CFF (contribuyentes que facturan operaciones inexistentes). Es pública y viene en
     * CSV (Windows-1252) con unas líneas de título antes de los encabezados. Solo se guardan los que siguen en
     * situación "Presunto" o "Definitivo"; los "Desvirtuado" y "Sentencia favorable" ya no están señalados.
     */
    public function importSat69b(?string $csv = null): int
    {
        $csv ??= $this->download(config('promas.pld.sat_69b_url'));
        if (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }

        return $this->replace('SAT69B', $this->sat69bEntries($csv));
    }

    /** @return \Generator<int, array> */
    private function sat69bEntries(string $csv): \Generator
    {
        $columns = null;
        foreach ($this->csvRows($csv) as $row) {
            if ($columns === null) {
                $header = array_map(fn ($h) => NameNormalizer::normalize($h), $row);
                if (in_array('RFC', $header, true)) {
                    $find = fn (string $prefix) => collect($header)->search(fn ($h) => str_starts_with($h, $prefix));
                    $columns = ['rfc' => array_search('RFC', $header, true), 'name' => $find('NOMBRE'), 'status' => $find('SITUACION')];
                    if (in_array(false, $columns, true)) {
                        throw new RuntimeException('La lista 69-B no tiene las columnas esperadas (RFC, nombre y situación).');
                    }
                }

                continue;
            }

            $rfc = strtoupper(preg_replace('/[^A-Za-z0-9&Ñ]/u', '', $row[$columns['rfc']] ?? ''));
            $status = trim($row[$columns['status']] ?? '');
            if ($rfc === '' || ! in_array(NameNormalizer::normalize($status), self::SAT_69B_LISTED, true)) {
                continue;
            }
            yield $this->entry('SAT69B', $rfc, trim($row[$columns['name']] ?? $rfc), [], [
                'rfc' => mb_substr($rfc, 0, 13),
                'program' => "Art. 69-B CFF: {$status}",
            ]);
        }

        if ($columns === null) {
            throw new RuntimeException('La lista 69-B no tiene el formato esperado.');
        }
    }

    /**
     * Lista de Personas Bloqueadas en CSV con encabezados. Columnas reconocidas: nombre (obligatoria), rfc, curp,
     * fecha_nacimiento (AAAA-MM-DD o el año), alias (separados por "|"), id.
     */
    public function importUif(string $csv): int
    {
        $rows = iterator_to_array($this->csvRows($csv), false);
        $header = array_map(fn ($h) => strtolower(trim(NameNormalizer::normalize($h))), array_shift($rows) ?? []);
        $col = fn (string $name) => array_search(strtolower($name), $header, true);
        $nameCol = $col('nombre');
        if ($nameCol === false) {
            throw new RuntimeException('El archivo debe tener una columna "nombre".');
        }

        $entries = [];
        foreach ($rows as $i => $row) {
            $name = trim($row[$nameCol] ?? '');
            if ($name === '') {
                continue;
            }
            $get = fn (string $c) => ($idx = $col($c)) !== false ? trim($row[$idx] ?? '') : '';
            $entries[] = $this->entry('UIF', $get('id') ?: 'fila-'.($i + 2), $name, array_filter(explode('|', $get('alias'))), [
                'birth_years' => $this->years($get('fecha nacimiento') ?: $get('fecha_nacimiento')),
                'rfc' => strtoupper($get('rfc')) ?: null,
                'curp' => strtoupper($get('curp')) ?: null,
                'program' => 'Lista de Personas Bloqueadas',
            ]);
        }

        if (! $entries) {
            throw new RuntimeException('El archivo no tiene personas.');
        }

        return $this->replace('UIF', $entries);
    }

    private function entry(string $source, string $id, string $name, array $aliases, array $extra = []): array
    {
        $normalizedAliases = array_values(array_unique(array_filter(array_map([NameNormalizer::class, 'normalize'], $aliases))));

        return [
            'source' => $source,
            'external_id' => mb_substr($id, 0, 60),
            'name' => mb_substr($name, 0, 255),
            'normalized_name' => mb_substr(NameNormalizer::normalize($name), 0, 255),
            'aliases' => json_encode($normalizedAliases),
            'birth_years' => json_encode(array_values($extra['birth_years'] ?? [])),
            'rfc' => $extra['rfc'] ?? null,
            'curp' => $extra['curp'] ?? null,
            'program' => isset($extra['program']) ? mb_substr($extra['program'], 0, 255) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Reemplaza la lista de la fuente: actualiza las que siguen, agrega las nuevas y quita las que ya no están.
     * Guarda de 500 en 500 conforme llegan (la 69-B trae más de 10 mil) y, si llega vacía, conserva la anterior.
     *
     * @param  iterable<array>  $entries
     */
    private function replace(string $source, iterable $entries): int
    {
        $keep = DB::transaction(function () use ($source, $entries) {
            $keep = [];
            $chunk = [];
            $flush = function () use (&$chunk) {
                if ($chunk) {
                    WatchlistEntry::upsert($chunk, ['source', 'external_id'], ['name', 'normalized_name', 'aliases', 'birth_years', 'rfc', 'curp', 'program', 'updated_at']);
                    $chunk = [];
                }
            };

            foreach ($entries as $entry) {
                if (isset($keep[$entry['external_id']])) {
                    continue;
                }
                $keep[$entry['external_id']] = true;
                $chunk[] = $entry;
                if (count($chunk) === 500) {
                    $flush();
                }
            }
            $flush();

            if (! $keep) {
                throw new RuntimeException("La lista {$source} llegó vacía; se conserva la anterior.");
            }

            $stale = WatchlistEntry::where('source', $source)->pluck('external_id', 'id')
                ->reject(fn ($externalId) => isset($keep[$externalId]))->keys();
            foreach ($stale->chunk(500) as $ids) {
                WatchlistEntry::whereIn('id', $ids->all())->delete();
            }

            return $keep;
        });

        app(PldScreening::class)->flushCache();

        return count($keep);
    }

    /** "GUZMAN LOERA, Joaquin" → "Joaquin GUZMAN LOERA" */
    private function ofacName(string $name): string
    {
        $parts = array_map('trim', explode(',', trim($name, " \"\t"), 2));

        return count($parts) === 2 ? "{$parts[1]} {$parts[0]}" : $parts[0];
    }

    private function years(string $text): array
    {
        preg_match_all('/\b(19\d{2}|20\d{2})\b/', $text, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    private function download(string $url): string
    {
        $response = Http::timeout(120)->retry(2, 2000)->get($url);
        if (! $response->successful() || trim($response->body()) === '') {
            throw new RuntimeException("No se pudo descargar {$url} (HTTP {$response->status()}).");
        }

        return $response->body();
    }

    /**
     * Renglones del CSV uno por uno (las listas pesan varios MB: armarlas completas en memoria no cabe).
     *
     * @return \Generator<int, list<string>>
     */
    private function csvRows(string $csv): \Generator
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        unset($csv);
        rewind($handle);
        try {
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row !== [null]) {
                    yield $row;
                }
            }
        } finally {
            fclose($handle);
        }
    }
}
