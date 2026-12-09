<?php

namespace App\Services\Cfdi;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Cliente mínimo de la API de Facturapi (timbrado, descarga y cancelación de CFDI). */
class FacturapiClient
{
    public function configured(): bool
    {
        return filled(config('promas.cfdi.facturapi_key'));
    }

    public function createInvoice(array $payload): array
    {
        return $this->json($this->request()->post('/invoices', $payload));
    }

    public function download(string $id, string $format): string
    {
        $response = $this->request()->get("/invoices/{$id}/{$format}");
        if (! $response->successful()) {
            throw new RuntimeException("Facturapi no entregó el {$format} ({$response->status()}).");
        }

        return $response->body();
    }

    /** Motivo 02: comprobante emitido con errores sin relación (el pago se revirtió). */
    public function cancel(string $id, string $motive = '02'): array
    {
        return $this->json($this->request()->delete("/invoices/{$id}?motive={$motive}"));
    }

    private function request(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Facturapi no está configurado (falta FACTURAPI_KEY).');
        }

        return Http::baseUrl(rtrim(config('promas.cfdi.facturapi_url'), '/'))
            ->withToken(config('promas.cfdi.facturapi_key'))
            ->acceptJson()->timeout(60);
    }

    private function json($response): array
    {
        if (! $response->successful()) {
            $message = $response->json('message') ?? $response->body();
            throw new RuntimeException('Facturapi: '.mb_substr((string) $message, 0, 500));
        }

        return $response->json() ?? [];
    }
}
