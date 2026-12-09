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
 * - Personas Bloqueadas de la UIF: el oficial de cumplimiento la sube en CSV (no es pública).
 * Cada carga reemplaza la lista anterior de la misma fuente.
 */
class WatchlistImporter
{
    /** Actualiza las listas públicas si la última carga correcta es más vieja que refresh_hours. */
    public function refreshIfDue(): array
    {
        if (! config('promas.pld.auto_refresh', true)) {
            return [];
        }
        $hours = (int) config('promas.pld.refresh_hours', 20);
        $results = [];
        foreach (['OFAC' => 'importOfac', 'ONU' => 'importUn'] as $source => $method) {
            $last = DB::table('watchlist_imports')->where('source', $source)->where('status', 'ok')->max('created_at');
            if ($last && now()->diffInHours($last, true) < $hours) {
                continue;
            }
            $results[$source] = $this->run($source, fn () => $this->{$method}());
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
     * Lista de Personas Bloqueadas en CSV con encabezados. Columnas reconocidas: nombre (obligatoria), rfc, curp,
     * fecha_nacimiento (AAAA-MM-DD o el año), alias (separados por "|"), id.
     */
    public function importUif(string $csv): int
    {
        $rows = $this->csvRows($csv);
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

    /** Reemplaza la lista de la fuente: actualiza las que siguen, agrega las nuevas y quita las que ya no están. */
    private function replace(string $source, array $entries): int
    {
        if (! $entries) {
            throw new RuntimeException("La lista {$source} llegó vacía; se conserva la anterior.");
        }

        DB::transaction(function () use ($source, $entries) {
            foreach (array_chunk($entries, 500) as $chunk) {
                WatchlistEntry::upsert($chunk, ['source', 'external_id'], ['name', 'normalized_name', 'aliases', 'birth_years', 'rfc', 'curp', 'program', 'updated_at']);
            }
            $keep = array_column($entries, 'external_id');
            WatchlistEntry::where('source', $source)->get(['id', 'external_id'])
                ->reject(fn ($e) => in_array($e->external_id, $keep, true))
                ->chunk(500)->each(fn ($stale) => WatchlistEntry::whereIn('id', $stale->pluck('id'))->delete());
        });

        app(PldScreening::class)->flushCache();

        return count($entries);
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

    /** @return list<list<string>> */
    private function csvRows(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if ($row !== [null]) {
                $rows[] = $row;
            }
        }
        fclose($handle);

        return $rows;
    }
}
