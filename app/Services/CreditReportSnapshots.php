<?php

namespace App\Services;

use App\Models\CreditReportSnapshot;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PaymentDetail;
use Carbon\Carbon;

/**
 * Toma la foto de la cartera al cierre de cada mes (una por crédito). Corre con las tareas diarias y solo
 * genera las que faltan, así que en la práctica trabaja el día 1. Una foto ya tomada no se recalcula.
 */
class CreditReportSnapshots
{
    public function __construct(private LoanLedger $ledger)
    {
    }

    public function capture(Carbon $period): int
    {
        $start = $period->copy()->startOfMonth()->startOfDay();
        $end = $start->copy()->endOfMonth();
        $taken = 0;

        Loan::with(['customer.addresses', 'payment.details'])
            ->whereNotNull('approved_at')->where('approved_at', '<=', $end)
            ->whereNull('reject_at')
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>=', $start))
            ->whereHas('payment')
            ->whereDoesntHave('creditSnapshots', fn ($q) => $q->whereDate('period', $start))
            ->chunkById(200, function ($loans) use ($start, $end, &$taken) {
                foreach ($loans as $loan) {
                    CreditReportSnapshot::create($this->snapshot($loan, $start, $end));
                    $taken++;
                }
            });

        return $taken;
    }

    public function snapshot(Loan $loan, Carbon $start, Carbon $end): array
    {
        $details = $loan->payment->details->sortBy('number')->values();
        $product = $loan->product();
        $closed = $loan->paid_at && Carbon::parse($loan->paid_at)->lte($end);

        $exigible = $this->ledger->exigible($details, $end);
        $pastDue = $closed ? 0.0 : round($exigible->sum(fn (PaymentDetail $d) => $this->ledger->charges($d, $product, $end)['total']), 2);
        $oldest = $closed ? null : $exigible->first(fn (PaymentDetail $d) => $d->remainingTotal() > 0);
        $days = $oldest ? (int) $oldest->dueDate()->diffInDays($end->copy()->startOfDay(), false) : 0;
        // Saldo total = lo vencido (con moratorios e IVA) + lo que falta de las cuotas que aún no vencen
        $future = $this->ledger->future($details, $end)->sum(fn (PaymentDetail $d) => $d->remainingTotal());
        $balance = $closed ? 0.0 : round($pastDue + $future, 2);

        // Con una aclaración abierta al cierre, lo vencido no se reporta como vencido hasta que la UNE la resuelva
        $inClarification = ! $closed && $loan->complaints()
            ->where('type', 'aclaracion')
            ->where('received_at', '<=', $end->copy()->endOfDay())
            ->where(fn ($q) => $q->whereNull('responded_at')->orWhere('responded_at', '>', $end->copy()->endOfDay()))
            ->exists();
        if ($inClarification) {
            $pastDue = 0.0;
            $days = 0;
        }

        $lastPayment = LoanPayment::where('loan_id', $loan->id)->whereNull('reverted_at')->where('paid_at', '<=', $end)->max('paid_at');
        $customer = $loan->customer;
        $address = $customer?->addresses->sortByDesc('id')->first();

        return [
            'period' => $start->toDateString(),
            'loan_id' => $loan->id,
            'customer_id' => $loan->customer_id,
            'account_status' => $closed ? 'cerrada' : 'abierta',
            'credit_amount' => (float) $loan->amount,
            'installment_amount' => (float) ($details->first()?->monthly_payment ?? 0),
            'installments_total' => $details->count(),
            'current_balance' => max($balance, 0),
            'past_due_amount' => $pastDue,
            'past_due_installments' => $closed || $inClarification ? 0 : $exigible->filter(fn ($d) => $d->remainingTotal() > 0)->count(),
            'days_past_due' => max($days, 0),
            'mop' => $closed ? '01' : CreditReportSnapshot::mopFor(max($days, 0), $exigible->isNotEmpty()),
            'in_clarification' => $inClarification,
            'opened_at' => Carbon::parse($loan->disbursed_at ?? $loan->approved_at)->toDateString(),
            'last_payment_at' => $lastPayment ? Carbon::parse($lastPayment)->toDateString() : null,
            'closed_at' => $closed ? Carbon::parse($loan->paid_at)->toDateString() : null,
            'borrower' => [
                'name' => $customer?->name,
                'second_name' => $customer?->second_name,
                'last_name' => $customer?->last_name,
                'maiden_name' => $customer?->maiden_name,
                'rfc' => $customer?->rfc,
                'curp' => $customer?->curp,
                'birthday' => $customer?->birthday,
                'address' => $address ? [
                    'street' => trim("{$address->street} {$address->outdoor_number}".($address->interior_number ? " int. {$address->interior_number}" : '')),
                    'suburb' => $address->suburb,
                    'municipality' => $address->municipality,
                    'state' => $address->state,
                    'postal_code' => $address->postal_code,
                ] : null,
            ],
            'created_at' => now(),
        ];
    }
}
