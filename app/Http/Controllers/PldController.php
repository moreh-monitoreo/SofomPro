<?php

namespace App\Http\Controllers;

use App\Http\Responses\JsonResponse;
use App\Models\ComplianceCommitteeMember;
use App\Models\ComplianceCommitteeSession;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\AuditLogger;
use App\Services\Pld\KycReviews;
use App\Services\Pld\PldQuarterlyReport;
use App\Services\Pld\PldReporting;
use App\Services\Pld\PldRisk;
use App\Services\Pld\PldScreening;
use App\Services\Pld\PldSettings;
use App\Services\Pld\PldSuspension;
use App\Services\Pld\WatchlistImporter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bandeja del oficial de cumplimiento: coincidencias en listas, alertas, clientes de riesgo alto y listas. */
class PldController extends Controller
{
    public function index(PldSettings $settings, KycReviews $reviews, PldReporting $reporting, PldQuarterlyReport $quarterly)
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
                'subject' => $m->subject,
                'subject_name' => $m->subject_name,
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
                'needs_committee' => $a->needsCommittee(),
                'created_at' => $a->created_at->toIso8601String(),
            ]);

        $toReport = $reporting->pending()->take(200)->map(fn (PldAlert $a) => [
            'id' => $a->id,
            'type' => $a->type,
            'rule' => $a->rule,
            'description' => $a->description,
            'amount' => $a->amount,
            'loan_id' => $a->loan_id,
            'customer' => $a->customer?->full_name,
            'due_at' => $a->report_due_at?->toIso8601String(),
            'overdue' => (bool) $a->report_due_at?->isPast(),
        ])->values();

        $sessions = ComplianceCommitteeSession::latest('held_at')->latest('id')->limit(30)->get()
            ->map(fn ($s) => ['id' => $s->id, 'label' => $s->label(), 'held_at' => $s->held_at->toDateString()]);

        $suspended = Customer::whereNotNull('pld_suspended_at')->latest('pld_suspended_at')->limit(200)
            ->get(['id', 'name', 'second_name', 'last_name', 'maiden_name', 'pld_suspended_at', 'pld_suspension_reason'])
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->full_name, 'reason' => $c->pld_suspension_reason,
                'since' => $c->pld_suspended_at->toIso8601String(),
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
            'toReport' => $toReport,
            // Trimestre en curso y los cuatro anteriores
            'quarters' => collect(range(0, 4))->map(fn ($i) => $quarterly->summary(PldQuarterlyReport::periodOf(now()->copy()->firstOfQuarter()->subMonthsNoOverflow(3 * $i))) + ['closed' => $i > 0])->values(),
            'sessions' => $sessions,
            'suspended' => $suspended,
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

        if ($data['status'] !== 'confirmada' || ! $match->customer) {
            return JsonResponse::success(['id' => $match->id], 'Coincidencia descartada.');
        }

        $alert = app(PldSuspension::class)->suspend($match, $request->user()->id);

        return JsonResponse::success(['id' => $match->id, 'alert_id' => $alert->id],
            'Coincidencia confirmada: se suspendieron las operaciones con el cliente (sin desembolsos ni pagos). '
            .'Presenta el reporte a la autoridad a más tardar el '.$alert->report_due_at->format('d/m/Y H:i').'.');
    }

    /**
     * Dictamen de una alerta. Las inusuales y las internas preocupantes se dictaminan en una sesión del comité de
     * cumplimiento; al decidir "reportar" se calcula la fecha límite para presentar el reporte.
     */
    public function resolveAlert(Request $request, PldAlert $alert, PldReporting $reporting)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['reportar', 'no_reportar'])],
            'note' => 'required|string|min:10|max:1000',
            'committee_session_id' => [Rule::requiredIf($alert->needsCommittee()), 'nullable', 'integer', 'exists:compliance_committee_sessions,id'],
        ], [
            'note.required' => 'Escribe el dictamen.',
            'note.min' => 'Explica con más detalle el dictamen.',
            'committee_session_id.required' => 'Indica la sesión del comité en que se dictaminó (regístrala en Comité de cumplimiento).',
        ]);

        if ($alert->status !== 'pendiente') {
            return JsonResponse::error('Esta alerta ya se dictaminó.', 409);
        }
        $session = isset($data['committee_session_id']) ? ComplianceCommitteeSession::find($data['committee_session_id']) : null;
        if ($session && $session->held_at->endOfDay()->lt($alert->created_at)) {
            return JsonResponse::error('La sesión del comité es anterior a la alerta: elige la sesión en que se dictaminó.', 422);
        }

        $alert->forceFill([
            'status' => $data['status'],
            'resolution_note' => $data['note'],
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
            'committee_session_id' => $session?->id,
        ])->save();
        if ($data['status'] === 'reportar') {
            $alert->forceFill(['report_due_at' => $reporting->dueAt($alert->load('session'))])->save();
        }
        AuditLogger::record('pld.alert_resolved', $alert, $alert->loan_id, after: array_filter([
            'status' => $data['status'], 'type' => $alert->type, 'session' => $session?->label(),
            'report_due_at' => $alert->report_due_at?->toDateTimeString(),
        ]), note: $data['note']);

        return JsonResponse::success(['id' => $alert->id], $data['status'] === 'reportar'
            ? 'Dictamen: se reporta a la autoridad a más tardar el '.$alert->report_due_at->format('d/m/Y').'.'
            : 'Dictamen: no se reporta.');
    }

    /** Registra que el reporte ya se presentó, con el folio del acuse (y el acuse, si se adjunta). */
    public function markReported(Request $request, PldAlert $alert, PldReporting $reporting)
    {
        $data = $request->validate([
            'reported_at' => 'required|date|before_or_equal:today',
            'folio' => 'required|string|max:120',
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png,xml,txt|max:5120',
        ], [
            'reported_at.required' => 'Indica la fecha en que se presentó el reporte.',
            'reported_at.before_or_equal' => 'La fecha del reporte no puede ser futura.',
            'folio.required' => 'Captura el folio del acuse.',
        ]);

        if ($alert->status !== 'reportar' || $alert->reported_at) {
            return JsonResponse::error('Esta alerta no está pendiente de reportar.', 409);
        }
        $reportedAt = Carbon::parse($data['reported_at'])->setTimeFrom(now());
        if ($reportedAt->copy()->endOfDay()->lt($alert->created_at)) {
            return JsonResponse::error('El reporte no puede ser anterior a la alerta.', 422);
        }

        $path = null;
        if ($file = $request->file('receipt')) {
            $path = Storage::disk(config('filesystems.documents'))
                ->putFileAs("pld/reports/{$alert->id}", $file, 'acuse-'.now()->format('YmdHis').'.'.$file->extension());
        }
        $reporting->markReported($alert, $reportedAt, $data['folio'], $path, $request->user()->id);

        $late = $alert->report_due_at && $reportedAt->gt($alert->report_due_at);

        return JsonResponse::success(['id' => $alert->id], $late
            ? 'Reporte registrado fuera de plazo (vencía el '.$alert->report_due_at->format('d/m/Y').'). Queda constancia en la bitácora.'
            : 'Reporte registrado.');
    }

    /** Archivo de operaciones relevantes del trimestre (insumo para capturar el reporte en el SITI). */
    public function exportQuarter(string $period, PldQuarterlyReport $report): StreamedResponse
    {
        abort_unless(preg_match('/^\d{4}-T[1-4]$/', $period), 404);
        $rows = $report->rows($period);
        AuditLogger::record('data.exported', after: ['rows' => count($rows), 'period' => $period], note: 'Operaciones relevantes del trimestre');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Fecha de operación', 'Tipo de operación', 'Instrumento', 'Monto', 'Moneda', 'Crédito', 'Referencia', 'Nombre(s)',
                'Apellido paterno', 'Apellido materno', 'RFC', 'CURP', 'Fecha de nacimiento', 'Domicilio', 'Municipio', 'Estado', 'Código postal', 'Alerta']);
            foreach ($rows as $row) {
                fputcsv($out, array_values($row));
            }
            fclose($out);
        }, "relevantes-{$period}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Registra la presentación del reporte trimestral (aunque no haya operaciones) con el folio del acuse. */
    public function fileQuarter(Request $request, string $period, PldQuarterlyReport $report)
    {
        abort_unless(preg_match('/^\d{4}-T[1-4]$/', $period), 404);
        $data = $request->validate([
            'filed_at' => 'required|date|before_or_equal:today',
            'folio' => 'required|string|max:120',
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png,xml,txt|max:5120',
        ], [
            'filed_at.required' => 'Indica la fecha de presentación.',
            'folio.required' => 'Captura el folio del acuse.',
        ]);

        [, $end] = PldQuarterlyReport::range($period);
        if ($end->isFuture()) {
            return JsonResponse::error('El trimestre aún no termina.', 422);
        }
        if (\App\Models\PldQuarterlyFiling::where('period', $period)->exists()) {
            return JsonResponse::error('Ese trimestre ya tiene registrada su presentación.', 409);
        }
        $filedAt = Carbon::parse($data['filed_at'])->setTimeFrom(now());
        if ($filedAt->lt($end)) {
            return JsonResponse::error('La presentación no puede ser anterior al cierre del trimestre.', 422);
        }

        $path = null;
        if ($file = $request->file('receipt')) {
            $path = Storage::disk(config('filesystems.documents'))
                ->putFileAs("pld/quarterly/{$period}", $file, 'acuse-'.now()->format('YmdHis').'.'.$file->extension());
        }
        $filing = $report->file($period, $filedAt, $data['folio'], $path, $request->user()->id);

        return JsonResponse::success(['id' => $filing->id], "Reporte trimestral {$period} registrado: {$filing->operations} operación(es)"
            .($filing->filed_at->lte($filing->due_at) ? '.' : ', fuera de plazo (vencía el '.$filing->due_at->format('d/m/Y').').'));
    }

    /** Descarga del acuse del reporte (solo cumplimiento). */
    public function receipt(PldAlert $alert)
    {
        abort_unless($alert->report_receipt_path, 404);
        AuditLogger::record('document.viewed', $alert, $alert->loan_id, note: 'Acuse de reporte de PLD');

        return Storage::disk(config('filesystems.documents'))->download($alert->report_receipt_path);
    }

    /** El oficial levanta la suspensión (p. ej. la persona salió de la lista o lo ordenó la autoridad). */
    public function liftSuspension(Request $request, Customer $customer, PldSuspension $suspension)
    {
        $data = $request->validate(['note' => 'required|string|min:20|max:1000'], [
            'note.required' => 'Explica el fundamento para levantar la suspensión.',
            'note.min' => 'Explica con más detalle el fundamento (oficio, resolución o baja de la lista).',
        ]);
        if (! $customer->pld_suspended_at) {
            return JsonResponse::error('El cliente no tiene operaciones suspendidas.', 409);
        }
        $suspension->lift($customer, $request->user()->id, $data['note']);

        return JsonResponse::success(['id' => $customer->id], 'Suspensión levantada. Las coincidencias confirmadas siguen impidiendo aprobar créditos nuevos.');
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

        $rows = PldAlert::with('customer', 'loan:id,folio', 'session')->whereBetween('created_at', [$from, $to])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->orderBy('created_at')->get();

        \App\Services\AuditLogger::record('data.exported', after: ['rows' => count($rows)], note: 'Alertas de PLD');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Fecha', 'Tipo', 'Regla', 'Cliente', 'RFC', 'CURP', 'Crédito', 'Monto', 'Descripción', 'Dictamen', 'Fundamento del dictamen', 'Fecha de dictamen', 'Sesión del comité', 'Fecha límite de reporte', 'Fecha de reporte', 'Folio del acuse', 'En plazo']);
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
                    $a->session?->label(),
                    $a->report_due_at?->format('Y-m-d H:i'),
                    $a->reported_at?->format('Y-m-d'),
                    $a->report_folio,
                    $a->reported_at && $a->report_due_at ? ($a->reported_at->lte($a->report_due_at) ? 'Sí' : 'No') : '',
                ]);
            }
            fclose($out);
        }, 'alertas-pld-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
