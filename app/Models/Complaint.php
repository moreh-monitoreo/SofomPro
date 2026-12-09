<?php

namespace App\Models;

use App\Support\BusinessDays;
use Illuminate\Database\Eloquent\Model;

/** Consulta, reclamación o aclaración atendida por la UNE. */
class Complaint extends Model
{
    public const TYPES = [
        'consulta' => 'Consulta',
        'reclamacion' => 'Reclamación',
        'aclaracion' => 'Aclaración',
    ];

    public const CHANNELS = [
        'portal' => 'Portal del cliente',
        'telefono' => 'Teléfono',
        'correo' => 'Correo electrónico',
        'sucursal' => 'Oficina',
        'condusef' => 'Turnada por CONDUSEF',
    ];

    public const RESOLUTIONS = [
        'favorable' => 'Favorable al cliente',
        'parcial' => 'Parcialmente favorable',
        'desfavorable' => 'No favorable al cliente',
    ];

    protected $fillable = [
        'folio', 'customer_id', 'loan_id', 'name', 'email', 'phone', 'type', 'channel', 'description', 'amount_claimed',
        'received_at', 'due_at', 'status', 'resolution', 'response', 'amount_refunded', 'responded_at', 'responded_by', 'created_by', 'alerted_at',
    ];

    protected $casts = [
        'received_at' => 'datetime',
        'due_at' => 'date:Y-m-d',
        'responded_at' => 'datetime',
        'alerted_at' => 'datetime',
        'amount_claimed' => 'float',
        'amount_refunded' => 'float',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'abierta';
    }

    /** Días hábiles que faltan para la fecha límite (negativo si ya venció). */
    public function businessDaysLeft(): int
    {
        return BusinessDays::between(today(), $this->due_at);
    }

    /** Folio consecutivo por año: UNE-2026-00001. */
    public static function nextFolio(): string
    {
        $year = now()->year;
        $last = static::where('folio', 'like', "UNE-{$year}-%")->lockForUpdate()->orderByDesc('folio')->value('folio');
        $next = $last ? ((int) substr($last, -5)) + 1 : 1;

        return sprintf('UNE-%d-%05d', $year, $next);
    }
}
