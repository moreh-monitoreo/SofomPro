<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Cfdi\CfdiXml;
use App\Services\Cfdi\Invoicing;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Timbrado con FacturaCenter siguiendo la conexión de Lexer: XML sellado aquí con el CSD y enviado por SOAP. */
class FacturaCenterTest extends TestCase
{
    use RefreshDatabase;

    private string $certPem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 21)->setTime(12, 0));

        // CSD de prueba: llave RSA con contraseña (PKCS#8 cifrado en DER, como el .key del SAT) y su certificado
        // En Windows PHP no siempre encuentra openssl.cnf; en Linux se usa el del sistema
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + (is_file($cnf) ? ['config' => $cnf] : []);
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'SOFOM PRUEBA'], $key, $options);
        $cert = openssl_csr_sign($csr, null, $key, 365, $options, 1234);
        openssl_x509_export($cert, $certPem);
        $this->certPem = $certPem;
        openssl_pkey_export($key, $keyPem, 'clave-csd', $options);
        $der = fn (string $pem) => base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));

        config(['promas.cfdi' => array_merge(config('promas.cfdi'), [
            'pac' => 'facturacenter',
            'facturacenter_url' => 'http://webservice.facturacenter.test/Timbrado.svc',
            'facturacenter_user' => 'usuario-fc',
            'facturacenter_password' => 'secreto-fc',
            'facturacenter_test' => true,
            'csd_cer' => base64_encode($der($this->certPem)),
            'csd_key' => base64_encode($der($keyPem)),
            'csd_password' => 'clave-csd',
            'issuer_rfc' => 'EES2501275K4',
            'issuer_name' => 'Esperanza Económica',
            'issuer_regime' => '601',
            'issuer_zip' => '80220',
            'product_key' => '84121500',
        ])]);
    }

    private function invoice(string $kind = 'pago'): Invoice
    {
        return Invoice::create([
            'kind' => $kind,
            'period' => $kind === 'global' ? '2026-10-01' : null,
            'payment_form' => '03',
            'receiver' => $kind === 'global'
                ? ['rfc' => 'XAXX010101000', 'name' => 'PUBLICO EN GENERAL', 'regime' => '616', 'zip' => '80220', 'use' => 'S01']
                : ['rfc' => 'PELA900101ABA', 'name' => 'Ana Pérez López', 'regime' => '605', 'zip' => '80000', 'use' => 'G03'],
            'concepts' => [
                ['key' => 'interest', 'description' => 'Intereses ordinarios', 'amount' => 160.0, 'iva' => 25.6],
                ['key' => 'moratory', 'description' => 'Intereses moratorios', 'amount' => 62.25, 'iva' => 9.96],
            ],
            'subtotal' => 222.25, 'iva' => 35.56, 'total' => 257.81,
        ]);
    }

    private function soapResponse(string $operation, ?string $document, string $message = 'OK'): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            ."<{$operation}Response xmlns=\"http://tempuri.org/\"><{$operation}Result xmlns:a=\"http://schemas.datacontract.org/2004/07/FacturaService\">"
            .($document ? '<a:Documento>'.base64_encode($document).'</a:Documento>' : '<a:Documento i:nil="true" xmlns:i="http://www.w3.org/2001/XMLSchema-instance"/>')
            ."<a:Mensaje>{$message}</a:Mensaje></{$operation}Result></{$operation}Response></s:Body></s:Envelope>";
    }

    /** Simula a FacturaCenter: agrega el TimbreFiscalDigital al XML recibido. */
    private function fakeStamping(): void
    {
        Http::fake(function (HttpRequest $request) {
            if (! str_contains($request->body(), '<TimbrarTest') && ! str_contains($request->body(), '<Timbrar ')) {
                return Http::response($this->soapResponse('CancelarAsincrono', '<Acuse/>', 'Cancelación en proceso'));
            }
            preg_match('/<ArchivoXML>([^<]+)<\/ArchivoXML>/', $request->body(), $m);
            $xml = base64_decode($m[1]);
            $stamped = str_replace('</cfdi:Comprobante>', '<cfdi:Complemento><tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Version="1.1" UUID="6F1B5C2A-1111-4222-8333-ABCDEF123456" FechaTimbrado="2026-10-21T12:00:05" RfcProvCertif="FCE111111AA1" SelloCFD="abc" NoCertificadoSAT="00001000000505211329" SelloSAT="xyz"/></cfdi:Complemento></cfdi:Comprobante>', $xml);

            return Http::response($this->soapResponse('TimbrarTest', $stamped));
        });
    }

    public function test_the_cfdi_is_sealed_with_the_csd_over_the_sat_original_string(): void
    {
        $invoice = $this->invoice();
        $built = app(CfdiXml::class)->build($invoice);

        $dom = new DOMDocument;
        $dom->loadXML($built['xml']);
        $root = $dom->documentElement;
        $this->assertSame('4.0', $root->getAttribute('Version'));
        $this->assertSame('257.81', $root->getAttribute('Total'));
        $this->assertSame('PUE', $root->getAttribute('MetodoPago'));
        $this->assertStringStartsWith('||4.0|F|'.$invoice->id.'|2026-10-21T12:00:00|03|', $built['original_string']);
        $this->assertStringEndsWith('|222.25|002|Tasa|0.160000|35.56|35.56||', $built['original_string']);
        $this->assertStringContainsString('|EES2501275K4|ESPERANZA ECONÓMICA|601|PELA900101ABA|ANA PÉREZ LÓPEZ|80000|605|G03|', $built['original_string']);

        // El sello verifica con el certificado del CSD
        $this->assertSame(1, openssl_verify($built['original_string'], base64_decode($root->getAttribute('Sello')), $this->certPem, OPENSSL_ALGO_SHA256));
        $this->assertSame(base64_encode(base64_decode(config('promas.cfdi.csd_cer'))), $root->getAttribute('Certificado'));
    }

    public function test_the_global_invoice_carries_the_global_information_node(): void
    {
        $built = app(CfdiXml::class)->build($this->invoice('global'));

        $dom = new DOMDocument;
        $dom->loadXML($built['xml']);
        $xp = new DOMXPath($dom);
        $global = $xp->query('//*[local-name()="InformacionGlobal"]')->item(0);
        $this->assertSame('04', $global->getAttribute('Periodicidad'));
        $this->assertSame('10', $global->getAttribute('Meses'));
        $this->assertSame('2026', $global->getAttribute('Año'));
        $this->assertStringContainsString('|04|10|2026|EES2501275K4|', $built['original_string']);
        $this->assertStringContainsString('|XAXX010101000|PUBLICO EN GENERAL|80220|616|S01|', $built['original_string']);
    }

    public function test_an_invoice_is_stamped_through_the_facturacenter_soap_service(): void
    {
        Storage::fake(config('filesystems.documents'));
        $this->fakeStamping();
        $invoice = $this->invoice();

        $this->assertTrue(app(Invoicing::class)->ready());
        $this->assertTrue(app(Invoicing::class)->stamp($invoice));

        $invoice->refresh();
        $this->assertSame('timbrada', $invoice->status);
        $this->assertSame('6F1B5C2A-1111-4222-8333-ABCDEF123456', $invoice->uuid);
        $disk = Storage::disk(config('filesystems.documents'));
        $this->assertStringContainsString('TimbreFiscalDigital', $disk->get($invoice->xml_path));
        $this->assertStringStartsWith('%PDF', $disk->get($invoice->pdf_path));

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://webservice.facturacenter.test/Timbrado.svc'
            && $r->hasHeader('SOAPAction', '"http://tempuri.org/ITimbrado/TimbrarTest"')
            && str_contains($r->body(), '<Usuario>usuario-fc</Usuario>')
            && str_contains($r->body(), '<Password>secreto-fc</Password>'));
    }

    public function test_production_mode_uses_the_real_stamping_operation(): void
    {
        Storage::fake(config('filesystems.documents'));
        config(['promas.cfdi.facturacenter_test' => false]);
        Http::fake(fn () => Http::response($this->soapResponse('Timbrar', null, 'Error: RFC del receptor no válido')));

        $invoice = $this->invoice();
        $this->assertFalse(app(Invoicing::class)->stamp($invoice));

        $this->assertSame('error', $invoice->fresh()->status);
        $this->assertSame('FacturaCenter: Error: RFC del receptor no válido', $invoice->fresh()->error);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('SOAPAction', '"http://tempuri.org/ITimbrado/Timbrar"'));
    }

    public function test_a_stamped_invoice_is_cancelled_with_the_csd_pfx(): void
    {
        Storage::fake(config('filesystems.documents'));
        $this->fakeStamping();
        $invoice = $this->invoice();
        app(Invoicing::class)->stamp($invoice);
        $invoice->refresh()->forceFill(['status' => 'cancelacion_pendiente'])->save();

        $result = app(Invoicing::class)->process();

        $this->assertSame(1, $result['cancelled']);
        $this->assertSame('cancelada', $invoice->fresh()->status);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), '<CancelarAsincrono')
            && str_contains($r->body(), '<UUID>6F1B5C2A-1111-4222-8333-ABCDEF123456</UUID>')
            && str_contains($r->body(), '<RFCEmior>EES2501275K4</RFCEmior>')
            && str_contains($r->body(), '<ContraseñaPFX>clave-csd</ContraseñaPFX>')
            && str_contains($r->body(), '<motivo>02</motivo>')
            && preg_match('/<PFX>[A-Za-z0-9+\/=]{100,}<\/PFX>/', $r->body()) === 1);
    }

    public function test_without_credentials_the_missing_settings_are_listed(): void
    {
        config(['promas.cfdi.facturacenter_user' => null, 'promas.cfdi.csd_key' => null]);

        $missing = app(Invoicing::class)->missing();

        $this->assertFalse(app(Invoicing::class)->ready());
        $this->assertCount(2, $missing);
        $this->assertStringContainsString('FACTURACENTER_USER', $missing[0]);
        $this->assertStringContainsString('CFDI_CSD', $missing[1]);
    }
}
