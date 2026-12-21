<?php

namespace App\Http\Controllers;

use App\Models\ReserveSnapshot;
use App\Services\Regulatory\RegulatoryCalendar;
use App\Services\Reserves\ReserveSnapshots;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Calendario de reportes a autoridades y los archivos que el sistema prepara para cada uno. */
class RegulatoryController extends Controller
{
    public function index(RegulatoryCalendar $calendar, ReserveSnapshots $snapshots)
    {
        $previous = today()->subMonthNoOverflow()->startOfMonth();

        return Inertia::render('Reports/Regulatory', [
            'obligations' => $calendar->upcoming(),
            'reco' => $this->portfolio($previous, $snapshots),
        ]);
    }

    /** Cifras del RECO de un mes cerrado: cartera vigente (etapas 1 y 2), vencida (etapa 3) y número de contratos. */
    public function exportReco(Request $request, ReserveSnapshots $snapshots): StreamedResponse
    {
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        $period = Carbon::createFromFormat('!Y-m', $data['period']);
        abort_unless($period->copy()->endOfMonth()->lt(today()), 422, 'El mes aún no cierra.');
        $reco = $this->portfolio($period, $snapshots);

        return response()->streamDownload(function () use ($reco) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['RECO - Cartera total, vigente y vencida', $reco['label']]);
            fputcsv($out, ['Concepto', 'Número de contratos', 'Capital', 'Intereses devengados no cobrados', 'Saldo total']);
            foreach (['vigente' => 'Cartera vigente (etapas 1 y 2)', 'vencida' => 'Cartera vencida (etapa 3)', 'total' => 'Cartera total'] as $key => $label) {
                $r = $reco[$key];
                fputcsv($out, [$label, $r['contracts'], number_format($r['principal'], 2, '.', ''), number_format($r['interest'], 2, '.', ''), number_format($r['balance'], 2, '.', '')]);
            }
            fclose($out);
        }, 'reco-cartera-'.$reco['period'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function portfolio(Carbon $period, ReserveSnapshots $snapshots): array
    {
        $snapshots->capture($period);
        $rows = ReserveSnapshot::whereDate('period', $period->copy()->startOfMonth())->get();
        $sum = fn ($set) => [
            'contracts' => $set->count(),
            'principal' => round((float) $set->sum('principal_balance'), 2),
            'interest' => round((float) $set->sum('interest_balance'), 2),
            'balance' => round((float) $set->sum('principal_balance') + (float) $set->sum('interest_balance'), 2),
        ];

        return [
            'period' => $period->format('Y-m'),
            'label' => $period->locale('es')->translatedFormat('F Y'),
            'vigente' => $sum($rows->where('stage', '<', 3)),
            'vencida' => $sum($rows->where('stage', 3)),
            'total' => $sum($rows),
        ];
    }
}
