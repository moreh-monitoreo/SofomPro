<?php

namespace App\Services\Accounting;

use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PaymentDetail;
use App\Models\ReserveSnapshot;
use App\Services\Reserves\ReserveSnapshots;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pólizas de un mes a partir de la operación, más las capturadas a mano. No se guardan: salen de los movimientos
 * cada vez, así un pago revertido o una reserva corregida se reflejan igual en cartera y en contabilidad.
 *
 * Durante el mes, una póliza por día:
 * - Egreso por desembolsos: cargo a cartera etapa 1 por el monto del crédito; abono a bancos por lo entregado, a
 *   comisiones por devengar por la comisión de apertura y a IVA trasladado por su IVA (CNBV: la comisión de apertura
 *   se reconoce como crédito diferido y se amortiza durante la vida del crédito).
 * - Ingreso por cobros: cargo a caja, bancos o tarjeta por liquidar (y a comisiones bancarias por la de Stripe);
 *   abono a capital, intereses devengados por cobrar, IVA, moratorios y penalización según cómo se aplicó el pago.
 * - Diario por pagos revertidos: la póliza del cobro al revés, con la fecha de la reversión.
 *
 * Al cierre de cada mes ya terminado, pólizas de diario:
 * - Devengo de intereses de las cuotas del mes (salvo créditos en etapa 3, que suspenden el devengo; sus intereses
 *   se reconocen al cobrarse).
 * - Amortización de las comisiones por apertura.
 * - Traspaso de capital entre etapas, para que cada cuenta de cartera cuadre con la foto de reservas del mes.
 * - Constitución o cancelación de la estimación preventiva: la diferencia contra la foto del mes anterior.
 */
class JournalBuilder
{
    /** @var array<int, array<string, int>> loan_id => [Y-m => etapa] */
    private array $stages = [];

    public function __construct(private AccountingSettings $settings, private ReserveSnapshots $snapshots) {}

    public function settings(): AccountingSettings
    {
        return $this->settings;
    }

    /** @return Collection<int, array{date: string, type: string, concept: string, source: string, id: ?int, lines: array}> */
    public function forMonth(Carbon $month): Collection
    {
        $start = $month->copy()->startOfMonth()->startOfDay();
        $end = $start->copy()->endOfMonth();
        $closed = $end->lt(today());

        if ($closed) {
            $this->snapshots->capture($start);
            $this->snapshots->capture($start->copy()->subMonthNoOverflow());
        }
        $this->loadStages([$start->copy()->subMonthNoOverflow(), $start]);

        $entries = collect()
            ->merge($this->disbursements($start, $end))
            ->merge($this->collections($start, $end))
            ->merge($this->reversals($start, $end))
            ->merge($closed ? $this->monthEnd($start, $end) : [])
            ->merge($this->manual($start, $end))
            ->filter(fn ($e) => count($e['lines']) > 0)
            ->sortBy(fn ($e) => $e['date'].'|'.array_search($e['type'], ['egreso', 'ingreso', 'diario'], true).'|'.$e['source'])
            ->values();

        // Número consecutivo por tipo dentro del mes, como lo lleva CONTPAQi
        $counters = [];

        return $entries->map(function ($entry) use (&$counters) {
            $entry['number'] = $counters[$entry['type']] = ($counters[$entry['type']] ?? 0) + 1;
            $entry['debit'] = round(array_sum(array_column($entry['lines'], 'debit')), 2);
            $entry['credit'] = round(array_sum(array_column($entry['lines'], 'credit')), 2);

            return $entry;
        });
    }

    /** Fecha de la primera operación con efecto contable, para saber desde dónde acumular saldos. */
    public function firstActivity(): ?Carbon
    {
        $dates = array_filter([
            Loan::whereNotNull('approved_at')->whereNull('reject_at')->whereHas('payment.details')->min(\Illuminate\Support\Facades\DB::raw('COALESCE(disbursed_at, approved_at)')),
            JournalEntry::min('date'),
        ]);

        return $dates ? Carbon::parse(min($dates))->startOfMonth() : null;
    }

    private function loans(): \Illuminate\Database\Eloquent\Builder
    {
        return Loan::with(['payment.details'])->whereNotNull('approved_at')->whereNull('reject_at')->whereHas('payment.details');
    }

