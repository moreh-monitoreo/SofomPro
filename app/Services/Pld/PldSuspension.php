<?php

namespace App\Services\Pld;

use App\Models\Customer;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Services\AuditLogger;

/**
 * Suspensión de operaciones con un cliente cuya coincidencia en listas (Personas Bloqueadas, OFAC, ONU o 69-B)
 * confirmó el oficial: no se desembolsa ni se registran pagos manuales ni en línea, y se genera de inmediato el
 * reporte a la autoridad con su plazo (horas). Solo el oficial levanta la suspensión, con fundamento.
 */
class PldSuspension
{
    public function __construct(private PldReporting $reporting) {}

    public static function isSuspended(?Customer $customer): bool
    {
        return (bool) $customer?->pld_suspended_at;
    }

    public static function message(): string
    {
        return 'Las operaciones con este cliente están suspendidas por una coincidencia confirmada en listas de PLD. Consulta al oficial de cumplimiento.';
    }

    public function suspend(PldMatch $match, int $userId): PldAlert
    {
        $customer = $match->customer;
        $who = $match->subject === 'propietario_real' ? "el propietario real de los recursos ({$match->subject_name})" : 'el cliente';
        $reason = "Coincidencia confirmada: {$who} aparece en {$match->source} como {$match->listed_name}.";

        if (! $customer->pld_suspended_at) {
            $customer->forceFill(['pld_suspended_at' => now(), 'pld_suspension_reason' => mb_substr($reason, 0, 500), 'pld_suspended_by' => $userId])->saveQuietly();
            AuditLogger::record('pld.customer_suspended', $customer, $match->loan_id, after: ['match_id' => $match->id, 'source' => $match->source], note: $reason);
        }

        // El reporte a la autoridad no espera al comité: la confirmación del oficial ya es el dictamen
        $alert = PldAlert::firstOrCreate(
            ['rule' => 'persona_bloqueada', 'customer_id' => $customer->id, 'loan_payment_id' => null, 'description' => $reason],
            [
                'type' => 'inusual',
                'loan_id' => $match->loan_id ?? $customer->loans()->latest('id')->value('id'),
                'status' => 'reportar',
                'resolution_note' => $match->resolution_note,
                'resolved_by' => $userId,
                'resolved_at' => now(),
                'created_by' => $userId,
            ],
        );
        if ($alert->wasRecentlyCreated) {
            $alert->forceFill(['report_due_at' => $this->reporting->dueAt($alert)])->save();
            AuditLogger::record('pld.alert_raised', $alert, $alert->loan_id, after: ['type' => 'inusual', 'rule' => 'persona_bloqueada'], note: $reason);
        }

        return $alert;
    }

    public function lift(Customer $customer, int $userId, string $note): void
    {
        $before = $customer->pld_suspension_reason;
        $customer->forceFill(['pld_suspended_at' => null, 'pld_suspension_reason' => null, 'pld_suspended_by' => null])->saveQuietly();
        AuditLogger::record('pld.customer_unsuspended', $customer, $customer->loans()->latest('id')->value('id'), before: ['reason' => $before], note: $note);
    }
}
