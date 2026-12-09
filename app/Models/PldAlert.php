<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Alerta de PLD: operación relevante, inusual o interna preocupante; el oficial la dictamina. */
class PldAlert extends Model
{
    public const TYPES = [
        'relevante' => 'Operación relevante',
        'inusual' => 'Operación inusual',
        'interna' => 'Operación interna preocupante',
    ];

    public const STATUSES = [
        'pendiente' => 'Por dictaminar',
        'reportar' => 'Se reporta a la UIF',
        'no_reportar' => 'No se reporta',
    ];

    protected $fillable = ['type', 'rule', 'loan_id', 'customer_id', 'loan_payment_id', 'description', 'amount', 'status', 'resolution_note', 'resolved_by', 'resolved_at', 'created_by'];

    protected $casts = ['amount' => 'float', 'resolved_at' => 'datetime'];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
