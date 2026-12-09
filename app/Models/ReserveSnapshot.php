<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reserva preventiva de un crédito al cierre de un mes. */
class ReserveSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'period', 'loan_id', 'stage', 'bucket', 'days_overdue', 'principal_balance', 'interest_balance', 'base_balance',
        'rate', 'reserve', 'method', 'params_validated', 'params_hash', 'created_at',
    ];

    protected $casts = [
        'period' => 'date:Y-m-d',
        'stage' => 'integer',
        'days_overdue' => 'integer',
        'principal_balance' => 'float',
        'interest_balance' => 'float',
        'base_balance' => 'float',
        'rate' => 'float',
        'reserve' => 'float',
        'params_validated' => 'boolean',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
