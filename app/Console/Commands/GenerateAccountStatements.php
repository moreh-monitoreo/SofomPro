<?php

namespace App\Console\Commands;

use App\Services\AccountStatements;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Genera y envía los estados de cuenta del mes anterior. Corre con las tareas diarias: solo genera los que faltan,
 * así que en la práctica trabaja el día 1 de cada mes (o el primer día que haya visitas).
 */
class GenerateAccountStatements extends Command
{
    protected $signature = 'loans:statements {--period= : Mes a generar (AAAA-MM); por defecto el mes anterior} {--no-send : Solo genera, no envía correo}';

    protected $description = 'Genera y envía los estados de cuenta mensuales';

    public function handle(AccountStatements $statements): int
    {
        $period = $this->option('period')
            ? Carbon::createFromFormat('Y-m-d', $this->option('period').'-01')->startOfDay()
            : today()->subMonthNoOverflow()->startOfMonth();

        $loans = $statements->eligible($period);
        $failed = 0;
        foreach ($loans as $loan) {
            try {
                $statements->generate($loan, $period, ! $this->option('no-send'));
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                $this->warn("Préstamo {$loan->id}: {$e->getMessage()}");
            }
        }

        $this->info("Estados de cuenta de {$period->format('Y-m')}: ".($loans->count() - $failed)." generados, {$failed} con error.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
