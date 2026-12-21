<?php

namespace App\Services\Pld;

use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PldAlert;
use App\Services\AuditLogger;
use Carbon\Carbon;

/**
 * Revisa cada pago y cada desembolso contra las reglas de alerta (umbrales en PldSettings; el oficial los valida):
 * - Relevante: pago o entrega en efectivo igual o mayor al umbral en dólares.
 * - Inusual: pago mayor a N veces la cuota mensual; liquidación o pago anticipado poco después del desembolso;
 *   varios pagos en efectivo en pocos días; pagos de 30 días mayores al ingreso declarado.
 * - Fuera de perfil (inusual): contra lo que el cliente declaró al solicitar (monto y número de pagos al mes,
 *   forma de pago habitual). Solo aplica a clientes que declararon su perfil.
 * - Desembolso a una cuenta distinta a la registrada del cliente.
 * Cada alerta queda "por dictaminar" en la bandeja del oficial de cumplimiento.
 */
class PldMonitor
{
    /** Ventana de días para comparar contra lo declarado al mes. */
    private const PROFILE_WINDOW_DAYS = 30;

    public function __construct(private PldSettings $settings) {}

    /** @return list<PldAlert> */
    public function onPayment(LoanPayment $movement): array
    {
        $movement->loadMissing('loan.payment.details', 'loan.customer.employment');
        $loan = $movement->loan;
        $config = $this->settings->all();
        $alerts = [];

        $relevantMxn = $this->settings->relevantMxn();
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
            $cash = $this->recent($movement, (int) $config['cash_payments_days'])->where('method', 'EFECTIVO')->count();
            if ($cash >= (int) $config['cash_payments_count']) {
                $alerts[] = $this->raise($movement, 'inusual', 'efectivo_frecuente',
                    "{$cash} pagos en efectivo en {$config['cash_payments_days']} días.");
            }
        }

        // Un pago en línea puede entrar aunque el cliente esté suspendido (el cobro ya ocurrió): se avisa al oficial
        if (PldSuspension::isSuspended($loan->customer)) {
            $alerts[] = $this->raise($movement, 'inusual', 'pago_cliente_suspendido',
                'Entró un pago de $'.number_format($movement->amount, 2).' de un cliente con operaciones suspendidas por PLD.');
        }

        $alerts = array_merge($alerts, $this->profileAlerts($movement, $installment, $config));

        $alerts = array_values(array_filter($alerts));
        if ($alerts && $loan->customer) {
            app(PldRisk::class)->evaluate($loan->customer, $loan);
        }