    private function disbursements(Carbon $start, Carbon $end): array
    {
        $loans = $this->loans()
            ->where(fn ($q) => $q->whereBetween('disbursed_at', [$start, $end])
                ->orWhere(fn ($legacy) => $legacy->whereNull('disbursed_at')->whereBetween('approved_at', [$start, $end])))
            ->get();

        return $loans->groupBy(fn (Loan $l) => Carbon::parse($l->disbursed_at ?? $l->approved_at)->toDateString())
            ->map(function (Collection $day, string $date) {
                $lines = [];
                foreach ($day as $loan) {
                    $ref = $this->folio($loan);
                    [$net, $fee, $iva] = $this->disbursementParts($loan);
                    $lines[] = $this->line('loans_stage1', (float) $loan->amount, 0, $ref, 'Crédito otorgado');
                    $lines[] = $this->line('bank', 0, $net, $ref, 'Desembolso');
                    if ($fee > 0) {
                        $lines[] = $this->line('deferred_fees', 0, $fee, $ref, 'Comisión por apertura por devengar');
                    }
                    if ($iva > 0) {
                        $lines[] = $this->line('iva_collected', 0, $iva, $ref, 'IVA de la comisión por apertura');
                    }
                }

                return $this->entry($date, 'egreso', 'Desembolsos del '.$this->human($date), 'desembolso', $lines);
            })->values()->all();
    }

    /** Lo entregado, la comisión de apertura sin IVA y su IVA (la comisión se descuenta del desembolso). */
    public function disbursementParts(Loan $loan): array
    {
        $product = $loan->product();
        $ivaRate = (float) $product->iva / 100;
        if ($loan->disbursed_amount !== null) {
            $net = round((float) $loan->disbursed_amount, 2);
            $gross = round((float) $loan->amount - $net, 2);
            $fee = round($gross / (1 + $ivaRate), 2);

            return [$net, $fee, round($gross - $fee, 2)];
        }

        $rate = (float) ($loan->payment->opening_fees ?? $product->opening_fee);
        $fee = round((float) $loan->amount * $rate / 100, 2);
        $iva = round($fee * $ivaRate, 2);

        return [round((float) $loan->amount - $fee - $iva, 2), $fee, $iva];
    }

    private function collections(Carbon $start, Carbon $end): array
    {
        return LoanPayment::with('loan.payment.details')->whereBetween('paid_at', [$start, $end])->orderBy('paid_at')->get()
            ->groupBy(fn (LoanPayment $m) => $m->paid_at->toDateString())
            ->map(fn (Collection $day, string $date) => $this->entry(
                $date, 'ingreso', 'Cobros del '.$this->human($date), 'cobro',
                $day->flatMap(fn (LoanPayment $m) => $this->paymentLines($m))->all(),
            ))->values()->all();
    }

    private function reversals(Carbon $start, Carbon $end): array
    {
        return LoanPayment::with('loan.payment.details')->whereBetween('reverted_at', [$start, $end])->orderBy('reverted_at')->get()
            ->groupBy(fn (LoanPayment $m) => $m->reverted_at->toDateString())
            ->map(fn (Collection $day, string $date) => $this->entry(
                $date, 'diario', 'Pagos revertidos el '.$this->human($date), 'reverso',
                $day->flatMap(fn (LoanPayment $m) => array_map(
                    fn ($l) => ['debit' => $l['credit'], 'credit' => $l['debit'], 'concept' => 'Reversa: '.$l['concept']] + $l,
                    $this->paymentLines($m),
                ))->all(),
            ))->values()->all();
    }

