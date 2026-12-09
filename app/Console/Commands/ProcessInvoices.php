<?php

namespace App\Console\Commands;

use App\Services\Cfdi\Invoicing;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Facturación diaria: arma la factura global del mes anterior (si toca) y timbra o cancela con el PAC lo
 * pendiente. Mientras el PAC no esté configurado, las facturas se quedan "por timbrar".
 */
class ProcessInvoices extends Command
{
    protected $signature = 'cfdi:process {--global= : Mes de la factura global (AAAA-MM); por defecto el anterior}';

    protected $description = 'Genera la factura global del mes y timbra las facturas pendientes';

    public function handle(Invoicing $invoicing): int
    {
        $period = $this->option('global')
            ? Carbon::createFromFormat('Y-m-d', $this->option('global').'-01')
            : today()->subMonthNoOverflow()->startOfMonth();

        $global = $invoicing->buildGlobal($period);
        if ($global) {
            $this->info("Factura global de {$period->format('Y-m')} por $".number_format($global->total, 2).' (por timbrar).');
        }

        $result = $invoicing->process();
        if ($result['skipped']) {
            $this->info('El timbrado no está configurado (falta: '.implode('; ', $invoicing->missing()).'): las facturas quedan por timbrar.');

            return self::SUCCESS;
        }
        $this->info("Timbradas: {$result['stamped']}. Con error: {$result['failed']}. Canceladas: {$result['cancelled']}.");

        return $result['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
