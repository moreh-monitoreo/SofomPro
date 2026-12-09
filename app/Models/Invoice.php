<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Factura (CFDI) de intereses, moratorios, comisiones y penalizaciones con su IVA. */
class Invoice extends Model
{
    public const STATUSES = [
        'por_timbrar' => 'Por timbrar',
        'timbrada' => 'Timbrada',
        'error' => 'Error al timbrar',
        'cancelacion_pendiente' => 'Cancelación pendiente',
        'cancelada' => 'Cancelada',
    ];

    public const CONCEPTS = [
        'interest' => 'Intereses ordinarios',
        'moratory' => 'Intereses moratorios',
        'penalty' => 'Penalización por pago anticipado',
        'opening_fee' => 'Comisión por apertura',
    ];

    /** Regímenes fiscales del SAT más comunes para personas físicas (catálogo c_RegimenFiscal). */
    public const REGIMES = [
        '605' => '605 Sueldos y salarios',
        '606' => '606 Arrendamiento',
        '612' => '612 Actividades empresariales y profesionales',
        '621' => '621 Incorporación fiscal',
        '625' => '625 Plataformas tecnológicas',
        '626' => '626 Régimen simplificado de confianza (RESICO)',
        '616' => '616 Sin obligaciones fiscales',
    ];

    public const USES = [
        'G03' => 'G03 Gastos en general',
        'S01' => 'S01 Sin efectos fiscales',
        'CP01' => 'CP01 Pagos',
    ];

    protected $fillable = [
        'kind', 'loan_id', 'customer_id', 'loan_payment_id', 'period', 'payment_form', 'receiver', 'concepts', 'subtotal', 'iva', 'total',
        'status', 'pac_id', 'uuid', 'error', 'attempts', 'pdf_path', 'xml_path', 'stamped_at', 'cancelled_at',
    ];

    protected $casts = [
        'period' => 'date:Y-m-d',
        'receiver' => 'array',
        'concepts' => 'array',
        'subtotal' => 'float',
        'iva' => 'float',
        'total' => 'float',
        'stamped_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
