<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Foto de un crédito al cierre de un mes, para el reporte a la Sociedad de Información Crediticia. */
class CreditReportSnapshot extends Model
{
    public const UPDATED_AT = null;

    /** Forma de pago (MOP) según los días de atraso al cierre. */
    public const MOP = [
        '00' => 'Cuenta sin saldo vencido ni pagos aún exigibles',
        '01' => 'Al corriente',
        '02' => 'Atraso de 1 a 29 días',
        '03' => 'Atraso de 30 a 59 días',
        '04' => 'Atraso de 60 a 89 días',
        '05' => 'Atraso de 90 a 119 días',
        '06' => 'Atraso de 120 a 149 días',
        '07' => 'Atraso de 150 días o más',
    ];

    protected $fillable = [
        'period', 'loan_id', 'customer_id', 'account_status', 'credit_amount', 'installment_amount', 'installments_total',
        'current_balance', 'past_due_amount', 'past_due_installments', 'days_past_due', 'mop', 'opened_at',
        'last_payment_at', 'closed_at', 'borrower', 'created_at', 'in_clarification',
    ];

    protected $casts = [
        'period' => 'date:Y-m-d',
        'opened_at' => 'date:Y-m-d',
        'last_payment_at' => 'date:Y-m-d',
        'closed_at' => 'date:Y-m-d',
        'borrower' => 'array',
        'in_clarification' => 'boolean',
        'credit_amount' => 'float',
        'installment_amount' => 'float',
        'current_balance' => 'float',
        'past_due_amount' => 'float',
    ];

    public static function mopFor(int $days, bool $hasExigible): string
    {
        return match (true) {
            $days <= 0 => $hasExigible ? '01' : '00',
            $days < 30 => '02',
            $days < 60 => '03',
            $days < 90 => '04',
            $days < 120 => '05',
            $days < 150 => '06',
            default => '07',
        };
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