    /** Partidas de un cobro según cómo se aplicó a las cuotas. */
    public function paymentLines(LoanPayment $movement): array
    {
        $loan = $movement->loan;
        $ref = $this->folio($loan);
        $details = $loan->payment?->details->keyBy('id') ?? collect();
        $amount = round((float) $movement->amount, 2);
        $fee = $movement->method === 'STRIPE' ? round((float) $movement->processor_fee, 2) : 0.0;
        $account = match ($movement->method) {
            'EFECTIVO' => 'cash',
            'STRIPE' => 'card_clearing',
            default => 'bank',
        };

        $lines = [$this->line($account, round($amount - $fee, 2), 0, $ref, 'Cobro '.(LoanPayment::METHODS[$movement->method] ?? $movement->method))];
        if ($fee > 0) {
            $lines[] = $this->line('bank_fees', $fee, 0, $ref, 'Comisión del procesador de pagos');
        }

        $sum = ['principal' => (float) ($movement->allocations['principal_prepayment'] ?? 0), 'iva' => 0.0, 'moratory' => 0.0, 'penalty' => 0.0,
            'interest_receivable' => 0.0, 'interest_income' => 0.0];
        foreach ($movement->allocations['details'] ?? [] as $id => $applied) {
            $sum['principal'] += (float) ($applied['principal'] ?? 0);
            $sum['iva'] += (float) ($applied['iva'] ?? 0) + (float) ($applied['moratory_iva'] ?? 0) + (float) ($applied['penalty_iva'] ?? 0);
            $sum['moratory'] += (float) ($applied['moratory'] ?? 0);
            $sum['penalty'] += (float) ($applied['penalty'] ?? 0);
            $detail = $details->get($id);
            $accrued = ! $detail || $this->stageOf($loan->id, $this->accrualMonth($loan, $detail)) !== 3;
            $sum[$accrued ? 'interest_receivable' : 'interest_income'] += (float) ($applied['interest'] ?? 0);
        }

        $credits = [
            ['loans_stage1', $sum['principal'], 'Abono a capital'],
            ['interest_receivable', $sum['interest_receivable'], 'Intereses cobrados'],
            ['interest_income', $sum['interest_income'], 'Intereses cobrados de cartera en etapa 3'],
            ['iva_collected', $sum['iva'], 'IVA cobrado'],
            ['moratory_income', $sum['moratory'], 'Intereses moratorios'],
            ['penalty_income', $sum['penalty'], 'Penalización por pago anticipado'],
        ];
        foreach ($credits as [$concept, $value, $text]) {
            if (round($value, 2) > 0) {
                $lines[] = $this->line($concept, 0, round($value, 2), $ref, $text);
            }
        }

        $difference = round($amount - array_sum(array_column(array_slice($lines, $fee > 0 ? 2 : 1), 'credit')), 2);
        if (abs($difference) >= 0.01) {
            $lines[] = $difference > 0
                ? $this->line('suspense', 0, $difference, $ref, 'Diferencia por aplicar')
                : $this->line('suspense', -$difference, 0, $ref, 'Diferencia por aplicar');
        }

        return $lines;
    }

    private function monthEnd(Carbon $start, Carbon $end): array
    {
        $date = $end->toDateString();
        $period = $start->format('Y-m');
        $accrual = [];
        $fees = [];

        foreach ($this->loans()->get() as $loan) {
            $ref = $this->folio($loan);
            $details = $loan->payment->details->sortBy('number')->values();

            if ($this->stageOf($loan->id, $period) !== 3) {
                $interest = round($details->filter(fn ($d) => $this->accrualMonth($loan, $d) === $period)
                    ->sum(fn ($d) => $this->accruedInterest($loan, $d)), 2);
                if ($interest > 0) {
                    $accrual[] = $this->line('interest_receivable', $interest, 0, $ref, 'Interés devengado');
                    $accrual[] = $this->line('interest_income', 0, $interest, $ref, 'Interés devengado');
                }
            }

            $fee = $this->feeAmortization($loan, $details, $period);
            if ($fee > 0) {
                $fees[] = $this->line('deferred_fees', $fee, 0, $ref, 'Amortización de comisión por apertura');
                $fees[] = $this->line('fee_income', 0, $fee, $ref, 'Amortización de comisión por apertura');
            }
        }

        $previous = $start->copy()->subMonthNoOverflow();
        $now = $this->snapshotTotals($start);
        $before = $this->snapshotTotals($previous);
        $transfers = [];
        foreach ([2, 3] as $stage) {
            $delta = round(($now['principal'][$stage] ?? 0) - ($before['principal'][$stage] ?? 0), 2);
            if ($delta > 0) {
                $transfers[] = $this->line("loans_stage{$stage}", $delta, 0, "ETAPA{$stage}", "Traspaso a etapa {$stage}");
                $transfers[] = $this->line('loans_stage1', 0, $delta, "ETAPA{$stage}", "Traspaso a etapa {$stage}");
            } elseif ($delta < 0) {
                $transfers[] = $this->line('loans_stage1', -$delta, 0, "ETAPA{$stage}", "Salida de etapa {$stage}");
                $transfers[] = $this->line("loans_stage{$stage}", 0, -$delta, "ETAPA{$stage}", "Salida de etapa {$stage}");
            }
        }

        $reserveDelta = round($now['reserve'] - $before['reserve'], 2);
        $reserve = match (true) {
            $reserveDelta > 0 => [
                $this->line('reserve_expense', $reserveDelta, 0, 'RESERVA', 'Constitución de estimación preventiva'),
                $this->line('reserve', 0, $reserveDelta, 'RESERVA', 'Constitución de estimación preventiva'),
            ],
            $reserveDelta < 0 => [
                $this->line('reserve', -$reserveDelta, 0, 'RESERVA', 'Cancelación de estimación preventiva'),
                $this->line('reserve_expense', 0, -$reserveDelta, 'RESERVA', 'Cancelación de estimación preventiva'),
            ],
            default => [],
        };

        $month = $start->locale('es')->translatedFormat('F Y');

        return [
            $this->entry($date, 'diario', "Devengo de intereses de {$month}", 'devengo', $accrual),
            $this->entry($date, 'diario', "Amortización de comisiones por apertura de {$month}", 'comision', $fees),
            $this->entry($date, 'diario', "Traspasos entre etapas de cartera de {$month}", 'traspaso', $transfers),
            $this->entry($date, 'diario', "Estimación preventiva de {$month}", 'reserva', $reserve),
        ];
    }

