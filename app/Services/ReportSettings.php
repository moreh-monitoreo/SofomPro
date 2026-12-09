<?php

namespace App\Services;

use App\Models\ReportSetting;

/**
 * Lectura y guardado de los parámetros de reportes. Cada juego (reservas, contabilidad, regulatorios) define sus
 * valores iniciales; si nadie lo ha configurado se usan esos, marcados como provisionales.
 */
class ReportSettings
{
    /** @var array<string, ReportSetting|null> */
    private array $loaded = [];

    public function record(string $key): ?ReportSetting
    {
        if (! array_key_exists($key, $this->loaded)) {
            $this->loaded[$key] = ReportSetting::with('validator:id,name')->where('key', $key)->first();
        }

        return $this->loaded[$key];
    }

    public function value(string $key, array $defaults): array
    {
        return $this->record($key)?->value ?? $defaults;
    }

    public function isValidated(string $key): bool
    {
        return (bool) $this->record($key)?->validated_at;
    }

    /** Estado para mostrar: si es provisional, quién lo validó y cuándo. */
    public function status(string $key): array
    {
        $record = $this->record($key);

        return [
            'configured' => (bool) $record,
            'validated' => (bool) $record?->validated_at,
            'validated_at' => $record?->validated_at?->toDateTimeString(),
            'validated_by' => $record?->validator?->name,
            'updated_at' => $record?->updated_at?->toDateTimeString(),
        ];
    }

    /** Guarda nuevos parámetros; cualquier cambio los deja otra vez como provisionales. */
    public function put(string $key, array $value, ?int $userId): ReportSetting
    {
        $record = ReportSetting::firstOrNew(['key' => $key]);
        $before = $record->exists ? $record->value : null;

        $record->fill(['value' => $value, 'updated_by' => $userId]);
        if ($before !== $value) {
            $record->fill(['validated_by' => null, 'validated_at' => null]);
        }
        $record->save();
        unset($this->loaded[$key]);

        AuditLogger::record('report_settings.updated', $record, null, $before, $value, $key);

        return $record;
    }

    public function validate(string $key, array $defaults, int $userId): ReportSetting
    {
        $record = ReportSetting::firstOrNew(['key' => $key]);
        if (! $record->exists) {
            $record->value = $defaults;
        }
        $record->fill(['validated_by' => $userId, 'validated_at' => now()])->save();
        unset($this->loaded[$key]);

        AuditLogger::record('report_settings.validated', $record, null, null, $record->value, $key);

        return $record;
    }
}
