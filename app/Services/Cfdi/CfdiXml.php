<?php

namespace App\Services\Cfdi;

use App\Models\Invoice;
use DOMDocument;
use DOMElement;

/**
 * Arma el XML del CFDI 4.0 de una factura y su cadena original, y lo sella con el CSD.
 * La cadena original sigue el orden de la hoja oficial del SAT (cadenaoriginal_4_0.xslt) para la estructura que
 * usan estas facturas: comprobante, información global, emisor, receptor, conceptos con IVA trasladado e impuestos.
 */
class CfdiXml
{
    private const CFDI = 'http://www.sat.gob.mx/cfd/4';

    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    public function __construct(private Csd $csd)
    {
    }

    /** @return array{xml: string, original_string: string} XML sellado listo para timbrar */
    public function build(Invoice $invoice): array
    {
        $data = $this->data($invoice);
        $original = $this->originalString($data);
        $data['comprobante']['Sello'] = $this->csd->sign($original);

        return ['xml' => $this->xml($data), 'original_string' => $original];
    }

    /** Datos del comprobante en el orden de la cadena original. */
    public function data(Invoice $invoice): array
    {
        $cfdi = config('promas.cfdi');
        $rate = 0.16;
        $concepts = [];
        $subtotal = 0.0;
        $iva = 0.0;
        foreach ($invoice->concepts as $c) {
            $base = round((float) $c['amount'], 2);
            $tax = round($base * $rate, 2);
            $subtotal += $base;
            $iva += $tax;
            $concepts[] = [
                'attrs' => [
                    'ClaveProdServ' => $cfdi['product_key'],
                    'Cantidad' => '1',
                    'ClaveUnidad' => $cfdi['unit_key'],
                    'Descripcion' => $c['description'],
                    'ValorUnitario' => $this->money($base),
                    'Importe' => $this->money($base),
                    'ObjetoImp' => '02',
                ],
                'traslado' => ['Base' => $this->money($base), 'Impuesto' => '002', 'TipoFactor' => 'Tasa', 'TasaOCuota' => '0.160000', 'Importe' => $this->money($tax)],
            ];
        }

        $r = $invoice->receiver;
        $global = $invoice->kind === 'global';

        return [
            'comprobante' => array_filter([
                'Version' => '4.0',
                'Serie' => $cfdi['series'],
                'Folio' => (string) $invoice->id,
                'Fecha' => now()->format('Y-m-d\TH:i:s'),
                'FormaPago' => $invoice->payment_form,
                'NoCertificado' => $this->csd->number(),
                'SubTotal' => $this->money($subtotal),
                'Moneda' => 'MXN',
                'Total' => $this->money($subtotal + $iva),
                'TipoDeComprobante' => 'I',
                'Exportacion' => '01',
                'MetodoPago' => 'PUE',
                'LugarExpedicion' => $cfdi['issuer_zip'],
            ], fn ($v) => $v !== null && $v !== ''),
            'global' => $global ? ['Periodicidad' => '04', 'Meses' => $invoice->period->format('m'), 'Año' => $invoice->period->format('Y')] : null,
            'emisor' => ['Rfc' => strtoupper((string) $cfdi['issuer_rfc']), 'Nombre' => mb_strtoupper((string) $cfdi['issuer_name']), 'RegimenFiscal' => $cfdi['issuer_regime']],
            'receptor' => [
                'Rfc' => strtoupper($r['rfc']),
                'Nombre' => mb_strtoupper($r['name']),
                'DomicilioFiscalReceptor' => $global ? $cfdi['issuer_zip'] : $r['zip'],
                'RegimenFiscalReceptor' => $r['regime'],
                'UsoCFDI' => $r['use'],
            ],
            'conceptos' => $concepts,
            'impuestos' => [
                'TotalImpuestosTrasladados' => $this->money($iva),
                'traslado' => ['Base' => $this->money($subtotal), 'Impuesto' => '002', 'TipoFactor' => 'Tasa', 'TasaOCuota' => '0.160000', 'Importe' => $this->money($iva)],
            ],
        ];
    }