    /**
     * Mes en que se devenga el interés de una cuota: el de su vencimiento o, si el crédito se liquidó antes, el de la
     * liquidación (en ella solo se cobra el interés corrido del periodo).
     */
    private function accrualMonth(Loan $loan, PaymentDetail $detail): string
    {
        $paidOff = $loan->paid_at ? Carbon::parse($loan->paid_at) : null;

        return ($paidOff && $detail->dueDate()->gt($paidOff) ? $paidOff : $detail->dueDate())->format('Y-m');
    }

    private function accruedInterest(Loan $loan, PaymentDetail $detail): float
    {
        $paidOff = $loan->paid_at ? Carbon::parse($loan->paid_at) : null;

        return (float) ($paidOff && $detail->dueDate()->gt($paidOff) ? $detail->interest_paid : $detail->interest_payment);
    }

    /** Parte de la comisión por apertura de un mes: en línea recta por cuota; lo pendiente se reconoce al liquidarse. */
    private function feeAmortization(Loan $loan, Collection $details, string $period): float
    {
        $fee = $this->disbursementParts($loan)[1];
        if ($fee <= 0 || $details->isEmpty()) {
            return 0.0;
        }

        $share = round($fee / $details->count(), 2);
        $total = 0.0;
        foreach ($details->values() as $i => $detail) {
            $amount = $i === $details->count() - 1 ? round($fee - $share * ($details->count() - 1), 2) : $share;
            if ($this->accrualMonth($loan, $detail) === $period) {
                $total += $amount;
            }
        }

        return round($total, 2);
    }

    private function snapshotTotals(Carbon $period): array
    {
        $rows = ReserveSnapshot::whereDate('period', $period->copy()->startOfMonth())->get(['stage', 'principal_balance', 'reserve']);

        return [
            'reserve' => round((float) $rows->sum('reserve'), 2),
            'principal' => $rows->groupBy('stage')->map(fn ($g) => round((float) $g->sum('principal_balance'), 2))->all(),
        ];
    }

    private function manual(Carbon $start, Carbon $end): array
    {
        return JournalEntry::with('lines')->whereBetween('date', [$start->toDateString(), $end->toDateString()])->orderBy('date')->orderBy('id')->get()
            ->map(fn (JournalEntry $e) => [
                'date' => $e->date->toDateString(),
                'type' => $e->type,
                'concept' => $e->concept,
                'source' => 'manual',
                'id' => $e->id,
                'lines' => $e->lines->map(fn ($l) => [
                    'account' => $l->account,
                    'debit' => round($l->debit, 2),
                    'credit' => round($l->credit, 2),
                    'reference' => $l->reference ?: 'MANUAL',
                    'concept' => $l->concept ?: $e->concept,
                ])->all(),
            ])->all();
    }

    private function loadStages(array $periods): void
    {
        foreach ($periods as $period) {
            $key = $period->format('Y-m');
            if (isset($this->stages['_loaded'][$key])) {
                continue;
            }
            foreach (ReserveSnapshot::whereDate('period', $period->copy()->startOfMonth())->get(['loan_id', 'stage']) as $s) {
                $this->stages[$s->loan_id][$key] = (int) $s->stage;
            }
            $this->stages['_loaded'][$key] = true;
        }
    }

    private function stageOf(int $loanId, string $period): ?int
    {
        if (! isset($this->stages['_loaded'][$period])) {
            $this->loadStages([Carbon::createFromFormat('!Y-m', $period)]);
        }

        return $this->stages[$loanId][$period] ?? null;
    }

    private function line(string $concept, float $debit, float $credit, string $reference, string $text): array
    {
        return [
            'account' => $this->settings->account($concept),
            'debit' => round($debit, 2),
            'credit' => round($credit, 2),
            'reference' => mb_substr($reference, 0, 30),
            'concept' => $text,
        ];
    }

    private function entry(string $date, string $type, string $concept, string $source, array $lines): array
    {
        return compact('date', 'type', 'concept', 'source', 'lines') + ['id' => null];
    }

    private function folio(?Loan $loan): string
    {
        return $loan?->folio ?: sprintf('PRM-%06d', $loan?->id);
    }

    private function human(string $date): string
    {
        return Carbon::parse($date)->format('d/m/Y');
    }
}