        return $alerts;
    }

    /** Reglas contra el ingreso y el perfil transaccional que declaró el cliente. */
    private function profileAlerts(LoanPayment $movement, float $installment, array $config): array
    {
        $customer = $movement->loan->customer;
        if (! $customer) {
            return [];
        }
        $alerts = [];
        $window = $this->recent($movement, self::PROFILE_WINDOW_DAYS);
        $total = (float) (clone $window)->sum('amount');
        $count = (clone $window)->count();

        $job = $customer->employment;
        $income = (float) ($job?->monthly_income ?? 0) + (float) ($job?->other_income ?? 0);
        $incomeLimit = $income * (float) $config['income_percent'] / 100;
        if ($income > 0 && $total > $incomeLimit) {
            $alerts[] = $this->raiseOnce($movement, 'pagos_mayores_ingreso',
                'Pagos por $'.number_format($total, 2).' en '.self::PROFILE_WINDOW_DAYS.' días, por encima del '.rtrim(rtrim(number_format($config['income_percent'], 2), '0'), '.').' % del ingreso mensual declarado ($'.number_format($income, 2).').');
        }

        if (! $customer->funds_source) {
            return $alerts;
        }

        $expected = max((float) $customer->expected_monthly_amount, $installment);
        $amountLimit = $expected * (1 + (float) $config['profile_amount_tolerance'] / 100);
        if ($expected > 0 && $movement->kind !== 'liquidacion' && $total > $amountLimit) {
            $alerts[] = $this->raiseOnce($movement, 'fuera_perfil_monto',
                'Pagos por $'.number_format($total, 2).' en '.self::PROFILE_WINDOW_DAYS.' días; el perfil declarado es de $'.number_format($expected, 2).' al mes (tolerancia '.rtrim(rtrim(number_format($config['profile_amount_tolerance'], 2), '0'), '.').' %).');
        }

        $operations = (int) ($customer->expected_monthly_operations ?: 1);
        if ($count > $operations + (int) $config['profile_extra_operations']) {
            $alerts[] = $this->raiseOnce($movement, 'fuera_perfil_frecuencia',
                "{$count} pagos en ".self::PROFILE_WINDOW_DAYS." días; el cliente declaró {$operations} al mes.");
        }

        if ($movement->method === 'EFECTIVO' && $customer->expected_payment_method && $customer->expected_payment_method !== 'EFECTIVO') {
            $declared = LoanPayment::METHODS[$customer->expected_payment_method] ?? $customer->expected_payment_method;
            $alerts[] = $this->raise($movement, 'inusual', 'fuera_perfil_forma_pago',
                'Pago en efectivo de $'.number_format($movement->amount, 2)."; el cliente declaró pagar con: {$declared}.");
        }

        return $alerts;
    }

    /** @return list<PldAlert> */
    public function onDisbursement(Loan $loan): array
    {
        $loan->loadMissing('customer');
        $amount = (float) ($loan->disbursed_amount ?? $loan->amount);
        $alerts = [];

        $relevantMxn = $this->settings->relevantMxn();
        if ($loan->disbursement_method === 'EFECTIVO' && $amount >= $relevantMxn) {
            $alerts[] = $this->raiseForLoan($loan, 'relevante', 'desembolso_efectivo',
                'Entrega del crédito en efectivo por $'.number_format($amount, 2).' (umbral: $'.number_format($relevantMxn, 2).').', $amount);
        }

        $own = preg_replace('/\s+/', '', (string) $loan->customer?->clabe);
        $paidTo = preg_replace('/\s+/', '', (string) $loan->disbursement_clabe);
        if ($own !== '' && $paidTo !== '' && $own !== $paidTo) {
            $alerts[] = $this->raiseForLoan($loan, 'inusual', 'desembolso_cuenta_tercero',
                'El crédito se depositó a la CLABE '.$paidTo.', distinta a la registrada por el cliente ('.$own.').', $amount);
        }

        $alerts = array_values(array_filter($alerts));
        if ($alerts && $loan->customer) {
            app(PldRisk::class)->evaluate($loan->customer, $loan);
        }

        return $alerts;
    }

    /** Pagos vigentes del crédito en los últimos N días hasta este pago (incluido). */
    private function recent(LoanPayment $movement, int $days)
    {
        return LoanPayment::where('loan_id', $movement->loan_id)->whereNull('reverted_at')
            ->where('paid_at', '>=', $movement->paid_at->copy()->subDays($days))
            ->where('paid_at', '<=', $movement->paid_at);
    }

    /** Las reglas de ventana alertan una vez por crédito en la ventana, no en cada pago que sigue. */
    private function raiseOnce(LoanPayment $movement, string $rule, string $description): ?PldAlert
    {
        $already = PldAlert::where('loan_id', $movement->loan_id)->where('rule', $rule)
            ->where('created_at', '>=', now()->subDays(self::PROFILE_WINDOW_DAYS))->exists();

        return $already ? null : $this->raise($movement, 'inusual', $rule, $description);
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

    private function raiseForLoan(Loan $loan, string $type, string $rule, string $description, float $amount): ?PldAlert
    {
        $alert = PldAlert::firstOrCreate(
            ['rule' => $rule, 'loan_id' => $loan->id, 'loan_payment_id' => null],
            ['type' => $type, 'customer_id' => $loan->customer_id, 'description' => $description, 'amount' => $amount, 'status' => 'pendiente'],
        );

        if (! $alert->wasRecentlyCreated) {
            return null;
        }
        AuditLogger::record('pld.alert_raised', $alert, $loan->id, after: ['type' => $type, 'rule' => $rule, 'amount' => $amount], note: $description);

        return $alert;
    }
}
