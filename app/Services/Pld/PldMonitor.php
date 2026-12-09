<?php

namespace App\Services\Pld;

use App\Models\LoanPayment;
use App\Models\PldAlert;
use App\Services\AuditLogger;
use Carbon\Carbon;

/**
 * Revisa cada pago contra las reglas de alerta (propuesta inicial configurable; el oficial las valida):
 * - Relevante: pago en efectivo igual o mayor al umbral en dólares.
 * - Inusual: pago mayor a N veces la cuota mensual; liquidación o pago anticipado poco después del desembolso;
 *   varios pagos en efectivo en pocos días.
 * Cada alerta queda "por dictaminar" en la bandeja del oficial de cumplimiento.
 */
class PldMonitor
{
    /** @return list<PldAlert> */
    public function onPayment(LoanPayment $movement): array
    {
        $movement->loadMissing('loan.payment.details');
        $loan = $movement->loan;
        $config = config('promas.pld');
        $alerts = [];

        $relevantMxn = (float) $config['relevant_usd'] * (float) $config['usd_rate'];
        if ($movement->method === 'EFECTIVO' && $movement->amount >= $relevantMxn) {
            $alerts[] = $this->raise($movement, 'relevante', 'efectivo_relevante',
                'Pago en efectivo de $'.number_format($movement->amount, 2).' (umbral: '.number_format($config['relevant_usd']).' USD ≈ $'.number_format($relevantMxn, 2).').');
        }

        $installment = (float) ($loan->payment?->details->sortBy('number')->first()?->monthly_payment ?? 0);
        if ($installment > 0 && $movement->kind !== 'liquidacion' && $movement->amount > $installment * (float) $config['unusual_payment_multiple']) {
            $alerts[] = $this->raise($movement, 'inusual', 'pago_muy_alto',
                'Pago de $'.number_format($movement->amount, 2).' mayor a '.$config['unusual_payment_multiple'].' veces la cuota mensual ($'.number_format($installment, 2).').');
        }

        $delivered = $loan->disbursed_at ?? $loan->approved_at;
        if (in_array($movement->kind, ['liquidacion', 'anticipado'], true) && $delivered
            && Carbon::parse($delivered)->diffInDays($movement->paid_at, true) <= (int) $config['early_payoff_days']) {
            $alerts[] = $this->raise($movement, 'inusual', 'liquidacion_temprana',
                ($movement->kind === 'liquidacion' ? 'Liquidación' : 'Pago anticipado a capital').' a los '.(int) Carbon::parse($delivered)->diffInDays($movement->paid_at, true).' días de entregar el crédito.');
        }

        if ($movement->method === 'EFECTIVO') {
            $cash = LoanPayment::where('loan_id', $loan->id)->whereNull('reverted_at')->where('method', 'EFECTIVO')
                ->where('paid_at', '>=', $movement->paid_at->copy()->subDays((int) $config['cash_payments_days']))
                ->where('paid_at', '<=', $movement->paid_at)->count();
            if ($cash >= (int) $config['cash_payments_count']) {
                $alerts[] = $this->raise($movement, 'inusual', 'efectivo_frecuente',
                    "{$cash} pagos en efectivo en {$config['cash_payments_days']} días.");
            }
        }

        $alerts = array_values(array_filter($alerts));
        if ($alerts && $loan->customer) {
            app(PldRisk::class)->evaluate($loan->customer, $loan);
        }

        return $alerts;
    }

    private function raise(LoanPayment $movement, string $type, string $rule, string $description): ?PldAlert
    {
        $alert = PldAlert::firstOrCreate(
            ['rule' => $rule, 'loan_payment_id' => $movement->id],
            [
                'type' => $type,
                'loan_id' => $movement->loan_id,
                'customer_id' => $movement->loan?->customer_id,
                'description' => $description,
                'amount' => $movement->amount,
                'status' => 'pendiente',
            ],
        );

        if (! $alert->wasRecentlyCreated) {
            return null;
        }
        AuditLogger::record('pld.alert_raised', $alert, $movement->loan_id, after: ['type' => $type, 'rule' => $rule, 'amount' => $movement->amount], note: $description);

        return $alert;
    }
}
