<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Versión anterior de un documento de un expediente sellado; se conserva y no se borra. */
class DocumentVersion extends Model
{
    public $timestamps = false;

    protected $fillable = ['documentation_id', 'loan_id', 'name', 'type', 'path', 'sha256', 'size', 'verified_at', 'integrity_status', 'replaced_at', 'replaced_by'];

    protected $casts = ['verified_at' => 'datetime', 'replaced_at' => 'datetime', 'size' => 'integer'];

    public function delete()
    {
        throw new \LogicException('Las versiones de un expediente sellado no se pueden borrar.');
    }
}
