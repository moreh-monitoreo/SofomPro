<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Póliza capturada a mano (gastos, aportaciones de capital, fondeo, saldos iniciales…). */
class JournalEntry extends Model
{
    public const TYPES = ['ingreso' => 'Ingreso', 'egreso' => 'Egreso', 'diario' => 'Diario'];

    protected $fillable = ['date', 'type', 'concept', 'created_by'];

    protected $casts = ['date' => 'date:Y-m-d'];

    public function lines()
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
