<?php

namespace App\Console\Commands;

use App\Mail\PldReviewsDue;
use App\Models\ComplianceCommitteeMember;
use App\Models\User;
use App\Services\Pld\KycReviews;
use App\Services\Pld\PldReporting;
use App\Services\Pld\PldSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Aviso diario al oficial de cumplimiento: expedientes de clientes con crédito vigente que ya toca actualizar y
 * cambios del comité de cumplimiento que falta avisar a la autoridad.
 */
class SendPldReviews extends Command
{
    protected $signature = 'pld:kyc-reviews';

    protected $description = 'Avisa de expedientes por actualizar, avisos pendientes del comité y reportes de PLD por vencer';

    public function handle(KycReviews $reviews, PldSettings $settings, PldReporting $reporting, \App\Services\Pld\PldQuarterlyReport $quarterly): int
    {
        $due = $reviews->due();
        $notices = ComplianceCommitteeMember::pendingNotices((int) $settings->get('committee_notice_days'));
        $reports = $reporting->dueSoon();
        $quarter = $quarterly->pendingFiling();

        if ($due->isEmpty() && ! $notices && $reports->isEmpty() && ! $quarter) {
            $this->info('No hay expedientes por actualizar, avisos del comité ni reportes por vencer.');

            return self::SUCCESS;
        }

        $recipients = User::whereHas('roles', fn ($q) => $q->whereIn('name', User::COMPLIANCE_ROLES))
            ->whereNull('deactivated_at')->pluck('email')->filter()->unique()->values();
        // Sin oficial no hay a quién avisar, pero no se marca como fallida toda la corrida diaria (los pendientes
        // siguen a la vista en la bandeja de PLD)
        if ($recipients->isEmpty()) {
            $this->warn('Hay pendientes de PLD pero no hay destinatario: da de alta un Oficial de cumplimiento.');

            return self::SUCCESS;
        }

        Mail::to($recipients->all())->send(new PldReviewsDue($due, $notices, $reports, $quarter));
        $this->info("Aviso enviado: {$due->count()} expediente(s) por actualizar, ".count($notices).' aviso(s) del comité pendientes, '.$reports->count().' reporte(s) por vencer o vencidos'
            .($quarter ? ", reporte trimestral {$quarter['period']} sin presentar" : '').'.');

        return self::SUCCESS;
    }
}
