<?php

namespace App\Services\Pld;

use App\Models\PldAlert;
use App\Services\AuditLogger;
use App\Support\BusinessDays;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Plazos y acuses de los reportes de PLD a la autoridad (plazos en PldSettings; el oficial los valida):
 * - Persona bloqueada: N horas desde que se confirma la coincidencia.
 * - Relevante: N días hábiles después del cierre del trimestre en que ocurrió.
 * - Inusual e interna preocupante: N días hábiles desde la sesión del comité que la dictaminó.
 */
class PldReporting
{
    public function __construct(private PldSettings $settings) {}

    public function dueAt(PldAlert $alert): Carbon
    {
        if ($alert->rule === 'persona_bloqueada') {
            return Carbon::parse($alert->created_at)->addHours((int) $this->settings->get('blocked_report_hours'));
        }
        if ($alert->type === 'relevante') {
            return BusinessDays::add(Carbon::parse($alert->created_at)->lastOfQuarter(), (int) $this->settings->get('relevant_report_business_days'))->endOfDay();
        }
        $from = $alert->session?->held_at ?? $alert->resolved_at ?? $alert->created_at;

        return BusinessDays::add(Carbon::parse($from), (int) $this->settings->get('unusual_report_business_days'))->endOfDay();
    }

    /** Alertas dictaminadas para reportar que aún no se presentan, de la fecha límite más próxima a la más lejana. */
    public function pending(): Collection
    {
        return PldAlert::with('customer:id,name,second_name,last_name,maiden_name')
            ->where('status', 'reportar')->whereNull('reported_at')->orderBy('report_due_at')->get();
    }

    /** Las vencidas o que vencen dentro de los próximos N días hábiles (para el aviso diario). */
    public function dueSoon(int $businessDays = 2): Collection
    {
        $limit = BusinessDays::add(now(), $businessDays)->endOfDay();

        return $this->pending()->filter(fn (PldAlert $a) => $a->report_due_at && $a->report_due_at->lte($limit))->values();
    }

    public function markReported(PldAlert $alert, Carbon $reportedAt, string $folio, ?string $receiptPath, int $userId): void
    {
        $alert->forceFill([
            'reported_at' => $reportedAt,
            'report_folio' => $folio,
            'report_receipt_path' => $receiptPath,
            'reported_by' => $userId,
        ])->save();

        AuditLogger::record('pld.alert_reported', $alert, $alert->loan_id, after: [
            'reported_at' => $reportedAt->toDateTimeString(),
            'folio' => $folio,
            'on_time' => ! $alert->report_due_at || $reportedAt->lte($alert->report_due_at),
        ]);
    }
}
