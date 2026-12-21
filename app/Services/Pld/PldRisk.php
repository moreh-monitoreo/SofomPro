<?php

namespace App\Services\Pld;

use App\Models\Customer;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PldMatch;

/**
 * Grado de riesgo del cliente (bajo, medio, alto) con una matriz de factores. Los factores y umbrales son una
 * propuesta inicial configurable; el oficial de cumplimiento debe validarlos contra el manual de PLD de la SOFOM.
 *
 * Alto directo: persona políticamente expuesta (o familiar) o coincidencia confirmada en listas.
 * Puntos: actividad vulnerable (2), recursos de un tercero (2), monto alto (1), estado de mayor riesgo (1), varios pagos en efectivo (1),
 * alertas inusuales previas (2). 0–1 bajo, 2–3 medio, 4 o más alto.
 */
class PldRisk
{
    public const LEVELS = ['bajo' => 'Bajo', 'medio' => 'Medio', 'alto' => 'Alto'];

    /** @return array{level: string, points: int, factors: list<string>} */
    public function evaluate(Customer $customer, ?Loan $loan = null, bool $save = true): array
    {
        $customer->loadMissing('employment', 'addresses');
        $config = app(PldSettings::class)->all();
        $factors = [];
        $points = 0;
        $forceHigh = false;

        if ($customer->is_pep) {
            $forceHigh = true;
            $factors[] = 'Persona políticamente expuesta o familiar cercano';
        }
        if (PldMatch::where('customer_id', $customer->id)->where('status', 'confirmada')->exists()) {
            $forceHigh = true;
            $factors[] = 'Coincidencia confirmada en listas';
        }

        $activity = $customer->employment?->pld_activity;
        if ($activity && $activity !== 'Ninguna de las anteriores') {
            $points += 2;
            $factors[] = "Actividad vulnerable: {$activity}";
        }

        if ($customer->owner_is_self === false) {
            $points += 2;
            $factors[] = 'Los recursos son de otra persona'.($customer->beneficial_owner ? ": {$customer->beneficial_owner}" : '');
        }

        $amount = (float) ($loan?->amount ?? $customer->loans()->latest('id')->value('amount'));
        if ($amount >= (float) $config['high_amount']) {
            $points++;
            $factors[] = 'Monto del crédito de $'.number_format($amount, 2).' o más';
        }

        $state = $customer->addresses->sortByDesc('id')->first()?->state ?? $customer->state;
        if ($state && collect($config['high_risk_states'])->contains(fn ($s) => mb_strtolower($s) === mb_strtolower($state))) {
            $points++;
            $factors[] = "Domicilio en zona de mayor riesgo: {$state}";
        }

        $cashPayments = LoanPayment::whereIn('loan_id', $customer->loans()->pluck('id'))
            ->whereNull('reverted_at')->where('method', 'EFECTIVO')->where('paid_at', '>=', now()->subMonths(6))->count();
        if ($cashPayments >= 3) {
            $points++;
            $factors[] = "{$cashPayments} pagos en efectivo en los últimos 6 meses";
        }

        $unusual = \App\Models\PldAlert::where('customer_id', $customer->id)->where('type', 'inusual')->where('status', '!=', 'no_reportar')->count();
        if ($unusual > 0) {
            $points += 2;
            $factors[] = "{$unusual} alerta(s) de operación inusual";
        }

        $level = $forceHigh || $points >= 4 ? 'alto' : ($points >= 2 ? 'medio' : 'bajo');
        if (! $factors) {
            $factors[] = 'Sin factores de riesgo identificados';
        }

        if ($save) {
            $before = $customer->risk_level;
            $customer->forceFill(['risk_level' => $level, 'risk_factors' => $factors, 'risk_evaluated_at' => now()])->saveQuietly();
            if ($before !== $level) {
                \App\Services\AuditLogger::record('pld.risk_changed', $customer, $loan?->id, before: ['risk_level' => $before], after: ['risk_level' => $level, 'factors' => $factors]);
            }
        }

        return ['level' => $level, 'points' => $points, 'factors' => $factors];
    }

    /** Documentos adicionales que se piden a un cliente de riesgo alto. */
    public function extraDocuments(string $level): array
    {
        return $level === 'alto' ? array_values(app(PldSettings::class)->get('high_risk_documents') ?? []) : [];
    }
}
