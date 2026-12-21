<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un juego de parámetros de reportes (reservas, catálogo contable, layouts) guardado como JSON. */
class ReportSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by', 'validated_by', 'validated_at'];

    protected $casts = ['value' => 'array', 'validated_at' => 'datetime'];

    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
