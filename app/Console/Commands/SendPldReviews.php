<?php

namespace App\Console\Commands;

use App\Mail\PldReviewsDue;
use App\Models\ComplianceCommitteeMember;
use App\Models\User;
use App\Services\Pld\KycReviews;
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

    protected $description = 'Avisa de expedientes por actualizar y avisos pendientes del comité de cumplimiento';

    public function handle(KycReviews $reviews, PldSettings $settings): int
    {
        $due = $reviews->due();
        $notices = ComplianceCommitteeMember::pendingNotices((int) $settings->get('committee_notice_days'));

        if ($due->isEmpty() && ! $notices) {
            $this->info('No hay expedientes por actualizar ni avisos del comité pendientes.');

            return self::SUCCESS;
        }

        $recipients = User::whereHas('roles', fn ($q) => $q->whereIn('name', User::COMPLIANCE_ROLES))
            ->whereNull('deactivated_at')->pluck('email')->filter()->unique()->values();
        if ($recipients->isEmpty()) {
            $this->error('No hay destinatario: da de alta un Oficial de cumplimiento.');

            return self::FAILURE;
        }

        Mail::to($recipients->all())->send(new PldReviewsDue($due, $notices));
        $this->info("Aviso enviado: {$due->count()} expediente(s) por actualizar, ".count($notices).' aviso(s) del comité pendientes.');

        return self::SUCCESS;
    }
}
