<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Presentación del reporte trimestral de operaciones relevantes, con el folio de su acuse. */
class PldQuarterlyFiling extends Model
{
    protected $fillable = ['period', 'operations', 'total_amount', 'due_at', 'filed_at', 'folio', 'receipt_path', 'filed_by'];

    protected $casts = ['total_amount' => 'float', 'due_at' => 'datetime', 'filed_at' => 'datetime'];
}
