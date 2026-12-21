<?php

namespace App\Services\Accounting;

use Carbon\Carbon;

/**
 * Balanza de comprobación, estado de situación financiera y estado de resultados a partir de las pólizas
 * ({@see JournalBuilder}). Los saldos se acumulan desde la primera operación; no hay pólizas de cierre: el resultado
 * de ejercicios anteriores se calcula y se muestra en el capital.
 */
class FinancialStatements
{
    /** @var array<string, array> Y-m => pólizas del mes */
    private array $months = [];

    public function __construct(private JournalBuilder $journal) {}

    public function entries(Carbon $month): array
    {
        $key = $month->format('Y-m');

        return $this->months[$key] ??= $this->journal->forMonth($month)->all();
    }

    /**
     * Saldo inicial, cargos, abonos y saldo final de cada cuenta en el rango de meses. Saldo = cargos − abonos (una
     * cuenta de naturaleza acreedora queda en negativo); cada renglón trae también el saldo con su naturaleza.
     */
    public function trialBalance(Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfMonth();
        $to = $to->copy()->startOfMonth();
        $first = $this->journal->firstActivity();
        $accounts = $this->journal->settings()->accounts();
        $rows = [];
        $touch = function (string $code) use (&$rows, $accounts) {
            $rows[$code] ??= ['code' => $code, 'name' => $accounts[$code]['name'] ?? 'Cuenta fuera del catálogo', 'type' => $accounts[$code]['type'] ?? null,
                'line' => $accounts[$code]['line'] ?? null, 'sat_code' => $accounts[$code]['sat_code'] ?? '', 'opening' => 0.0, 'debit' => 0.0, 'credit' => 0.0];
        };
        foreach (array_keys($accounts) as $code) {
            $touch((string) $code);
        }

        $income = ['before_year' => 0.0];
        if ($first) {
            for ($m = $first->copy(); $m->lte($to); $m->addMonthNoOverflow()) {
                foreach ($this->entries($m) as $entry) {
                    foreach ($entry['lines'] as $line) {
                        $touch($line['account']);
                        if ($m->lt($from)) {
                            $rows[$line['account']]['opening'] += $line['debit'] - $line['credit'];
                        } else {
                            $rows[$line['account']]['debit'] += $line['debit'];
                            $rows[$line['account']]['credit'] += $line['credit'];
                        }
                        if ($m->year < $to->year && in_array($rows[$line['account']]['type'], ['ingreso', 'gasto'], true)) {
                            $income['before_year'] += $line['credit'] - $line['debit'];
                        }
                    }
                }
            }
        }

        $rows = collect($rows)->map(function ($r) {
            $r['opening'] = round($r['opening'], 2);
            $r['debit'] = round($r['debit'], 2);
            $r['credit'] = round($r['credit'], 2);
            $r['closing'] = round($r['opening'] + $r['debit'] - $r['credit'], 2);
            $creditNature = in_array($r['type'], ['pasivo', 'capital', 'ingreso'], true);
            $r['nature'] = $creditNature ? 'A' : 'D';
            $r['closing_by_nature'] = $creditNature ? -$r['closing'] : $r['closing'];

            return $r;
        })->filter(fn ($r) => $r['opening'] != 0 || $r['debit'] != 0 || $r['credit'] != 0 || $r['type'])->values();

        return [
            'rows' => $rows->all(),
            'totals' => [
                'opening_debit' => round($rows->sum(fn ($r) => max($r['opening'], 0)), 2),
                'opening_credit' => round($rows->sum(fn ($r) => max(-$r['opening'], 0)), 2),
                'debit' => round($rows->sum('debit'), 2),
                'credit' => round($rows->sum('credit'), 2),
                'closing_debit' => round($rows->sum(fn ($r) => max($r['closing'], 0)), 2),
                'closing_credit' => round($rows->sum(fn ($r) => max(-$r['closing'], 0)), 2),
            ],
            'unknown_accounts' => $rows->whereNull('type')->pluck('code')->values()->all(),
            'income_before_year' => round($income['before_year'], 2),
        ];
    }

    /** Estados financieros al cierre del mes: situación financiera y resultados del mes y del ejercicio (enero a la fecha). */
    public function build(Carbon $month): array
    {
        $month = $month->copy()->startOfMonth();
        $year = $this->trialBalance($month->copy()->startOfYear(), $month);
        $single = $this->trialBalance($month, $month);
        $byCode = collect($year['rows'])->keyBy('code');

        $lines = function (string $type, callable $amount) use ($year) {
            return collect($year['rows'])->where('type', $type)->groupBy('line')
                ->map(fn ($rows, $line) => ['line' => $line, 'amount' => round($rows->sum($amount), 2),
                    'accounts' => $rows->map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'amount' => round($amount($r), 2)])->values()->all()])
                ->filter(fn ($l) => $l['amount'] != 0 || collect($l['accounts'])->contains(fn ($a) => $a['amount'] != 0))
                ->values()->all();
        };

        $yearIncome = collect($year['rows'])->whereIn('type', ['ingreso', 'gasto'])->sum(fn ($r) => -($r['debit'] - $r['credit']));
        $monthIncome = collect($single['rows'])->whereIn('type', ['ingreso', 'gasto'])->sum(fn ($r) => -($r['debit'] - $r['credit']));

        $assets = $lines('activo', fn ($r) => $r['closing']);
        $liabilities = $lines('pasivo', fn ($r) => -$r['closing']);
        $equity = $lines('capital', fn ($r) => -$r['closing']);
        $equity[] = ['line' => 'Resultado de ejercicios anteriores', 'amount' => $year['income_before_year'], 'accounts' => []];
        $equity[] = ['line' => 'Resultado del ejercicio', 'amount' => round($yearIncome, 2), 'accounts' => []];

        $totalAssets = round(array_sum(array_column($assets, 'amount')), 2);
        $totalLiabilities = round(array_sum(array_column($liabilities, 'amount')), 2);
        $totalEquity = round(array_sum(array_column($equity, 'amount')), 2);

        $results = fn ($balance) => [
            'income' => collect($balance['rows'])->where('type', 'ingreso')->groupBy('line')
                ->map(fn ($rows, $line) => ['line' => $line, 'amount' => round($rows->sum(fn ($r) => $r['credit'] - $r['debit']), 2)])->values()->all(),
            'expenses' => collect($balance['rows'])->where('type', 'gasto')->groupBy('line')
                ->map(fn ($rows, $line) => ['line' => $line, 'amount' => round($rows->sum(fn ($r) => $r['debit'] - $r['credit']), 2)])->values()->all(),
        ];

        return [
            'period' => $month->format('Y-m'),
            'label' => $month->locale('es')->translatedFormat('F Y'),
            'balance_sheet' => [
                'assets' => $assets,
                'liabilities' => $liabilities,
                'equity' => $equity,
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'total_equity' => $totalEquity,
                'difference' => round($totalAssets - $totalLiabilities - $totalEquity, 2),
            ],
            'income_statement' => [
                'month' => $results($single) + ['net' => round($monthIncome, 2)],
                'year' => $results($year) + ['net' => round($yearIncome, 2)],
            ],
            'unknown_accounts' => $year['unknown_accounts'],
            'has_entries' => $byCode->contains(fn ($r) => $r['debit'] != 0 || $r['credit'] != 0 || $r['opening'] != 0),
        ];
    }
}
