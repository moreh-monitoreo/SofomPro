<?php

namespace App\Services;

use App\Mail\AccountStatementMail;
use App\Models\AccountStatement;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PaymentDetail;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Estado de cuenta mensual: saldo de capital al inicio y al cierre, pagos aplicados con su desglose (prelación del
 * contrato), intereses, IVA, moratorios y comisiones del periodo, cuotas del periodo, adeudo vencido, próximo pago,
 * tasa, CAT y datos de la UNE. Se guarda en el expediente y se envía al cliente.
 */
class AccountStatements
{
    public function __construct(private LoanLedger $ledger)
    {
    }

    /** Créditos que deben recibir estado de cuenta del periodo: aprobados antes del cierre y vigentes en el periodo. */
    public function eligible(Carbon $periodStart): Collection
    {
        $end = $periodStart->copy()->endOfMonth();

        return Loan::with(['customer', 'payment.details'])
            ->whereNotNull('approved_at')->where('approved_at', '<=', $end)
            ->whereNull('reject_at')
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>=', $periodStart->copy()->startOfDay()))
            ->whereHas('payment')
            ->whereDoesntHave('statements', fn ($q) => $q->whereDate('period_start', $periodStart))
            ->get();
    }

    /** Genera el PDF, lo guarda en el expediente y (si se pide) lo envía al cliente. */
    public function generate(Loan $loan, Carbon $periodStart, bool $send = true): AccountStatement
    {
        $periodStart = $periodStart->copy()->startOfMonth()->startOfDay();
        $data = $this->build($loan, $periodStart);
        $pdf = Pdf::loadView('pdf.account-statement', $data)->setPaper('letter')->output();

        $statement = DB::transaction(function () use ($loan, $periodStart, $data, $pdf) {
            $period = $periodStart->format('Y-m');
            $path = "loans/{$loan->id}/statements/estado-de-cuenta-{$period}-".now()->format('YmdHis').'.pdf';
            app(Expediente::class)->disk()->put($path, $pdf);

            $document = $loan->documentations()->create([
                'name' => "Estado de cuenta {$data['periodLabel']}",
                'type' => 'Estado de cuenta',
                'path' => $path,
            ]);

            return AccountStatement::create([
                'loan_id' => $loan->id,
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodStart->copy()->endOfMonth()->toDateString(),
                'documentation_id' => $document->id,
                'totals' => $data['totals'],
            ]);
        });

        if ($send && $loan->customer?->email) {
            try {
                Mail::to($loan->customer->email)->send(new AccountStatementMail($statement, $pdf));
                $statement->forceFill(['sent_at' => now()])->save();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $statement;
    }

    public function build(Loan $loan, Carbon $periodStart): array
    {
        $loan->loadMissing(['customer.addresses', 'payment.details']);
        $periodEnd = $periodStart->copy()->endOfMonth();
        $details = $loan->payment->details->sortBy('number')->values();
        $product = $loan->product();

        $movements = LoanPayment::where('loan_id', $loan->id)->whereNull('reverted_at')->orderBy('paid_at')->get();
        $inPeriod = $movements->filter(fn ($m) => $m->paid_at->between($periodStart, $periodEnd))->values();
        $afterPeriod = $movements->filter(fn ($m) => $m->paid_at->gt($periodEnd));

        // Capital al cierre = capital pendiente hoy + capital que se pagó después del cierre
        $principalNow = round($details->sum(fn (PaymentDetail $d) => $d->status === 'S' ? 0 : $d->remaining()['principal']), 2);
        $principalEnd = round($principalNow + $afterPeriod->sum(fn ($m) => $this->allocated($m)['principal']), 2);
        $paid = $this->sumAllocations($inPeriod);
        $principalStart = round($principalEnd + $paid['principal'], 2);

        // Comisión por apertura: se cobra en el periodo en que se entregó el crédito
        $deliveredAt = Carbon::parse($loan->disbursed_at ?? $loan->approved_at);
        $openingFee = $deliveredAt->between($periodStart, $periodEnd) ? round((float) $loan->amount * $product->opening_fee / 100, 2) : 0.0;
        $openingFeeIva = round($openingFee * $product->iva / 100, 2);

        $exigible = $this->ledger->exigible($details, now());
        $overdue = round($exigible->sum(fn ($d) => $this->ledger->charges($d, $product, now())['total']), 2);
        $next = $this->ledger->future($details, now())->first();

        $monthRate = (float) $loan->payment->month_rate;
        $annualRate = round($monthRate * 1200, 2);
        // El CAT se informa sin IVA, igual que en la carátula y en el simulador (planes anteriores solo guardaron el CAT con IVA)
        $catWithoutVat = $loan->payment->cat_sin_iva !== null;
        $cat = (float) ($catWithoutVat ? $loan->payment->cat_sin_iva : $loan->payment->cat_amount);

        // Cargos del periodo: lo que vence en el mes (capital, interés ordinario e IVA programados en cada cuota)
        $dueInPeriod = $details->filter(fn ($d) => $d->dueDate()->between($periodStart, $periodEnd));
        $charged = [
            'principal' => round($dueInPeriod->sum(fn ($d) => (float) $d->principal_payment), 2),
            'interest' => round($dueInPeriod->sum(fn ($d) => (float) $d->interest_payment), 2),
            'iva' => round($dueInPeriod->sum(fn ($d) => $d->scheduledIva()), 2),
        ];

        // Plazo: cuotas que faltan y fecha de la última; saldo para liquidar todo a la fecha de emisión
        $last = $details->last();
        $pendingInstallments = $details->where('status', '!=', 'S')->count();
        $payoff = $loan->paid_at ? null : $this->ledger->payoff($loan, now());

        $totals = [
            'principal_start' => $principalStart,
            'principal_end' => $principalEnd,
            'paid_total' => round($inPeriod->sum('amount'), 2),
            'paid_principal' => $paid['principal'],
            'paid_interest' => $paid['interest'],
            'paid_iva' => $paid['iva'],
            'paid_moratory' => round($paid['moratory'] + $paid['moratory_iva'], 2),
            'paid_penalty' => round($paid['penalty'] + $paid['penalty_iva'], 2),
            'opening_fee' => $openingFee,
            'opening_fee_iva' => $openingFeeIva,
            'overdue' => $overdue,
            'charged_principal' => $charged['principal'],
            'charged_interest' => $charged['interest'],
            'charged_iva' => $charged['iva'],
            'payoff' => $payoff['total'] ?? 0.0,
        ];

        return [
            'company' => config('promas'),
            'une' => config('promas.une'),
            'loan' => $loan,
            'customer' => $loan->customer,
            'address' => $loan->customer?->addresses->sortByDesc('id')->first(),
            'folio' => $loan->folio ?: sprintf('PRM-%06d', $loan->id),
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'periodLabel' => ucfirst($periodStart->copy()->locale('es')->translatedFormat('F Y')),
            'issuedAt' => now(),
            'movements' => $inPeriod->map(fn ($m) => [
                'date' => $m->paid_at,
                'method' => \App\Models\LoanPayment::METHODS[$m->method] ?? $m->method,
                'kind' => LoanPayment::KINDS[$m->kind] ?? $m->kind,
                'amount' => $m->amount,
                'breakdown' => $this->allocated($m),
            ])->all(),
            'installments' => $dueInPeriod->map(fn ($d) => [
                'number' => $d->number,
                'due' => $d->dueDate(),
                'principal' => (float) $d->principal_payment,
                'interest' => (float) $d->interest_payment,
                'iva' => $d->scheduledIva(),
                'amount' => (float) $d->monthly_payment,
                'status' => $d->status === 'S' ? 'Pagada' : ($d->dueDate()->lt(today()) ? 'Vencida' : 'Pendiente'),
            ])->values()->all(),
            'next' => $next ? ['number' => $next->number, 'due' => $next->dueDate(), 'amount' => $this->ledger->amountToCover($loan, $next, $next->dueDate())] : null,
            'totalInstallments' => $details->count(),
            'paidInstallments' => $details->where('status', 'S')->count(),
            'pendingInstallments' => $pendingInstallments,
            'lastDue' => $last?->dueDate(),
            'payoff' => $payoff,
            'annualRate' => $annualRate,
            'moratoryRate' => $product->moratory_rate,
            'openingFeeRate' => $product->opening_fee,
            'earlyPayoffPenalty' => $product->min_forced_months > 0 ? $product->early_payoff_penalty : 0.0,
            'minForcedMonths' => $product->min_forced_months,
            'cat' => round($cat * 100, 1),
            'catWithoutVat' => $catWithoutVat,
            'reca' => \App\Actions\Loans\GenerateLoanDocumentsAction::reca($loan->type),
            'totals' => $totals,
        ];
    }

    /** Lo que un pago aplicó a cada concepto. */
    private function allocated(LoanPayment $m): array
    {
        $sum = ['principal' => 0.0, 'interest' => 0.0, 'iva' => 0.0, 'moratory' => 0.0, 'moratory_iva' => 0.0, 'penalty' => 0.0, 'penalty_iva' => 0.0];
        foreach ($m->allocations['details'] ?? [] as $row) {
            foreach (['principal', 'interest', 'iva', 'moratory', 'moratory_iva'] as $concept) {
                $sum[$concept] += (float) ($row[$concept] ?? 0);
            }
        }
        $sum['principal'] += (float) ($m->allocations['principal_prepayment'] ?? 0);
        $sum['penalty'] += (float) ($m->allocations['penalty'] ?? 0);
        $sum['penalty_iva'] += (float) ($m->allocations['penalty_iva'] ?? 0);

        return array_map(fn ($v) => round($v, 2), $sum);
    }

    private function sumAllocations(Collection $movements): array
    {
        $sum = ['principal' => 0.0, 'interest' => 0.0, 'iva' => 0.0, 'moratory' => 0.0, 'moratory_iva' => 0.0, 'penalty' => 0.0, 'penalty_iva' => 0.0];
        foreach ($movements as $m) {
            foreach ($this->allocated($m) as $k => $v) {
                $sum[$k] += $v;
            }
        }

        return array_map(fn ($v) => round($v, 2), $sum);
    }
}
