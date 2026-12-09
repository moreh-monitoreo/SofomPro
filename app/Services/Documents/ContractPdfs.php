<?php

namespace App\Services\Documents;

use App\Models\Documentation;
use App\Models\Loan;
use App\Services\AuditLogger;
use App\Services\Expediente;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Versión PDF (no editable) de los documentos de Word del expediente: contrato y anexos.
 * Cada PDF se guarda como un documento más del expediente, ligado a su Word. Si el Word se regenera
 * (por ejemplo, al cambiar condiciones), el PDF queda marcado como desactualizado hasta volver a convertirlo.
 */
class ContractPdfs
{
    public function __construct(private DocxPdfConverter $converter, private Expediente $expediente)
    {
    }

    /** Documentos de Word del préstamo que se pueden convertir. */
    public function convertible(Loan $loan): Collection
    {
        return $loan->documentations()->whereNull('converted_from_id')->get()
            ->filter(fn (Documentation $d) => str_ends_with(strtolower($d->path), '.docx'))->values();
    }

    /** @return array{converted: list<Documentation>, failed: list<array{id: int, name: string, error: string}>, engine: string} */
    public function convert(Loan $loan, ?array $ids = null): array
    {
        $sources = $this->convertible($loan)->when($ids !== null, fn ($c) => $c->whereIn('id', $ids));
        $converted = [];
        $failed = [];
        $engine = $this->converter->engine();

        foreach ($sources as $source) {
            try {
                $converted[] = $this->convertOne($loan, $source, $engine);
            } catch (\Throwable $e) {
                report($e);
                $failed[] = ['id' => $source->id, 'name' => $source->name, 'error' => $e->getMessage()];
            }
        }

        return ['converted' => $converted, 'failed' => $failed, 'engine' => $engine];
    }

    private function convertOne(Loan $loan, Documentation $source, string &$engine): Documentation
    {
        $disk = $this->expediente->disk();
        if (! $disk->exists($source->path)) {
            throw new \RuntimeException('El archivo de Word no se encuentra en el almacenamiento.');
        }

        $result = $this->converter->convert($disk->get($source->path));
        $engine = $result['engine'];
        $path = "loans/{$loan->id}/pdf/".Str::slug($source->type ?: $source->name).'-'.now()->format('YmdHis').'-'.Str::lower(Str::random(6)).'.pdf';
        $disk->put($path, $result['pdf']);

        // Si ya había un PDF de este Word se reemplaza (en un expediente sellado la versión anterior se conserva)
        $pdf = $loan->documentations()->where('converted_from_id', $source->id)->first();
        $attributes = [
            'name' => preg_replace('/\s*\(PDF\)$/', '', $source->name).' (PDF)',
            'type' => $source->type.'_PDF',
            'path' => $path,
            'uploaded_by' => auth()->id(),
        ];
        if ($pdf) {
            $pdf->fill($attributes);
            $pdf->source_sha256 = $source->sha256;
            $pdf->save();
        } else {
            $pdf = new Documentation($attributes + ['loan_id' => $loan->id]);
            $pdf->converted_from_id = $source->id;
            $pdf->source_sha256 = $source->sha256;
            $pdf->save();
        }

        AuditLogger::record('document.converted', $pdf, $loan->id, after: ['source' => $source->name, 'engine' => $result['engine']], note: $pdf->name);

        return $pdf;
    }

    /** Estado de cada Word: sin PDF, PDF al día o PDF desactualizado (el Word cambió después de convertirlo). */
    public function status(Loan $loan): array
    {
        $documents = $loan->documentations()->get();
        $pdfs = $documents->whereNotNull('converted_from_id')->keyBy('converted_from_id');

        return $this->convertible($loan)->map(function (Documentation $source) use ($pdfs) {
            $pdf = $pdfs->get($source->id);

            return [
                'id' => $source->id,
                'name' => $source->name,
                'type' => $source->type,
                'updated_at' => $source->updated_at?->toIso8601String(),
                'pdf' => $pdf ? [
                    'id' => $pdf->id,
                    'created_at' => $pdf->updated_at?->toIso8601String(),
                    'outdated' => $pdf->source_sha256 !== null && $source->sha256 !== null && $pdf->source_sha256 !== $source->sha256,
                ] : null,
            ];
        })->values()->all();
    }
}
