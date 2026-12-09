<?php

namespace App\Services\Cfdi;

use App\Models\Invoice;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMDocument;
use DOMXPath;

/** Representación impresa de un CFDI timbrado: datos fiscales, conceptos, sellos, cadena del timbre y QR del SAT. */
class CfdiPdf
{
    public function render(Invoice $invoice, string $xml): string
    {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xp = new DOMXPath($dom);
        $node = fn (string $name) => $xp->query('//*[local-name()="'.$name.'"]')->item(0);
        $attrs = function ($el): array {
            $out = [];
            if ($el) {
                foreach ($el->attributes as $a) {
                    $out[$a->name] = $a->value;
                }
            }

            return $out;
        };

        $comprobante = $attrs($node('Comprobante'));
        $emisor = $attrs($node('Emisor'));
        $receptor = $attrs($node('Receptor'));
        $timbre = $attrs($node('TimbreFiscalDigital'));
        $concepts = [];
        foreach ($xp->query('//*[local-name()="Concepto"]') as $c) {
            $concepts[] = $attrs($c);
        }

        $url = 'https://verificacfdi.facturaelectronica.sat.gob.mx/default.aspx?id='.($timbre['UUID'] ?? '')
            .'&re='.($emisor['Rfc'] ?? '').'&rr='.($receptor['Rfc'] ?? '')
            .'&tt='.($comprobante['Total'] ?? '').'&fe='.substr($comprobante['Sello'] ?? '', -8);
        $qr = (new Writer(new ImageRenderer(new RendererStyle(160, 0), new SvgImageBackEnd)))->writeString($url);

        $html = view('pdf.cfdi', [
            'invoice' => $invoice,
            'comprobante' => $comprobante,
            'emisor' => $emisor,
            'receptor' => $receptor,
            'timbre' => $timbre,
            'concepts' => $concepts,
            'iva' => $attrs($node('Impuestos'))['TotalImpuestosTrasladados'] ?? null,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($qr),
            'cadenaTimbre' => '||'.implode('|', array_filter([$timbre['Version'] ?? null, $timbre['UUID'] ?? null, $timbre['FechaTimbrado'] ?? null, $timbre['RfcProvCertif'] ?? null, $timbre['SelloCFD'] ?? null, $timbre['NoCertificadoSAT'] ?? null])).'||',
        ])->render();

        return Pdf::loadHTML($html)->setPaper('letter')->output();
    }
}
