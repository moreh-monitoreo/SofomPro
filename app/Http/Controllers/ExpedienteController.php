<?php

namespace App\Http\Controllers;

use App\Models\DocumentVersion;
use App\Models\Loan;
use App\Models\LoanSeal;
use App\Services\AuditLogger;
use App\Services\Expediente;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** Descarga del expediente completo (documentos, versiones anteriores y sellos) para auditorías. */
class ExpedienteController extends Controller
{
    public function download(Request $request, int $id, Expediente $expediente): BinaryFileResponse
    {
        $loan = Loan::with(['customer', 'documentations'])->findOrFail($id);
        $disk = $expediente->disk();
        $folio = $loan->folio ?: sprintf('PRM-%06d', $loan->id);

        $zipPath = tempnam(sys_get_temp_dir(), 'exp');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);

        $index = [];
        $add = function ($record, string $folder) use ($zip, $disk, &$index) {
            $extension = pathinfo($record->path, PATHINFO_EXTENSION) ?: 'bin';
            $entry = "{$folder}/{$record->id}-".Str::slug($record->name ?: $record->type).".{$extension}";
            $content = null;
            try {
                $content = $disk->exists($record->path) ? $disk->get($record->path) : null;
            } catch (\Throwable $e) {
                report($e);
            }
            if ($content !== null) {
                $zip->addFromString($entry, $content);
            }
            $current = $content !== null ? hash('sha256', $content) : null;
            $index[] = [
                'archivo' => $content !== null ? $entry : null,
                'documento' => $record->name,
                'tipo' => $record->type,
                'sha256_registrado' => $record->sha256,
                'sha256_actual' => $current,
                'estado' => $content === null ? 'no se encuentra' : ($record->sha256 && $record->sha256 !== $current ? 'MODIFICADO' : 'íntegro'),
            ];
        };

        foreach ($loan->documentations->sortBy('id') as $document) {
            $add($document, 'documentos');
        }
        foreach (DocumentVersion::where('loan_id', $loan->id)->orderBy('id')->get() as $version) {
            $add($version, 'versiones-anteriores');
        }

        $seals = LoanSeal::where('loan_id', $loan->id)->orderBy('sequence')->get();
        $zip->addFromString('indice.json', json_encode([
            'folio' => $folio,
            'cliente' => $loan->customer?->full_name,
            'generado' => now()->toIso8601String(),
            'conservar_hasta' => $expediente->retentionUntil($loan)?->toDateString(),
            'cadena_de_sellos_valida' => $expediente->chainIsValid($loan),
            'archivos' => $index,
            'sellos' => $seals->map(fn ($s) => [
                'numero' => $s->sequence,
                'fecha' => $s->created_at->toIso8601String(),
                'motivo' => $s->reason,
                'sha256' => $s->manifest_sha256,
                'sha256_anterior' => $s->previous_sha256,
                'indice' => $s->manifest,
            ])->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('LEEME.txt', implode("\r\n", [
            "Expediente {$folio}",
            '',
            'indice.json lista cada archivo con la huella SHA-256 que se registró al guardarlo y la huella al descargarlo.',
            'Para comprobar un archivo: en Windows, "certutil -hashfile archivo SHA256"; en Mac o Linux, "shasum -a 256 archivo".',
            'Los sellos están encadenados: cada uno incluye la huella del anterior, así que cualquier cambio rompe la cadena.',
        ]));
        $zip->close();

        AuditLogger::record('expediente.exported', $loan, $loan->id, after: ['files' => count($index)]);

        return response()->download($zipPath, "expediente-{$folio}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
