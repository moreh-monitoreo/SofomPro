<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'status_id', 'email', 'phone', 'name', 'second_name', 'last_name', 'maiden_name', 'gender', 'birthday', 'state', 'country', 'rfc', 'curp', 'civil_status', 'level_study', 'own_car', 'economic_dependents', 'privacy_accepted_at', 'credit_check_authorized_at', 'consent_version', 'consent_ip', 'consent_user_agent', 'clabe', 'is_pep', 'pep_details', 'risk_level', 'risk_factors', 'risk_evaluated_at', 'wants_invoice', 'tax_name', 'tax_regime', 'tax_zip', 'cfdi_use', 'funds_source', 'owner_is_self', 'beneficial_owner', 'expected_monthly_amount', 'expected_monthly_operations', 'expected_payment_method', 'kyc_reviewed_at', 'kyc_reviewed_by', 'pld_suspended_at', 'pld_suspension_reason', 'pld_suspended_by', 'ine_key', 'efirma_serial'];

    // Nunca se serializa; el administrador la consulta solo desde el detalle del préstamo

    protected $casts = [
        'privacy_accepted_at' => 'datetime',
        'credit_check_authorized_at' => 'datetime',
        'is_pep' => 'boolean',
        'wants_invoice' => 'boolean',
        'risk_factors' => 'array',
        'risk_evaluated_at' => 'datetime',
        'owner_is_self' => 'boolean',
        'expected_monthly_amount' => 'float',
        'kyc_reviewed_at' => 'datetime',
        'pld_suspended_at' => 'datetime',
    ];

    protected $appends = ['full_name'];

    public function getFullNameAttribute()
    {
        $full_name = $this->name;
        if ($this->second_name) {
            $full_name .= ' ' . $this->second_name;
        }
        if ($this->last_name) {
            $full_name .= ' ' . $this->last_name;
        }
        if ($this->maiden_name) {
            $full_name .= ' ' . $this->maiden_name;
        }
        return $full_name;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        // Los datos del cliente forman parte de los expedientes que se conservan por el plazo legal
        static::deleting(function (Customer $customer) {
            if ($customer->hasRetainedRecords()) {
                throw new \LogicException('El cliente tiene expedientes que deben conservarse por el plazo legal; no se puede borrar.');
            }
        });
    }

    /** ¿Tiene algún expediente que se deba conservar? (su cuenta de acceso tampoco se borra) */
    public function hasRetainedRecords(): bool
    {
        $expediente = app(\App\Services\Expediente::class);

        return $this->loans()->get()->contains(fn ($loan) => $expediente->mustRetain($loan));
    }

    public function addresses()
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function loans()
    {
        return $this->hasMany(Loan::class);
    }

    public function employment()
    {
        return $this->hasOne(Employment::class);
    }

    public function references()
    {
        return $this->hasMany(CustomerReference::class);
    }

    public function status()
    {
        return $this->belongsTo(Status::class);
    }
}
