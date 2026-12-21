<?php

namespace App\Http\Controllers;

use App\Http\Responses\JsonResponse;
use App\Models\ComplianceCommitteeMember;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\AuditLogger;
use App\Services\Pld\KycReviews;
use App\Services\Pld\PldRisk;
use App\Services\Pld\PldScreening;
use App\Services\Pld\PldSettings;
use App\Services\Pld\WatchlistImporter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bandeja del oficial de cumplimiento: coincidencias en listas, alertas, clientes de riesgo alto y listas. */
class PldController extends Controller
{
    public function index(PldSettings $settings, KycReviews $reviews)
    {
        $matches = PldMatch::with('customer:id,name,second_name,last_name,maiden_name,rfc,curp,birthday', 'entry:id,program,rfc,curp,birth_years')
            ->where('status', 'pendiente')->latest('id')->limit(200)->get()
            ->map(fn (PldMatch $m) => [
                'id' => $m->id,
                'customer' => $m->customer?->only('id', 'full_name', 'rfc', 'curp', 'birthday'),
                'loan_id' => $m->loan_id,
                'source' => $m->source,
                'listed_name' => $m->listed_name,
                'program' => $m->entry?->program,
                'listed_rfc' => $m->entry?->rfc,
                'listed_curp' => $m->entry?->curp,
                'listed_years' => $m->entry?->birth_years,
                'matched_on' => $m->matched_on,
                'score' => $m->score,
                'created_at' => $m->created_at->toIso8601String(),
            ]);

        $alerts = PldAlert::with('customer:id,name,second_name,last_name,maiden_name')
            ->where('status', 'pendiente')->latest('id')->limit(200)->get()
            ->map(fn (PldAlert $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'rule' => $a->rule,
                'description' => $a->description,
                'amount' => $a->amount,
                'loan_id' => $a->loan_id,
                'customer' => $a->customer?->full_name,
                'created_at' => $a->created_at->toIso8601String(),
            ]);

        $highRisk = Customer::where('risk_level', 'alto')->latest('risk_evaluated_at')->limit(200)
            ->get(['id', 'name', 'second_name', 'last_name', 'maiden_name', 'risk_factors', 'risk_evaluated_at', 'is_pep'])
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->full_name, 'factors' => $c->risk_factors, 'is_pep' => $c->is_pep,
                'evaluated_at' => $c->risk_evaluated_at?->toIso8601String(),
                'loan_id' => $c->loans()->latest('id')->value('id'),
            ]);

        $lists = collect(WatchlistEntry::SOURCES)->map(function ($label, $source) {
            $last = DB::table('watchlist_imports')->where('source', $source)->latest('created_at')->first();
            $lastOk = DB::table('watchlist_imports')->where('source', $source)->where('status', 'ok')->max('created_at');

            return [
                'source' => $source,
                'label' => $label,
                'entries' => WatchlistEntry::where('source', $source)->count(),
                'last_ok' => $lastOk ? Carbon::parse($lastOk)->toIso8601String() : null,
                'last_error' => $last && $last->status === 'error' ? $last->message : null,
            ];
        })->values();

        return Inertia::render('Pld/Index', [
            'matches' => $matches,
            'alerts' => $alerts,
            'highRisk' => $highRisk,
            'lists' => $lists,
            'alertTypes' => PldAlert::TYPES,
            'kycDue' => $reviews->due()->take(200)->map(fn ($row) => [
                'id' => $row['customer']->id,
                'name' => $row['customer']->full_name,
                'level' => $row['level'],
                'last' => $row['last']->toDateString(),
                'due_at' => $row['due_at']->toDateString(),
                'loan_id' => $row['customer']->loans()->latest('id')->value('id'),
            ])->values(),
            'committeePending' => count(ComplianceCommitteeMember::pendingNotices((int) $settings->get('committee_notice_days'))),
            'riskLevels' => PldRisk::LEVELS,
            'settingsValidated' => $settings->status()['validated'],
            'config' => [
                'relevant_usd' => $settings->get('relevant_usd'),
                'usd_rate' => $settings->get('usd_rate'),
                'threshold' => $settings->get('match_threshold'),
            ],
        ]);
    }

    public function resolveMatch(Request $request, PldMatch $match)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['descartada', 'confirmada'])],
            'note' => 'required|string|min:10|max:1000',
        ], ['note.required' => 'Explica en qué te basaste para resolver la coincidencia.', 'note.min' => 'Explica con más detalle en qué te basaste.']);

        if ($match->status !== 'pendiente') {
            return JsonResponse::error('Esta coincidencia ya se resolvió.', 409);
        }

        $match->forceFill(['status' => $data['status'], 'resolution_note' => $data['note'], 'resolved_by' => $request->user()->id, 'resolved_at' => now()])->save();
        AuditLogger::record('pld.match_resolved', $match, $match->loan_id, after: ['status' => $data['status'], 'listed_name' => $match->listed_name], note: $data['note']);

        if ($match->customer) {
            app(PldRisk::class)->evaluate($match->customer, $match->loan_id ? Loan::find($match->loan_id) : null);
        }

        return JsonResponse::success(['id' => $match->id], $data['status'] === 'confirmada'
            ? 'Coincidencia confirmada: el cliente queda bloqueado. Si procede, presenta el reporte a la UIF.'
            : 'Coincidencia descartada.');
    }

    public function resolveAlert(Request $request, PldAlert $alert)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['reportar', 'no_reportar'])],
            'note' => 'required|string|min:10|max:1000',
        ], ['note.required' => 'Escribe el dictamen.', 'note.min' => 'Explica con más detalle el dictamen.']);

        if ($alert->status !== 'pendiente') {
            return JsonResponse::error('Esta alerta ya se dictaminó.', 409);
        }

        $alert->forceFill(['status' => $data['status'], 'resolution_note' => $data['note'], 'resolved_by' => $request->user()->id, 'resolved_at' => now()])->save();
        AuditLogger::record('pld.alert_resolved', $alert, $alert->loan_id, after: ['status' => $data['status'], 'type' => $alert->type], note: $data['note']);

        return JsonResponse::success(['id' => $alert->id], $data['status'] === 'reportar' ? 'Dictamen: se reporta a la UIF.' : 'Dictamen: no se reporta.');
    }

    /** Cualquier persona del equipo puede reportar una operación interna preocupante. */
    public function storeInternal(Request $request, int $id)
    {
        $loan = Loan::findOrFail($id);
        $data = $request->validate(['description' => 'required|string|min:10|max:1000'], [
            'description.required' => 'Describe qué te preocupa de la operación.',
            'description.min' => 'Describe con más detalle qué te preocupa.',
        ]);

        $alert = PldAlert::create([
            'type' => 'interna',
            'rule' => 'reporte_interno',
            'loan_id' => $loan->id,
            'customer_id' => $loan->customer_id,
            'description' => $data['description'],
            'status' => 'pendiente',
            'created_by' => $request->user()->id,
        ]);
        AuditLogger::record('pld.alert_raised', $alert, $loan->id, after: ['type' => 'interna'], note: $data['description']);

        return JsonResponse::success(['id' => $alert->id], 'Se envió al oficial de cumplimiento. El reporte es confidencial: no lo comentes con el cliente.');
    }

    public function refreshLists(Request $request, WatchlistImporter $importer, PldScreening $screening)
    {
        $results = $importer->importAll($request->user()->id);
        $found = collect($results)->contains('ok', true) ? $screening->screenActive() : 0;

        $summary = collect($results)->map(fn ($r, $s) => $r['ok'] ? "{$s}: {$r['entries']} personas" : "{$s}: error ({$r['error']})")->implode(' · ');

        return JsonResponse::success(['results' => $results, 'new_matches' => $found], "Listas actualizadas. {$summary}. Coincidencias nuevas: {$found}.");
    }

    public function uploadUif(Request $request, WatchlistImporter $importer, PldScreening $screening)
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:10240'], ['file.required' => 'Selecciona el archivo CSV de Personas Bloqueadas.']);

        $result = $importer->run('UIF', fn () => $importer->importUif((string) file_get_contents($request->file('file')->getRealPath())), $request->user()->id);
        if (! $result['ok']) {
            return JsonResponse::error('No se pudo cargar la lista: '.$result['error'], 422);
        }
        $found = $screening->screenActive();

        return JsonResponse::success(['entries' => $result['entries'], 'new_matches' => $found], "Lista de Personas Bloqueadas cargada: {$result['entries']} personas. Coincidencias nuevas: {$found}.");
    }

    /** El oficial confirma que revisó y actualizó el expediente de identificación del cliente. */
    public function reviewKyc(Request $request, Customer $customer, KycReviews $reviews)
    {
        $data = $request->validate(['note' => 'required|string|min:10|max:1000'], [
            'note.required' => 'Anota qué revisaste o actualizaste del expediente.',
            'note.min' => 'Describe con más detalle qué revisaste.',
        ]);
        $reviews->markReviewed($customer, $request->user()->id, $data['note']);

        return JsonResponse::success(['id' => $customer->id], 'Expediente marcado como revisado. El grado de riesgo se recalculó.');
    }

    /** Alertas del periodo (insumo para los reportes a la UIF). */
    public function exportAlerts(Request $request): StreamedResponse
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'type' => ['nullable', Rule::in(array_keys(PldAlert::TYPES))]]);
        $from = Carbon::parse($request->input('from', now()->firstOfQuarter()->toDateString()))->startOfDay();
        $to = Carbon::parse($request->input('to', now()->toDateString()))->endOfDay();

        $rows = PldAlert::with('customer', 'loan:id,folio')->whereBetween('created_at', [$from, $to])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->orderBy('created_at')->get();

        \App\Services\AuditLogger::record('data.exported', after: ['rows' => count($rows)], note: 'Alertas de PLD');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Fecha', 'Tipo', 'Regla', 'Cliente', 'RFC', 'CURP', 'Crédito', 'Monto', 'Descripción', 'Dictamen', 'Fundamento del dictamen', 'Fecha de dictamen']);
            foreach ($rows as $a) {
                fputcsv($out, [
                    $a->created_at->format('Y-m-d H:i'),
                    PldAlert::TYPES[$a->type] ?? $a->type,
                    $a->rule,
                    $a->customer?->full_name,
                    $a->customer?->rfc,
                    $a->customer?->curp,
                    $a->loan ? ($a->loan->folio ?: sprintf('PRM-%06d', $a->loan->id)) : '',
                    $a->amount !== null ? number_format($a->amount, 2, '.', '') : '',
                    $a->description,
                    PldAlert::STATUSES[$a->status] ?? $a->status,
                    $a->resolution_note,
                    $a->resolved_at?->format('Y-m-d'),
                ]);
            }
            fclose($out);
        }, 'alertas-pld-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
