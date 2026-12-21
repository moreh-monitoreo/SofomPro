<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/** Integrante (vigente o histórico) del comité de comunicación y control / cumplimiento. */
class ComplianceCommitteeMember extends Model
{
    public const ROLES = [
        'presidente' => 'Presidente',
        'secretario' => 'Secretario',
        'vocal' => 'Vocal',
        'oficial' => 'Oficial de cumplimiento',
    ];

    protected $fillable = ['name', 'position', 'role', 'user_id', 'appointed_at', 'appointment_reference', 'appointment_notified_at', 'removed_at', 'removal_reason', 'removal_notified_at', 'created_by'];

    protected $casts = [
        'appointed_at' => 'date',
        'removed_at' => 'date',
        'appointment_notified_at' => 'datetime',
        'removal_notified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('removed_at');
    }

    /**
     * Movimientos que falta avisar a la autoridad, con su fecha límite.
     *
     * @return list<array{member: self, change: string, date: Carbon, due_at: Carbon}>
     */
    public static function pendingNotices(int $days): array
    {
        $pending = [];
        foreach (self::query()->where(fn ($q) => $q->whereNull('appointment_notified_at')
            ->orWhere(fn ($q) => $q->whereNotNull('removed_at')->whereNull('removal_notified_at')))->orderBy('appointed_at')->get() as $member) {
            if (! $member->appointment_notified_at) {
                $pending[] = ['member' => $member, 'change' => 'alta', 'date' => $member->appointed_at, 'due_at' => $member->appointed_at->copy()->addDays($days)];
            }
            if ($member->removed_at && ! $member->removal_notified_at) {
                $pending[] = ['member' => $member, 'change' => 'baja', 'date' => $member->removed_at, 'due_at' => $member->removed_at->copy()->addDays($days)];
            }
        }

        return $pending;
    }
}
