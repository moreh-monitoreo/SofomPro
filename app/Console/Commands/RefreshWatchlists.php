<?php

namespace App\Console\Commands;

use App\Services\Pld\PldScreening;
use App\Services\Pld\WatchlistImporter;
use Illuminate\Console\Command;

/** Actualiza las listas públicas (OFAC y ONU) si ya toca y vuelve a cotejar a los clientes activos. */
class RefreshWatchlists extends Command
{
    protected $signature = 'pld:refresh-lists {--force : Descarga aunque la última carga sea reciente}';

    protected $description = 'Actualiza las listas de PLD y vuelve a cotejar a los clientes';

    public function handle(WatchlistImporter $importer, PldScreening $screening): int
    {
        $results = $this->option('force')
            ? ['OFAC' => $importer->run('OFAC', fn () => $importer->importOfac()), 'ONU' => $importer->run('ONU', fn () => $importer->importUn())]
            : $importer->refreshIfDue();

        if (! $results) {
            $this->info('Las listas están al día.');

            return self::SUCCESS;
        }

        foreach ($results as $source => $r) {
            $r['ok'] ? $this->info("{$source}: {$r['entries']} personas.") : $this->error("{$source}: {$r['error']}");
        }

        $found = collect($results)->contains('ok', true) ? $screening->screenActive() : 0;
        $this->info("Coincidencias nuevas: {$found}.");

        return collect($results)->contains('ok', false) ? self::FAILURE : self::SUCCESS;
    }
}
