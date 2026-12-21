<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Persona en una lista de sancionados o bloqueados (OFAC, ONU o Personas Bloqueadas de la UIF). */
class WatchlistEntry extends Model
{
    public const SOURCES = [
        'OFAC' => 'OFAC (EE. UU.)',
        'ONU' => 'Consejo de Seguridad de la ONU',
        'SAT69B' => 'Lista 69-B del SAT (operaciones inexistentes)',
        'UIF' => 'Personas Bloqueadas (UIF)',
    ];

    protected $fillable = ['source', 'external_id', 'name', 'normalized_name', 'aliases', 'birth_years', 'rfc', 'curp', 'program'];

    protected $casts = ['aliases' => 'array', 'birth_years' => 'array'];
}
