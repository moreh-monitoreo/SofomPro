<?php

namespace App\Console\Commands;

use App\Mail\ComplaintsDue;
use App\Models\Complaint;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Aviso diario a la UNE de las quejas abiertas que están por vencer o ya vencieron. */
class SendComplaintAlerts extends Command
{
    protected $signature = 'complaints:alerts';

    protected $description = 'Avisa de las quejas de la UNE próximas a vencer o vencidas';

    public function handle(): int
    {
        $limit = (int) config('promas.une.alert_business_days', 5);
        $due = Complaint::where('status', 'abierta')->orderBy('due_at')->get()
            ->filter(fn (Complaint $c) => $c->businessDaysLeft() <= $limit)
            ->values();

        if ($due->isEmpty()) {
            $this->info('No hay quejas próximas a vencer.');

            return self::SUCCESS;
        }

        $recipients = collect([config('promas.une.email')])
            ->merge(User::whereHas('roles', fn ($q) => $q->whereIn('name', ['Oficial de cumplimiento', 'Administrator']))->whereNull('deactivated_at')->pluck('email'))
            ->filter()->unique()->values();

        if ($recipients->isEmpty()) {
            $this->error('No hay destinatario: configura UNE_EMAIL o da de alta un Oficial de cumplimiento.');

            return self::FAILURE;
        }

        Mail::to($recipients->all())->send(new ComplaintsDue($due));
        Complaint::whereIn('id', $due->pluck('id'))->update(['alerted_at' => now()]);
        $this->info("Aviso enviado: {$due->count()} queja(s) por vencer o vencidas.");

        return self::SUCCESS;
    }
}
