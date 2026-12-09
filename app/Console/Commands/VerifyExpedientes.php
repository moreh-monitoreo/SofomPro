<?php

namespace App\Console\Commands;

use App\Mail\IntegrityAlert;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Expediente;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Verificación de los expedientes: sella los aprobados que aún no tienen sello, vuelve a leer los archivos
 * (por tandas: cada uno se revisa al menos cada 30 días) y comprueba la cadena de sellos.
 * Si algo falta o cambió, avisa a los administradores y lo deja en la bitácora.
 */
class VerifyExpedientes extends Command
{
    protected $signature = 'expedientes:verify {--all : Revisa todos los archivos, no solo los que tocan hoy} {--limit=200 : Archivos a revisar por corrida}';

    protected $description = 'Verifica que los documentos de los expedientes sigan íntegros y sin cambios';

    public function handle(Expediente $expediente): int
    {
        $sealed = $expediente->sealPending();
        $problems = $expediente->verifyFiles((int) $this->option('limit'), (bool) $this->option('all'));
        $chains = $expediente->brokenChains();

        $this->info("Expedientes sellados por primera vez: {$sealed}. Archivos con problema: {$problems->count()}. Cadenas de sellos rotas: {$chains->count()}.");

        if ($problems->isEmpty() && $chains->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            AuditLogger::record('document.integrity_failed', null, $problem['loan_id'], after: $problem, note: $problem['status'] === 'missing' ? 'Archivo no encontrado' : 'El archivo cambió');
            $this->warn("Préstamo {$problem['loan_id']}: {$problem['kind']} «{$problem['name']}» ".($problem['status'] === 'missing' ? 'no se encuentra' : 'fue modificado'));
        }
        foreach ($chains as $loanId) {
            AuditLogger::record('document.integrity_failed', null, $loanId, note: 'La cadena de sellos del expediente no coincide');
            $this->warn("Préstamo {$loanId}: la cadena de sellos no coincide");
        }

        $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))->whereNull('deactivated_at')->pluck('email')->filter();
        if ($admins->isNotEmpty()) {
            try {
                Mail::to($admins->all())->send(new IntegrityAlert($problems, $chains));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Un problema de integridad no es una falla del comando: ya se avisó y se reintenta en la próxima corrida
        return self::SUCCESS;
    }
}
