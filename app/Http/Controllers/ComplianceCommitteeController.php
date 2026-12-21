<?php

namespace App\Http\Controllers;

use App\Models\ComplianceCommitteeMember;
use App\Models\ComplianceCommitteeSession;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Pld\PldSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Comité de cumplimiento: integrantes vigentes, historial de altas y bajas, y registro de cuándo se avisó cada
 * cambio a la autoridad. Los avisos pendientes salen en el correo diario de PLD.
 */
class ComplianceCommitteeController extends Controller
{
    public function index(PldSettings $settings)
    {
        $days = (int) $settings->get('committee_notice_days');
        $map = fn (ComplianceCommitteeMember $m) => [
            'id' => $m->id,
            'name' => $m->name,
            'position' => $m->position,
            'role' => $m->role,
            'user' => $m->user?->name,
            'appointed_at' => $m->appointed_at->toDateString(),
            'appointment_reference' => $m->appointment_reference,
            'appointment_notified_at' => $m->appointment_notified_at?->toDateString(),
            'removed_at' => $m->removed_at?->toDateString(),
            'removal_reason' => $m->removal_reason,
            'removal_notified_at' => $m->removal_notified_at?->toDateString(),
        ];

        return Inertia::render('Pld/Committee', [
            'active' => ComplianceCommitteeMember::with('user:id,name')->active()->orderBy('appointed_at')->get()->map($map),
            'history' => ComplianceCommitteeMember::with('user:id,name')->whereNotNull('removed_at')->latest('removed_at')->get()->map($map),
            'pending' => collect(ComplianceCommitteeMember::pendingNotices($days))->map(fn ($n) => [
                'member_id' => $n['member']->id,
                'name' => $n['member']->name,
                'role' => $n['member']->role,
                'change' => $n['change'],
                'date' => $n['date']->toDateString(),
                'due_at' => $n['due_at']->toDateString(),
                'overdue' => $n['due_at']->endOfDay()->isPast(),
            ]),
            'sessions' => ComplianceCommitteeSession::withCount('alerts')->latest('held_at')->latest('id')->limit(100)->get()
                ->map(fn (ComplianceCommitteeSession $s) => [
                    'id' => $s->id,
                    'held_at' => $s->held_at->toDateString(),
                    'folio' => $s->folio,
                    'attendees' => ComplianceCommitteeMember::whereIn('id', $s->attendees ?? [])->pluck('name')->all(),
                    'agreements' => $s->agreements,
                    'has_minutes' => (bool) $s->minutes_path,
                    'alerts' => $s->alerts_count,
                ]),
            'roles' => ComplianceCommitteeMember::ROLES,
            'users' => User::whereNull('deactivated_at')->orderBy('name')->get(['id', 'name']),
            'noticeDays' => $days,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'position' => 'required|string|max:120',
            'role' => ['required', Rule::in(array_keys(ComplianceCommitteeMember::ROLES))],
            'user_id' => 'nullable|exists:users,id',
            'appointed_at' => 'required|date|before_or_equal:today',
            'appointment_reference' => 'nullable|string|max:255',
            'appointment_notified_at' => 'nullable|date|after_or_equal:appointed_at|before_or_equal:today',
        ], [
            'name.required' => 'Escribe el nombre del integrante.',
            'position.required' => 'Escribe su puesto en la empresa.',
            'role.required' => 'Indica su papel en el comité.',
            'appointed_at.required' => 'Indica la fecha del nombramiento.',
            'appointed_at.before_or_equal' => 'La fecha del nombramiento no puede ser futura.',
        ]);

        $unique = ['presidente', 'secretario', 'oficial'];
        if (in_array($data['role'], $unique, true) && ComplianceCommitteeMember::active()->where('role', $data['role'])->exists()) {
            throw ValidationException::withMessages(['role' => 'Ya hay un '.mb_strtolower(ComplianceCommitteeMember::ROLES[$data['role']]).' vigente: primero da de baja al actual.']);
        }

        $member = ComplianceCommitteeMember::create($data + ['created_by' => $request->user()->id]);
        AuditLogger::record('pld.committee_appointed', $member, null, after: $member->only('name', 'position', 'role', 'appointed_at'), note: $data['appointment_reference'] ?? null);

        return back()->with('success', 'Integrante dado de alta.'.($member->appointment_notified_at ? '' : ' Recuerda avisar el cambio a la autoridad.'));
    }

