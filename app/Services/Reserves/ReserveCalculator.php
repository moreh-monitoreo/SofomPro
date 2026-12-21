<?php

namespace App\Services\Reserves;

use App\Models\Loan;
use App\Services\LoanLedger;
use App\Services\LoanPortfolio;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Clasifica cada crédito activo por días de atraso y le calcula su reserva preventiva con los parámetros vigentes.
 * Saldos y atrasos salen de {@see LoanPortfolio}, igual que la cartera por antigüedad.
 */
class ReserveCalculator
{
    /** @var array<string, class-string<ReserveMethod>> */
    public const METHOD_CLASSES = [
        'cnbv_consumo' => CnbvConsumerMethod::class,
        'porcentaje_por_tramo' => PercentageByBucket::class,
    ];

    public function __construct(
        private ReserveSettings $settings,
        private LoanPortfolio $portfolio,
        private LoanLedger $ledger,
    ) {}

    public function settings(): ReserveSettings
    {
        return $this->settings;
    }

    /** Créditos activos a la fecha: aprobados, con plan de pagos y sin liquidar a esa fecha. */
    public function activeLoans(CarbonInterface $date): Collection
    {
        $end = Carbon::instance($date)->endOfDay();

        return Loan::with(['customer', 'payment.details', 'movements'])
            ->whereNotNull('approved_at')->where('approved_at', '<=', $end)
            ->whereNull('reject_at')
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>', $end))
            ->whereHas('payment.details')
            ->get();
    }

    public function forLoan(Loan $loan, CarbonInterface $date): array
    {
        $date = Carbon::instance($date)->startOfDay();
        $summary = $this->portfolio->summary($loan, $date);
        $all = $this->settings->all();

        $days = $summary['is_overdue'] ? $summary['days_overdue'] : 0;
        $bucket = $this->settings->bucketFor($days);
        $principal = max(round($summary['principal_balance'], 2), 0.0);
        $interest = $all['base'] === 'capital_intereses' ? $this->unpaidInterest($loan, $date) : 0.0;

        $method = app(self::METHOD_CLASSES[$all['method']] ?? PercentageByBucket::class);
        $exposure = [
            'principal' => $principal,
            'interest' => $interest,
            'days_overdue' => $days,
            'bucket' => $bucket,
            'stage' => $bucket['stage'],
            'product_type' => $loan->type ?: 'NORMAL',
            'loan' => $loan,
            'date' => $date,
        ];
        $result = $method->reserve($exposure, $this->settings);

        return [
            'loan_id' => $loan->id,
            'folio' => $loan->folio ?: sprintf('PRM-%06d', $loan->id),
            'customer' => $loan->customer?->full_name,
            'type' => $exposure['product_type'],
            'days_overdue' => $days,
            'bucket' => $bucket['key'],
            'bucket_label' => $bucket['label'],
            'stage' => $bucket['stage'],
            'principal_balance' => $principal,
            'interest_balance' => $interest,
            'base_balance' => round($principal + $interest, 2),
            'rate' => $result['rate'],
            'reserve' => $result['reserve'],
            'pi' => $result['pi'] ?? null,
            'sp' => $result['sp'] ?? null,
            'group' => $result['group'] ?? null,
            'variables' => $result['variables'] ?? null,
        ];
    }

    /** Un renglón por crédito activo, del más atrasado al más reciente. */
    public function rows(CarbonInterface $date): Collection
    {
        return $this->activeLoans($date)
            ->map(fn (Loan $loan) => $this->forLoan($loan, $date))
            ->sortByDesc('days_overdue')
            ->values();
    }

    /** Totales por tramo y por etapa, cobertura y comparación con otro total. */
    public function summarize(Collection $rows): array
    {
        $byBucket = collect($this->settings->buckets())->map(function ($bucket) use ($rows) {
            $in = $rows->where('bucket', $bucket['key']);
            $base = round($in->sum('base_balance'), 2);
            $reserve = round($in->sum('reserve'), 2);

            return [
                'key' => $bucket['key'],
                'label' => $bucket['label'],
                'stage' => $bucket['stage'],
                'rate' => $bucket['rate'],
                'count' => $in->count(),
                'base_balance' => $base,
                'reserve' => $reserve,
                'effective_rate' => $base > 0 ? round($reserve / $base * 100, 2) : null,
            ];
        })->values();

        $byStage = collect(ReserveSettings::STAGES)->map(function ($label, $stage) use ($rows) {
            $in = $rows->where('stage', $stage);

            return [
                'stage' => $stage,
                'label' => $label,
                'count' => $in->count(),
                'base_balance' => round($in->sum('base_balance'), 2),
                'reserve' => round($in->sum('reserve'), 2),
            ];
        })->values();

        $total = round($rows->sum('base_balance'), 2);
        $reserve = round($rows->sum('reserve'), 2);
        $stage3 = round($rows->where('stage', 3)->sum('base_balance'), 2);

        return [
            'buckets' => $byBucket,
            'stages' => $byStage,
            'totals' => [
                'loans' => $rows->count(),
                'base_balance' => $total,
                'reserve' => $reserve,
                'reserve_rate' => $total > 0 ? round($reserve / $total * 100, 2) : null,
                'stage3_balance' => $stage3,
                // Cobertura: cuánto de la cartera en etapa 3 está cubierto por la reserva total
                'coverage' => $stage3 > 0 ? round($reserve / $stage3 * 100, 2) : null,
                'principal_by_stage' => collect(array_keys(ReserveSettings::STAGES))
                    ->mapWithKeys(fn ($stage) => [$stage => round($rows->where('stage', $stage)->sum('principal_balance'), 2)])->all(),
            ],
        ];
    }

    /** Interés ordinario sin IVA de las cuotas vencidas no pagadas más el devengado del periodo en curso. */
    private function unpaidInterest(Loan $loan, Carbon $date): float
    {
        $details = $loan->payment->details->sortBy('number')->values();
        $product = $loan->product();

        $overdue = $this->ledger->exigible($details, $date)->sum(fn ($d) => $this->ledger->charges($d, $product, $date)['interest']);
        $current = $this->ledger->future($details, $date)->first();
        $accrued = $current ? $this->ledger->accruedOfPeriod($loan, $details, $current, $date, $product->iva / 100)[0] : 0.0;

        return round($overdue + $accrued, 2);
    }
}
