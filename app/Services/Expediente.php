<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\DocumentVersion;
use App\Models\Loan;
use App\Models\LoanSeal;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Conservación íntegra e inalterable del expediente de crédito.
 *
 * - Cada documento guarda su huella SHA-256 al guardarse ({@see Documentation}).
 * - Al aprobar, el expediente se sella: se guarda el índice de documentos con sus huellas y la huella del índice.
 *   Cada cambio posterior (documento nuevo o versión nueva) agrega otro sello encadenado al anterior.
 * - Un expediente sellado no pierde nada: los documentos no se borran y los reemplazos conservan la versión anterior.
 * - Una verificación periódica vuelve a leer los archivos y compara su huella; también revisa la cadena de sellos.
 * - Se conserva al menos RETENTION_YEARS años desde que el crédito se liquida o la solicitud se rechaza.
 */
class Expediente
{
    public const RETENTION_YEARS = 10;

    /** Cada cuántos días se vuelve a leer un archivo ya verificado. */
    public const VERIFY_EVERY_DAYS = 30;

    public function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.documents'));
    }

    /** @return array{sha256: string, size: int}|null null si el archivo no existe o no se pudo leer */
    public function fingerprint(?string $path): ?array
    {
        if (blank($path)) {
            return null;
        }

        try {
            $disk = $this->disk();
            if (! $disk->exists($path)) {
                return null;
            }
            $stream = $disk->readStream($path);
            if (! $stream) {
                return null;
            }
            $context = hash_init('sha256');
            $size = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    break;
                }
                $size += strlen($chunk);
                hash_update($context, $chunk);
            }
            fclose($stream);

            return ['sha256' => hash_final($context), 'size' => $size];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function isSealed(Loan|int $loan): bool
    {
        return LoanSeal::where('loan_id', $loan instanceof Loan ? $loan->id : $loan)->exists();
    }

    /** Agrega un sello con el estado actual del expediente, encadenado al anterior. */
    public function seal(Loan $loan, string $reason, ?int $userId = null): LoanSeal
    {
        return DB::transaction(function () use ($loan, $reason, $userId) {
            // Bloquea los sellos del préstamo para que dos sellos simultáneos no tomen el mismo número
            $last = LoanSeal::where('loan_id', $loan->id)->lockForUpdate()->orderByDesc('sequence')->first();

            foreach ($loan->documentations()->whereNull('sha256')->get() as $document) {
                $document->refreshFingerprint();
            }

            $manifest = $this->manifest($loan);
            $previous = $last?->manifest_sha256;

            $seal = LoanSeal::create([
                'loan_id' => $loan->id,
                'sequence' => ($last?->sequence ?? 0) + 1,
                'reason' => mb_substr($reason, 0, 255),
                'manifest' => $manifest,
                'manifest_sha256' => self::hashManifest($manifest, $previous),
                'previous_sha256' => $previous,
                'created_by' => $userId ?? auth()->id(),
                'created_at' => now(),
            ]);

            AuditLogger::record('expediente.sealed', $seal, $loan->id, after: [
                'sequence' => $seal->sequence,
                'documents' => count($manifest['documents']),
                'manifest_sha256' => $seal->manifest_sha256,
            ], note: $reason);

            return $seal;
        });
    }

    /** Índice del expediente: solo textos y enteros, para que la huella no dependa de cómo la base guarda el JSON. */
    public function manifest(Loan $loan): array
    {
        $row = fn ($d) => [
            'id' => (int) $d->id,
            'type' => (string) $d->type,
            'name' => (string) $d->name,
            'path' => (string) $d->path,
            'sha256' => (string) $d->sha256,
            'size' => (int) $d->size,
        ];

        return [
            'loan_id' => (int) $loan->id,
            'documents' => $loan->documentations()->orderBy('id')->get()->map($row)->values()->all(),
            'versions' => DocumentVersion::where('loan_id', $loan->id)->orderBy('id')->get()
                ->map(fn ($v) => $row($v) + ['documentation_id' => (int) $v->documentation_id, 'replaced_at' => $v->replaced_at->toIso8601String()])
                ->values()->all(),
        ];
    }

    public static function hashManifest(array $manifest, ?string $previous): string
    {
        return hash('sha256', ($previous ?? '').'|'.json_encode(self::canonical($manifest), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Revisa que cada sello coincida con su índice y con el sello anterior. */
    public function chainIsValid(Loan|int $loan): bool
    {
        $previous = null;
        foreach (LoanSeal::where('loan_id', $loan instanceof Loan ? $loan->id : $loan)->orderBy('sequence')->get() as $seal) {
            if ($seal->previous_sha256 !== $previous || self::hashManifest($seal->manifest, $previous) !== $seal->manifest_sha256) {
                return false;
            }
            $previous = $seal->manifest_sha256;
        }

        return true;
    }

    /** Desde qué fecha se puede dejar de conservar; null mientras el crédito sigue vigente o la solicitud abierta. */
    public function retentionUntil(Loan $loan): ?Carbon
    {
        $closed = $loan->paid_at ?? $loan->reject_at;

        return $closed ? Carbon::parse($closed)->addYears(self::RETENTION_YEARS)->startOfDay() : null;
    }

    /** Un préstamo con solicitud enviada, aprobado o rechazado no se borra mientras corre el plazo de conservación. */
    public function mustRetain(Loan $loan): bool
    {
        if (! $loan->submitted_at && ! $loan->approved_at && ! $loan->reject_at && ! $this->isSealed($loan)) {
            return false;
        }
        $until = $this->retentionUntil($loan);

        return ! $until || $until->isFuture();
    }

    /** Sella los expedientes aprobados que aún no tienen sello (préstamos aprobados antes de esta función). */
    public function sealPending(int $limit = 50): int
    {
        $loans = Loan::whereNotNull('approved_at')->whereDoesntHave('seals')->orderBy('id')->limit($limit)->get();
        foreach ($loans as $loan) {
            $this->seal($loan, 'Sellado inicial del expediente aprobado');
        }

        return $loans->count();
    }

    /**
     * Vuelve a leer los archivos que nunca se verificaron o cuya última verificación ya es vieja.
     *
     * @return Collection<int, array{loan_id: int, kind: string, id: int, name: string, status: string}>
     */
    public function verifyFiles(int $limit = 200, bool $all = false): Collection
    {
        $problems = collect();
        $stale = now()->subDays(self::VERIFY_EVERY_DAYS);
        $due = fn ($q) => $all ? $q : $q->where(fn ($w) => $w->whereNull('verified_at')->orWhere('verified_at', '<', $stale));

        $documents = $due(Documentation::query())->orderByRaw('verified_at is not null')->orderBy('verified_at')->limit($limit)->get();
        foreach ($documents as $document) {
            $status = $this->check($document);
            if ($status !== 'ok') {
                $problems->push(['loan_id' => (int) $document->loan_id, 'kind' => 'documento', 'id' => $document->id, 'name' => $document->name, 'status' => $status]);
            }
        }

        $versions = $due(DocumentVersion::query())->orderByRaw('verified_at is not null')->orderBy('verified_at')->limit($limit)->get();
        foreach ($versions as $version) {
            $status = $this->check($version);
            if ($status !== 'ok') {
                $problems->push(['loan_id' => (int) $version->loan_id, 'kind' => 'versión anterior', 'id' => $version->id, 'name' => $version->name, 'status' => $status]);
            }
        }

        return $problems;
    }

    /** @return Collection<int, int> ids de préstamos cuya cadena de sellos no cuadra */
    public function brokenChains(): Collection
    {
        return LoanSeal::query()->distinct()->pluck('loan_id')->reject(fn ($id) => $this->chainIsValid($id))->values();
    }

    /** Compara el archivo con su huella; si aún no tenía huella, la toma como punto de partida. */
    private function check(Documentation|DocumentVersion $record): string
    {
        $print = $this->fingerprint($record->path);
        $status = match (true) {
            $print === null => 'missing',
            $record->sha256 === null => 'ok',
            $print['sha256'] !== $record->sha256 => 'altered',
            default => 'ok',
        };

        $values = ['verified_at' => now(), 'integrity_status' => $status];
        if ($record->sha256 === null && $print) {
            $values += ['sha256' => $print['sha256'], 'size' => $print['size']];
        }
        // Escritura directa: la verificación no debe disparar los eventos de guardado ni sellos nuevos
        DB::table($record->getTable())->where('id', $record->id)->update($values);

        return $status;
    }

    /** Canonicaliza el arreglo (llaves ordenadas) para que la huella sea siempre la misma. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'canonical'], $value);
    }
}
