<?php

namespace App\Services\Cfdi;

use App\Models\Invoice;

/** Timbrado con Facturapi (alternativa a FacturaCenter): Facturapi arma, sella y timbra con el CSD cargado en su panel. */
class FacturapiPac implements Pac
{
    public function __construct(private FacturapiClient $client)
    {
    }

    public function configured(): bool
    {
        return ! $this->missing();
    }

    public function missing(): array
    {
        return array_values(array_filter([
            blank(config('promas.cfdi.facturapi_key')) ? 'FACTURAPI_KEY (llave de la cuenta de Facturapi; el CSD se sube en su panel)' : null,
            blank(config('promas.cfdi.product_key')) ? 'CFDI_PRODUCT_KEY (clave de producto o servicio del SAT que indique el contador)' : null,
            blank(config('promas.cfdi.issuer_zip')) ? 'CFDI_ISSUER_ZIP (C.P. del domicilio fiscal de la SOFOM)' : null,
        ]));
    }

    public function stamp(Invoice $invoice): array
    {
        $response = $this->client->createInvoice($this->payload($invoice));
        $id = $response['id'] ?? null;
        $files = ['xml' => null, 'pdf' => null];
        if ($id) {
            foreach (array_keys($files) as $format) {
                try {
                    $files[$format] = $this->client->download($id, $format);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return ['uuid' => $response['uuid'] ?? null, 'pac_id' => $id] + $files;
    }

    public function cancel(Invoice $invoice): void
    {
        $this->client->cancel((string) $invoice->pac_id);
    }

    /** Cuerpo de la factura para Facturapi (CFDI 4.0, pago en una sola exhibición). */
    public function payload(Invoice $invoice): array
    {
        $r = $invoice->receiver;
        $payload = [
            'customer' => [
                'legal_name' => $r['name'],
                'tax_id' => $r['rfc'],
                'tax_system' => $r['regime'],
                'address' => ['zip' => $r['zip']],
            ] + (! empty($r['email']) ? ['email' => $r['email']] : []),
            'items' => array_map(fn ($c) => [
                'quantity' => 1,
                'product' => [
                    'description' => $c['description'],
                    'product_key' => config('promas.cfdi.product_key'),
                    'unit_key' => config('promas.cfdi.unit_key'),
                    'price' => $c['amount'],
                    'tax_included' => false,
                    'taxes' => [['type' => 'IVA', 'rate' => 0.16]],
                ],
            ], $invoice->concepts),
            'payment_form' => $invoice->payment_form,
            'payment_method' => 'PUE',
            'use' => $r['use'],
            'series' => config('promas.cfdi.series'),
            'folio_number' => $invoice->id,
        ];

        if ($invoice->kind === 'global') {
            $payload['global'] = ['periodicity' => 'month', 'months' => $invoice->period->format('m'), 'year' => (int) $invoice->period->format('Y')];
        }

        return $payload;
    }
}