    /** ||valor|valor|…|| con los espacios normalizados, como la hoja del SAT. */
    public function originalString(array $d): string
    {
        $values = [];
        $c = $d['comprobante'];
        foreach (['Version', 'Serie', 'Folio', 'Fecha', 'FormaPago', 'NoCertificado', 'CondicionesDePago', 'SubTotal', 'Descuento', 'Moneda', 'TipoCambio', 'Total', 'TipoDeComprobante', 'Exportacion', 'MetodoPago', 'LugarExpedicion', 'Confirmacion'] as $attr) {
            if (isset($c[$attr])) {
                $values[] = $c[$attr];
            }
        }
        if ($d['global']) {
            array_push($values, $d['global']['Periodicidad'], $d['global']['Meses'], $d['global']['Año']);
        }
        array_push($values, $d['emisor']['Rfc'], $d['emisor']['Nombre'], $d['emisor']['RegimenFiscal']);
        $r = $d['receptor'];
        array_push($values, $r['Rfc'], $r['Nombre'], $r['DomicilioFiscalReceptor'], $r['RegimenFiscalReceptor'], $r['UsoCFDI']);
        foreach ($d['conceptos'] as $concept) {
            $a = $concept['attrs'];
            array_push($values, $a['ClaveProdServ'], $a['Cantidad'], $a['ClaveUnidad'], $a['Descripcion'], $a['ValorUnitario'], $a['Importe'], $a['ObjetoImp']);
            $t = $concept['traslado'];
            array_push($values, $t['Base'], $t['Impuesto'], $t['TipoFactor'], $t['TasaOCuota'], $t['Importe']);
        }
        $t = $d['impuestos']['traslado'];
        array_push($values, $t['Base'], $t['Impuesto'], $t['TipoFactor'], $t['TasaOCuota'], $t['Importe'], $d['impuestos']['TotalImpuestosTrasladados']);

        $normalized = array_map(fn ($v) => trim(preg_replace('/\s+/', ' ', (string) $v)), $values);

        return '||'.implode('|', $normalized).'||';
    }

    private function xml(array $d): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElementNS(self::CFDI, 'cfdi:Comprobante');
        $dom->appendChild($root);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::XSI);
        $root->setAttributeNS(self::XSI, 'xsi:schemaLocation', 'http://www.sat.gob.mx/cfd/4 http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd');

        $c = $d['comprobante'];
        $c['Certificado'] = $this->csd->certificateBase64();
        foreach (['Version', 'Serie', 'Folio', 'Fecha', 'Sello', 'FormaPago', 'NoCertificado', 'Certificado', 'SubTotal', 'Moneda', 'Total', 'TipoDeComprobante', 'Exportacion', 'MetodoPago', 'LugarExpedicion'] as $attr) {
            if (isset($c[$attr])) {
                $root->setAttribute($attr, $c[$attr]);
            }
        }

        if ($d['global']) {
            $this->child($dom, $root, 'InformacionGlobal', $d['global']);
        }
        $this->child($dom, $root, 'Emisor', $d['emisor']);
        $this->child($dom, $root, 'Receptor', $d['receptor']);

        $conceptos = $this->child($dom, $root, 'Conceptos', []);
        foreach ($d['conceptos'] as $concept) {
            $node = $this->child($dom, $conceptos, 'Concepto', $concept['attrs']);
            $traslados = $this->child($dom, $this->child($dom, $node, 'Impuestos', []), 'Traslados', []);
            $this->child($dom, $traslados, 'Traslado', $concept['traslado']);
        }

        $impuestos = $this->child($dom, $root, 'Impuestos', ['TotalImpuestosTrasladados' => $d['impuestos']['TotalImpuestosTrasladados']]);
        $this->child($dom, $this->child($dom, $impuestos, 'Traslados', []), 'Traslado', $d['impuestos']['traslado']);

        return $dom->saveXML();
    }

    private function child(DOMDocument $dom, DOMElement $parent, string $name, array $attrs): DOMElement
    {
        $node = $dom->createElementNS(self::CFDI, "cfdi:{$name}");
        foreach ($attrs as $k => $v) {
            $node->setAttribute($k, (string) $v);
        }
        $parent->appendChild($node);

        return $node;
    }

    private function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }
}
