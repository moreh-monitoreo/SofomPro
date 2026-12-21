<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Documento del programa de PLD. Cada versión se guarda por separado (no se reemplaza); la vigente de cada tipo es
 * la de aprobación más reciente.
 */
class PldDocument extends Model
{
    public const TYPES = [
        'manual' => 'Manual de PLD (documento de políticas, criterios, medidas y procedimientos)',
        'metodologia' => 'Metodología de evaluación de riesgos',
        'auditoria' => 'Informe de auditoría de PLD',
        'informe' => 'Informe anual del oficial o del comité',
        'otro' => 'Otro',
    ];

    /** Meses de vigencia esperada: pasado ese tiempo sin una versión nueva, se marca para revisión. */
    public const REVIEW_MONTHS = ['manual' => 12, 'metodologia' => 12, 'auditoria' => 12, 'informe' => 12];

    protected $fillable = ['type', 'title', 'version', 'approved_at', 'approved_by_body', 'path', 'sha256', 'notes', 'uploaded_by'];

    protected $casts = ['approved_at' => 'date'];

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
