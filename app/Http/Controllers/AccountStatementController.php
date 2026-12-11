<?php

namespace App\Http\Controllers;

use App\Models\AccountStatement;
use App\Services\Expediente;

/** Descarga de un estado de cuenta: el cliente dueño del crédito o el equipo. */
class AccountStatementController extends Controller
{
    public function download(AccountStatement $statement, Expediente $expediente)
    {
        $statement->load('loan.customer', 'documentation');
        $user = auth()->user();
        abort_unless($user->isStaff() || $statement->loan->customer?->user_id === $user->id, 403);

        $disk = $expediente->disk();
        $path = $statement->documentation?->path;
        abort_unless($path && $disk->exists($path), 404, 'El estado de cuenta no se encuentra en el almacenamiento.');

        \App\Services\AuditLogger::record('statement.downloaded', $statement, $statement->loan_id, note: $statement->period_start->format('Y-m'));

        $name = 'estado-de-cuenta-'.$statement->period_start->format('Y-m').'.pdf';

        return response($disk->get($path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }
}
