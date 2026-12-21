<?php

namespace App\Http\Controllers;

use App\Models\ComplianceCommitteeMember;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Pld\PldSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
