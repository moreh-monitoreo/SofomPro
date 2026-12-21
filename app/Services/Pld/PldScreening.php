<?php

namespace App\Services\Pld;

use App\Models\Customer;
use App\Models\Loan;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Cotejo de clientes contra las listas (OFAC, ONU, Personas Bloqueadas).
 * - RFC o CURP idénticos: coincidencia segura.
 * - Nombre: se compara palabra por palabra (tolerando una letra distinta en palabras largas) contra el nombre y los
 *   alias de la lista. Si ambos tienen año de nacimiento y difieren por más de un año, se descarta.
 * Cada posible coincidencia queda "por revisar" hasta que el oficial de cumplimiento la descarta o la confirma;
 * mientras tanto el crédito no se puede aprobar.
 */
class PldScreening
{
    /** @var array{entries: array<int, array>, index: array<string, list<int>>}|null */
    private static ?array $cache = null;

    public function flushCache(): void
    {
        self::$cache = null;
    }

    public static function flushStatic(): void
    {
        self::$cache = null;
    }

    /** @return Collection<int, PldMatch> coincidencias nuevas */
    public function screen(Customer $customer, ?Loan $loan = null): Collection
    {
        $found = collect();
        $subjects = [['cliente', null, $this->candidates($customer)]];
        // El propietario real de los recursos (si es otra persona) también se coteja, solo por nombre
        if ($owner = self::beneficialOwnerName($customer)) {
            $subjects[] = ['propietario_real', $owner, $this->candidatesFor($owner)];
        }

        foreach ($subjects as [$subject, $subjectName, $candidates]) {
            foreach ($candidates as [$entry, $score, $on]) {
                $match = PldMatch::firstOrCreate(
                    ['customer_id' => $customer->id, 'watchlist_entry_id' => $entry['id']],
                    [
                        'loan_id' => $loan?->id,
                        'source' => $entry['source'],
                        'listed_name' => $entry['name'],
                        'matched_on' => $on,
                        'score' => $score,
                        'status' => 'pendiente',
                        'subject' => $subject,
                        'subject_name' => $subjectName,
                    ],
                );
                if ($match->wasRecentlyCreated) {
                    $found->push($match);
                    AuditLogger::record('pld.match_found', $match, $loan?->id, after: [
                        'source' => $entry['source'], 'listed_name' => $entry['name'], 'matched_on' => $on, 'score' => $score, 'subject' => $subject,
                    ]);
                }
            }
        }

        return $found;
    }

    /** Vuelve a cotejar a los clientes con solicitud en curso o crédito vigente (después de actualizar listas). */
    public function screenActive(): int
    {
        $found = 0;
        Customer::whereHas('loans', fn ($q) => $q->whereNull('reject_at')->whereNull('paid_at'))
            ->with(['loans' => fn ($q) => $q->whereNull('reject_at')->whereNull('paid_at')->latest('id')])
            ->chunkById(200, function ($customers) use (&$found) {
                foreach ($customers as $customer) {
                    $found += $this->screen($customer, $customer->loans->first())->count();
                }
            });

        return $found;
    }

    /** ¿Hay coincidencias sin resolver o confirmadas que impidan aprobar? */
    public function blocking(Customer $customer): Collection
    {
        return PldMatch::where('customer_id', $customer->id)->whereIn('status', ['pendiente', 'confirmada'])->get();
    }

    /** @return list<array{0: array, 1: float, 2: string}> */
    public function candidates(Customer $customer): array
    {
        return $this->candidatesFor(
            implode(' ', [$customer->name, $customer->second_name, $customer->last_name, $customer->maiden_name]),
            (string) $customer->rfc,
            (string) $customer->curp,
            $customer->birthday ? Carbon::parse($customer->birthday)->year : null,
        );
    }

    /**
     * Nombre del propietario real que declaró el cliente, sin la relación ("Pedro Ruiz, hermano" → "Pedro Ruiz").
     * Null si los recursos son del propio cliente.
     */
    public static function beneficialOwnerName(Customer $customer): ?string
    {
        if ($customer->owner_is_self !== false || ! trim((string) $customer->beneficial_owner)) {
            return null;
        }
        $name = trim(preg_split('/[,(;\/]| - /u', $customer->beneficial_owner)[0]);

        return $name !== '' ? $name : null;
    }

