<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Estado de cuenta mensual de un crédito; el PDF vive en el expediente ({@see Documentation}). */
class AccountStatement extends Model
{
    protected $fillable = ['loan_id', 'period_start', 'period_end', 'documentation_id', 'totals', 'sent_at'];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'totals' => 'array',
        'sent_at' => 'datetime',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function documentation()
    {
        return $this->belongsTo(Documentation::class);
    }

    public function label(): string
    {
        return ucfirst($this->period_start->locale('es')->translatedFormat('F Y'));
    }
}