    public function remove(Request $request, ComplianceCommitteeMember $member)
    {
        $data = $request->validate([
            'removed_at' => 'required|date|before_or_equal:today|after_or_equal:'.$member->appointed_at->toDateString(),
            'removal_reason' => 'required|string|min:5|max:500',
        ], [
            'removed_at.required' => 'Indica la fecha de la baja.',
            'removed_at.after_or_equal' => 'La baja no puede ser anterior al nombramiento.',
            'removal_reason.required' => 'Escribe el motivo de la baja.',
        ]);
        if ($member->removed_at) {
            throw ValidationException::withMessages(['removed_at' => 'Este integrante ya está dado de baja.']);
        }

        $member->update($data);
        AuditLogger::record('pld.committee_removed', $member, null, after: ['removed_at' => $data['removed_at']], note: $data['removal_reason']);

        return back()->with('success', 'Integrante dado de baja. Recuerda avisar el cambio a la autoridad.');
    }

    /** Sesión del comité (con asistentes y acta) en la que después se dictaminan alertas. */
    public function storeSession(Request $request)
    {
        $data = $request->validate([
            'held_at' => 'required|date|before_or_equal:today',
            'folio' => 'nullable|string|max:60',
            'attendees' => 'required|array|min:2',
            'attendees.*' => 'integer|exists:compliance_committee_members,id',
            'agreements' => 'nullable|string|max:5000',
            'minutes' => 'nullable|file|mimes:pdf|max:10240',
        ], [
            'held_at.required' => 'Indica la fecha de la sesión.',
            'held_at.before_or_equal' => 'La sesión no puede ser futura.',
            'attendees.required' => 'Marca a los integrantes que asistieron.',
            'attendees.min' => 'Una sesión necesita al menos dos integrantes presentes.',
            'minutes.mimes' => 'El acta debe ser PDF.',
        ]);

        // Solo cuentan quienes eran integrantes vigentes el día de la sesión
        $heldAt = Carbon::parse($data['held_at']);
        $valid = ComplianceCommitteeMember::whereIn('id', $data['attendees'])
            ->whereDate('appointed_at', '<=', $heldAt)
            ->where(fn ($q) => $q->whereNull('removed_at')->orWhereDate('removed_at', '>=', $heldAt))
            ->pluck('id')->all();
        if (count($valid) !== count(array_unique($data['attendees']))) {
            throw ValidationException::withMessages(['attendees' => 'Algún asistente no era integrante vigente del comité en la fecha de la sesión.']);
        }

        $session = ComplianceCommitteeSession::create([
            'held_at' => $heldAt,
            'folio' => $data['folio'] ?? null,
            'attendees' => array_values(array_map('intval', $valid)),
            'agreements' => $data['agreements'] ?? null,
            'created_by' => $request->user()->id,
        ]);
        if ($file = $request->file('minutes')) {
            $session->update(['minutes_path' => Storage::disk(config('filesystems.documents'))
                ->putFileAs("pld/committee/sessions/{$session->id}", $file, 'acta-'.now()->format('YmdHis').'.pdf')]);
        }
        AuditLogger::record('pld.committee_session', $session, null, after: ['held_at' => $data['held_at'], 'folio' => $session->folio, 'attendees' => $session->attendees]);

        return back()->with('success', 'Sesión registrada. Ya puedes elegirla al dictaminar alertas.');
    }

    public function minutes(ComplianceCommitteeSession $session)
    {
        abort_unless($session->minutes_path, 404);
        AuditLogger::record('document.viewed', $session, null, note: 'Acta de sesión del comité de cumplimiento');

        return Storage::disk(config('filesystems.documents'))->download($session->minutes_path);
    }

    /** Registra que el alta o la baja ya se avisó a la autoridad. */
    public function notified(Request $request, ComplianceCommitteeMember $member)
    {
        $data = $request->validate([
            'change' => ['required', Rule::in(['alta', 'baja'])],
            'notified_at' => 'required|date|before_or_equal:today',
        ], ['notified_at.required' => 'Indica la fecha en que se presentó el aviso.']);

        $column = $data['change'] === 'alta' ? 'appointment_notified_at' : 'removal_notified_at';
        $since = $data['change'] === 'alta' ? $member->appointed_at : $member->removed_at;
        if (! $since) {
            throw ValidationException::withMessages(['change' => 'Este integrante no tiene baja registrada.']);
        }
        if (Carbon::parse($data['notified_at'])->lt($since)) {
            throw ValidationException::withMessages(['notified_at' => 'El aviso no puede ser anterior al cambio.']);
        }

        $member->update([$column => Carbon::parse($data['notified_at'])]);
        AuditLogger::record('pld.committee_notified', $member, null, after: ['change' => $data['change'], 'notified_at' => $data['notified_at']]);

        return back()->with('success', 'Aviso registrado.');
    }
}
