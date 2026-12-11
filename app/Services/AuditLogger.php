<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Punto único para dejar rastro de las acciones sensibles (aprobar, mover dinero, tocar documentos, entrar al sistema).
 *
 * Cada registro guarda el hash del anterior (cadena de hashes): si alguien edita o borra un renglón directamente en la
 * base de datos, `php artisan audit:verify` lo detecta porque la cadena deja de cuadrar.
 */
class AuditLogger
{
    public static function record(string $action, ?Model $subject = null, ?int $loanId = null, ?array $before = null, ?array $after = null, ?string $note = null, ?int $userId = null): AuditLog
    {
        $attributes = [
            'user_id' => $userId ?? auth()->id(),
            'action' => $action,
            'loan_id' => $loanId,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'before' => $before,
            'after' => $after,
            'note' => $note ? mb_substr($note, 0, 255) : null,
            'ip' => request()?->ip(),
            // La fecha se fija aquí (y no con el valor por defecto de la base) porque forma parte del hash
            'created_at' => now()->startOfSecond(),
        ];

        return DB::transaction(function () use ($attributes) {
            // El bloqueo evita que dos registros simultáneos tomen el mismo "anterior" y partan la cadena
            $previous = AuditLog::query()->whereNotNull('hash')->orderByDesc('id')->lockForUpdate()->value('hash');

            $attributes['prev_hash'] = $previous;
            $attributes['hash'] = self::hash($attributes, $previous);

            return AuditLog::create($attributes);
        });
    }

    /** Hash de un registro encadenado al anterior. Se usa al crear y al verificar. */
    public static function hash(array $attributes, ?string $previous): string
    {
        $created = $attributes['created_at'] ?? null;
        $payload = [
            'user_id' => $attributes['user_id'] ?? null,
            'action' => $attributes['action'] ?? null,
            'loan_id' => $attributes['loan_id'] ?? null,
            'subject_type' => $attributes['subject_type'] ?? null,
            'subject_id' => $attributes['subject_id'] ?? null,
            'before' => $attributes['before'] ?? null,
            'after' => $attributes['after'] ?? null,
            'note' => $attributes['note'] ?? null,
            'ip' => $attributes['ip'] ?? null,
            'created_at' => $created instanceof \DateTimeInterface ? $created->format('Y-m-d H:i:s') : $created,
        ];

        return hash('sha256', ($previous ?? '').'|'.json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Forma canónica: llaves ordenadas y valores como texto. MySQL reordena las llaves de una columna JSON y puede
     * escribir 1500.0 como 1500; así el hash no cambia por cómo la base guarda el dato, solo si cambia el dato.
     */
    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);

            return array_map(fn ($v) => self::canonical($v), $value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $value === null ? null : (string) $value;
    }
}
