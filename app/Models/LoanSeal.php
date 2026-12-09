<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sello del expediente: índice de documentos con sus huellas, encadenado al sello anterior. Inmutable. */
class LoanSeal extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['loan_id', 'sequence', 'reason', 'manifest', 'manifest_sha256', 'previous_sha256', 'created_by', 'created_at'];

    protected $casts = ['manifest' => 'array', 'created_at' => 'datetime'];

    public function update(array $attributes = [], array $options = [])
    {
        throw new \LogicException('Un sello del expediente no se puede modificar.');
    }

    public function delete()
    {
        throw new \LogicException('Un sello del expediente no se puede borrar.');
    }
}