    /** @return list<array{0: array, 1: float, 2: string}> */
    public function candidatesFor(string $fullName, string $rfc = '', string $curp = '', ?int $birthYear = null): array
    {
        $data = $this->lists();
        if (! $data['entries']) {
            return [];
        }

        $rfc = strtoupper($rfc);
        $curp = strtoupper($curp);
        $tokens = NameNormalizer::tokens($fullName);
        $threshold = (float) app(PldSettings::class)->get('match_threshold');

        $results = [];
        foreach ($data['entries'] as $id => $entry) {
            if ($curp !== '' && $entry['curp'] && $entry['curp'] === $curp) {
                $results[$id] = [$entry, 1.0, 'curp'];
            } elseif ($rfc !== '' && $entry['rfc'] && $this->sameRfc($entry, $rfc)) {
                $results[$id] = [$entry, 1.0, 'rfc'];
            }
        }

        // Solo se comparan a fondo las entradas que comparten al menos una palabra exacta con el cliente
        $candidateIds = [];
        foreach ($tokens as $token) {
            foreach ($data['index'][$token] ?? [] as $id) {
                $candidateIds[$id] = true;
            }
        }

        foreach (array_keys($candidateIds) as $id) {
            if (isset($results[$id])) {
                continue;
            }
            $entry = $data['entries'][$id];
            if ($birthYear && $entry['years'] && ! collect($entry['years'])->contains(fn ($y) => abs($y - $birthYear) <= 1)) {
                continue;
            }
            $best = 0.0;
            foreach ($entry['names'] as $listed) {
                $best = max($best, $this->similarity($tokens, $listed));
            }
            if ($best >= $threshold) {
                $results[$id] = [$entry, round($best, 3), 'nombre'];
            }
        }

        return array_values($results);
    }

    /**
     * Las listas internacionales a veces traen el RFC sin homoclave, así que basta con los primeros 10 caracteres.
     * La 69-B del SAT siempre lo trae completo: ahí se exige el RFC idéntico para no señalar a homónimos.
     */
    private function sameRfc(array $entry, string $rfc): bool
    {
        $listed = strtoupper($entry['rfc']);
        if ($entry['source'] === 'SAT69B') {
            return $listed === $rfc;
        }

        return substr($listed, 0, 10) === substr($rfc, 0, 10);
    }

    /**
     * Similitud entre el nombre del cliente y un nombre de la lista: palabras de la lista que aparecen en el del
     * cliente (exactas o con una letra de diferencia si tienen 5 o más), con al menos dos palabras en común.
     */
    public function similarity(array $customerTokens, array $listedTokens): float
    {
        if (count($listedTokens) < 2 || count($customerTokens) < 2) {
            return 0.0;
        }

        $matched = 0;
        foreach ($listedTokens as $listed) {
            foreach ($customerTokens as $own) {
                if ($own === $listed || (strlen($listed) >= 5 && strlen($own) >= 5 && levenshtein($own, $listed) <= 1)) {
                    $matched++;

                    break;
                }
            }
        }
        if ($matched < 2) {
            return 0.0;
        }

        // Cuánto del nombre listado está en el del cliente, con un ligero castigo si el cliente tiene muchas palabras más
        $coverage = $matched / count($listedTokens);
        $extra = max(count($customerTokens) - $matched, 0);

        return max($coverage - 0.05 * max($extra - 1, 0), 0.0);
    }

    /** Listas en memoria con un índice por palabra (se arma una vez por proceso). */
    private function lists(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $entries = [];
        $index = [];
        WatchlistEntry::query()->select(['id', 'source', 'name', 'normalized_name', 'aliases', 'birth_years', 'rfc', 'curp'])
            ->chunkById(2000, function ($chunk) use (&$entries, &$index) {
                foreach ($chunk as $e) {
                    // La 69-B es fiscal: se coteja solo por RFC (por nombre saldrían homónimos y empresas)
                    $names = $e->source === 'SAT69B' ? [] : collect([$e->normalized_name])->merge($e->aliases ?? [])
                        ->map(fn ($n) => NameNormalizer::tokens($n))->filter(fn ($t) => count($t) >= 2)->values()->all();
                    $entries[$e->id] = [
                        'id' => $e->id, 'source' => $e->source, 'name' => $e->name, 'names' => $names,
                        'years' => $e->birth_years ?? [], 'rfc' => $e->rfc, 'curp' => $e->curp,
                    ];
                    foreach (array_unique(array_merge(...($names ?: [[]]))) as $token) {
                        $index[$token][] = $e->id;
                    }
                }
            });

        return self::$cache = ['entries' => $entries, 'index' => $index];
    }
}
