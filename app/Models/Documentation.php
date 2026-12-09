<?php

namespace App\Models;

use App\Services\Expediente;
use Illuminate\Database\Eloquent\Model;

/**
 * Documento del expediente. Al guardarse calcula su huella SHA-256; si el expediente ya está sellado,
 * un reemplazo conserva la versión anterior, cualquier cambio agrega un sello nuevo y nada se puede borrar.
 */
class Documentation extends Model
{
    protected $fillable = ['loan_id', 'name', 'type', 'path', 'uploaded_by'];

    protected $casts = ['verified_at' => 'datetime', 'size' => 'integer'];

    protected static function booted(): void
    {
        static::saving(function (Documentation $document) {
            if ($document->isDirty('path')) {
                $document->applyFingerprint();
            }
        });

        static::updating(function (Documentation $document) {
            if ($document->isDirty('path') && $document->getOriginal('path') && app(Expediente::class)->isSealed($document->loan_id)) {
                DocumentVersion::create([
                    'documentation_id' => $document->id,
                    'loan_id' => $document->loan_id,
                    'name' => $document->getOriginal('name'),
                    'type' => $document->getOriginal('type'),
                    'path' => $document->getOriginal('path'),
                    'sha256' => $document->getOriginal('sha256'),
                    'size' => $document->getOriginal('size'),
                    'replaced_at' => now(),
                    'replaced_by' => auth()->id(),
                ]);
            }
        });

        static::saved(function (Documentation $document) {
            $changed = $document->wasRecentlyCreated || $document->wasChanged(['path', 'name', 'type']);
            if ($changed && $document->loan && app(Expediente::class)->isSealed($document->loan_id)) {
                $reason = $document->wasRecentlyCreated ? "Documento agregado: {$document->name}" : "Documento reemplazado: {$document->name}";
                app(Expediente::class)->seal($document->loan, $reason);
            }
        });

        static::deleting(function (Documentation $document) {
            if (app(Expediente::class)->isSealed($document->loan_id)) {
                throw new \LogicException('El expediente está sellado: sus documentos no se pueden borrar.');
            }
        });
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function versions()
    {
        return $this->hasMany(DocumentVersion::class);
    }

    /** Lee el archivo y guarda su huella y tamaño (sin guardar el registro). */
    public function applyFingerprint(): void
    {
        $print = app(Expediente::class)->fingerprint($this->path);
        $this->sha256 = $print['sha256'] ?? null;
        $this->size = $print['size'] ?? null;
        $this->verified_at = $print ? now() : null;
        $this->integrity_status = $print ? 'ok' : null;
    }

    /** Calcula la huella de un documento que aún no la tenía, sin disparar sellos nuevos. */
    public function refreshFingerprint(): void
    {
        $this->applyFingerprint();
        $this->saveQuietly();
    }
}
