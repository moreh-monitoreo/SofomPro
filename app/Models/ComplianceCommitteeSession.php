<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sesión del comité de cumplimiento en la que se dictaminan alertas (inusuales e internas preocupantes). */
class ComplianceCommitteeSession extends Model
{
    protected $fillable = ['held_at', 'folio', 'attendees', 'agreements', 'minutes_path', 'created_by'];

    protected $casts = ['held_at' => 'date', 'attendees' => 'array'];

    public function alerts()
    {
        return $this->hasMany(PldAlert::class, 'committee_session_id');
    }

    public function label(): string
    {
        return 'Sesión '.($this->folio ? "{$this->folio} " : '').'del '.$this->held_at->format('d/m/Y');
    }
}
