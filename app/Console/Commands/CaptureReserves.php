<?php

namespace App\Console\Commands;

use App\Services\Reserves\ReserveSnapshots;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** Calcula y guarda la reserva preventiva al cierre del mes anterior (o del mes indicado), solo de los créditos que falten. */
class CaptureReserves extends Command
{
    protected $signature = 'reserves:snapshot {--period= : Mes (AAAA-MM); por defecto el mes anterior}';

    protected $description = 'Guarda la estimación preventiva para riesgos crediticios al cierre de mes';

    public function handle(ReserveSnapshots $snapshots): int
    {
        $period = $this->option('period')
            ? Carbon::createFromFormat('Y-m-d', $this->option('period').'-01')->startOfDay()
            : today()->subMonthNoOverflow()->startOfMonth();

        $taken = $snapshots->capture($period);
        $this->info("Reservas de {$period->format('Y-m')}: {$taken} crédito(s).");

        return self::SUCCESS;
    }
}
