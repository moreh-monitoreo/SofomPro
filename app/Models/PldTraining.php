<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Curso de capacitación en PLD con el personal que lo tomó y su evaluación. */
class PldTraining extends Model
{
    public const MODALITIES = ['presencial' => 'Presencial', 'en_linea' => 'En línea'];

    protected $fillable = ['title', 'held_at', 'hours', 'modality', 'instructor', 'topics', 'evidence_path', 'created_by'];

    protected $casts = ['held_at' => 'date', 'hours' => 'float'];

    public function users()
    {
        return $this->belongsToMany(User::class, 'pld_training_user')->withPivot('score', 'passed');
    }
}
