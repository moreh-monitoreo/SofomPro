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

    protected $fillable = ['type', 'rule', 'loan_id', 'customer_id', 'loan_payment_id', 'description', 'amount', 'status', 'resolution_note', 'resolved_by', 'resolved_at', 'created_by', 'committee_session_id', 'report_due_at', 'reported_at', 'report_folio', 'report_receipt_path', 'reported_by'];

    protected $casts = ['amount' => 'float', 'resolved_at' => 'datetime', 'report_due_at' => 'datetime', 'reported_at' => 'datetime'];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function payment()
    {
        return $this->belongsTo(LoanPayment::class, 'loan_payment_id');
    }

    public function session()
    {
        return $this->belongsTo(ComplianceCommitteeSession::class, 'committee_session_id');
    }

    /** Las inusuales y las internas preocupantes las dictamina el comité en sesión; las relevantes no se dictaminan. */
    public function needsCommittee(): bool
    {
        return in_array($this->type, ['inusual', 'interna'], true);
    }
}
