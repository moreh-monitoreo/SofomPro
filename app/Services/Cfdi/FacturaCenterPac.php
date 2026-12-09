<?php

namespace App\Services\Cfdi;

use App\Models\Invoice;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Timbrado con FacturaCenter (servicio SOAP Timbrado.svc), igual que la conexión del sistema Lexer:
 * el XML del CFDI se arma y se sella aquí con el CSD; FacturaCenter solo lo timbra y devuelve el XML con el
 * TimbreFiscalDigital. Para cancelar se envía un PFX generado con el mismo CSD.
 *
 * Operaciones: Timbrar / TimbrarTest (Usuario, Password, ArchivoXML en base64) y CancelarAsincrono (Usuario,
 * Password, PFX, UUID, ContraseñaPFX, Total, RFCEmior, RFCReceptor, motivo, sustitucion). La respuesta trae
 * Documento (base64) y Mensaje; sin Documento, Mensaje explica el error.
 */
class FacturaCenterPac implements Pac
{
    private const NS = 'http://tempuri.org/';

    public function __construct(private CfdiXml $cfdiXml, private Csd $csd)
    {
    }

    public function configured(): bool
    {
        return ! $this->missing();
    }

    public function missing(): array
    {
        $cfdi = config('promas.cfdi');

        return array_values(array_filter([
            blank($cfdi['facturacenter_user']) || blank($cfdi['facturacenter_password']) ? 'FACTURACENTER_USER y FACTURACENTER_PASSWORD (usuario de timbrado de FacturaCenter)' : null,
            ! $this->csd->configured() ? 'CFDI_CSD_CER_B64, CFDI_CSD_KEY_B64 y CFDI_CSD_PASSWORD (certificado de sello digital de la SOFOM)' : null,
            blank($cfdi['issuer_rfc']) || blank($cfdi['issuer_name']) || blank($cfdi['issuer_regime']) ? 'CFDI_ISSUER_RFC, CFDI_ISSUER_NAME y CFDI_ISSUER_REGIME (datos fiscales de la SOFOM)' : null,
            blank($cfdi['issuer_zip']) ? 'CFDI_ISSUER_ZIP (C.P. del domicilio fiscal de la SOFOM)' : null,
            blank($cfdi['product_key']) ? 'CFDI_PRODUCT_KEY (clave de producto o servicio del SAT que indique el contador)' : null,
        ]));
    }

    public function stamp(Invoice $invoice): array
    {
        $built = $this->cfdiXml->build($invoice);
        $operation = config('promas.cfdi.facturacenter_test') ? 'TimbrarTest' : 'Timbrar';

        $result = $this->call($operation, [
            'Usuario' => config('promas.cfdi.facturacenter_user'),
            'Password' => config('promas.cfdi.facturacenter_password'),
            'ArchivoXML' => base64_encode($built['xml']),
        ]);

        if (blank($result['documento'])) {
            throw new RuntimeException('FacturaCenter: '.($result['mensaje'] ?: 'no devolvió el comprobante timbrado.'));
        }

        $xml = base64_decode($result['documento']);
        $timbre = $this->timbre($xml);

        return ['uuid' => $timbre['UUID'] ?? null, 'pac_id' => null, 'xml' => $xml, 'pdf' => null, 'timbre' => $timbre];
    }

    public function cancel(Invoice $invoice): void
    {
        $result = $this->call('CancelarAsincrono', [
            'Usuario' => config('promas.cfdi.facturacenter_user'),
            'Password' => config('promas.cfdi.facturacenter_password'),
            'PFX' => base64_encode($this->csd->pfx()),
            'UUID' => $invoice->uuid,
            'ContraseñaPFX' => config('promas.cfdi.csd_password'),
            'Total' => number_format((float) $invoice->total, 2, '.', ''),
            // Así se llama el parámetro en el servicio de FacturaCenter (sin la "s")
            'RFCEmior' => strtoupper((string) config('promas.cfdi.issuer_rfc')),
            'RFCReceptor' => $invoice->receiver['rfc'],
            'motivo' => '02',
            'sustitucion' => '',
        ]);

        if (str_contains(mb_strtolower((string) $result['mensaje']), 'error')) {
            throw new RuntimeException('FacturaCenter: '.$result['mensaje']);
        }
    }

    /** @return array{documento: ?string, mensaje: ?string} */
    private function call(string $operation, array $params): array
    {
        $body = '';
        foreach ($params as $name => $value) {
            $body .= "<{$name}>".htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')."</{$name}>";
        }
        $envelope = '<?xml version="1.0" encoding="utf-8"?>'
            .'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            ."<{$operation} xmlns=\"".self::NS."\">{$body}</{$operation}>"
            .'</s:Body></s:Envelope>';

        $response = Http::withHeaders([
            'Content-Type' => 'text/xml; charset=utf-8',
            'SOAPAction' => '"'.self::NS."ITimbrado/{$operation}\"",
        ])->timeout(180)->withBody($envelope, 'text/xml; charset=utf-8')->post(config('promas.cfdi.facturacenter_url'));

        $dom = new DOMDocument;
        if (! @$dom->loadXML($response->body(), LIBXML_NONET)) {
            throw new RuntimeException("FacturaCenter respondió algo que no es XML (HTTP {$response->status()}).");
        }
        $xp = new DOMXPath($dom);
        $fault = $xp->query('//*[local-name()="Fault"]/*[local-name()="faultstring"]')->item(0);
        if ($fault) {
            throw new RuntimeException('FacturaCenter: '.$fault->textContent);
        }

        return [
            'documento' => trim((string) $xp->query('//*[local-name()="'.$operation.'Result"]/*[local-name()="Documento"]')->item(0)?->textContent) ?: null,
            'mensaje' => trim((string) $xp->query('//*[local-name()="'.$operation.'Result"]/*[local-name()="Mensaje"]')->item(0)?->textContent) ?: null,
        ];
    }

    /** Datos del TimbreFiscalDigital del XML timbrado. */
    private function timbre(string $xml): array
    {
        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('El XML timbrado que devolvió FacturaCenter no es válido.');
        }
        $node = (new DOMXPath($dom))->query('//*[local-name()="TimbreFiscalDigital"]')->item(0);
        if (! $node) {
            throw new RuntimeException('El XML que devolvió FacturaCenter no trae el timbre fiscal.');
        }
        $data = [];
        foreach (['Version', 'UUID', 'FechaTimbrado', 'RfcProvCertif', 'SelloCFD', 'NoCertificadoSAT', 'SelloSAT'] as $attr) {
            $data[$attr] = $node->getAttribute($attr);
        }

        return $data;
    }
}
