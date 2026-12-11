<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Recalcula la cadena de hashes de la bitácora. Si un registro se editó, se borró o se insertó a mano directamente
 * en la base, el hash o el enlace con el anterior deja de cuadrar y el comando falla indicando el primer id afectado.
 */
class VerifyAuditLog extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Verifica que la bitácora de auditoría no se haya alterado (cadena de hashes)';

    public function handle(): int
    {
        $previous = null;
        $checked = 0;
        $problems = [];

        AuditLog::query()->whereNotNull('hash')->orderBy('id')->chunkById(500, function ($logs) use (&$previous, &$checked, &$problems) {
            foreach ($logs as $log) {
                $checked++;

                if ($log->prev_hash !== $previous) {
                    $problems[] = "#{$log->id}: no enlaza con el registro anterior (se borró o insertó un registro antes de este)";
                } elseif (! hash_equals($log->hash, AuditLogger::hash([
                    // Primero los valores ya convertidos (JSON a arreglo, fecha a Carbon); el resto, tal como está en la base
                    'before' => $log->before,
                    'after' => $log->after,
                    'created_at' => $log->created_at,
                ] + $log->getAttributes(), $previous))) {
                    $problems[] = "#{$log->id}: el contenido no coincide con su hash (se modificó)";
                }

                $previous = $log->hash;
                if (count($problems) >= 20) {
                    return false;
                }
            }
        });

        if ($problems) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }
            Log::critical('La bitácora de auditoría no pasó la verificación de integridad.', ['problems' => $problems]);

            return self::FAILURE;
        }

        $this->info("Bitácora íntegra: {$checked} registro(s) verificados.");

        return self::SUCCESS;
    }
}
