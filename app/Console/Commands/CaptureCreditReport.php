<?php

namespace App\Console\Commands;

use App\Services\CreditReportSnapshots;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** Toma la foto de la cartera al cierre del mes anterior (o del mes indicado), solo de los créditos que falten. */
class CaptureCreditReport extends Command
{
    protected $signature = 'credit-report:snapshot {--period= : Mes (AAAA-MM); por defecto el mes anterior}';

    protected $description = 'Guarda la foto mensual de la cartera para el reporte a Buró o Círculo de Crédito';

    public function handle(CreditReportSnapshots $snapshots): int
    {
        $period = $this->option('period')
            ? Carbon::createFromFormat('Y-m-d', $this->option('period').'-01')->startOfDay()
            : today()->subMonthNoOverflow()->startOfMonth();

        $taken = $snapshots->capture($period);
        $this->info("Foto de cartera de {$period->format('Y-m')}: {$taken} crédito(s).");

        return self::SUCCESS;
    }
}
