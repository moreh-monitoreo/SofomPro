<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Cfdi\Invoicing;
use App\Services\PaymentRegistrar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class InvoicingTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
    }

    private function withFiscalData(array $built): array
    {
        $built['customer']->forceFill(['wants_invoice' => true, 'tax_name' => 'ANA PEREZ LOPEZ', 'tax_regime' => '605', 'tax_zip' => '80000', 'cfdi_use' => 'G03'])->save();

        return $built;
    }

    private function configureFacturapi(): void
    {
        config(['promas.cfdi.pac' => 'facturapi', 'promas.cfdi.facturapi_key' => 'sk_test_x', 'promas.cfdi.product_key' => '84121500', 'promas.cfdi.issuer_zip' => '80220']);
        Http::fake([
            'www.facturapi.io/v2/invoices/*/pdf' => Http::response('%PDF-factura'),
            'www.facturapi.io/v2/invoices/*/xml' => Http::response('<cfdi:Comprobante/>'),
            'www.facturapi.io/v2/invoices*' => Http::response(['id' => 'inv_123', 'uuid' => 'AAAA-BBBB-CCCC', 'status' => 'valid']),
        ]);
    }

    public function test_a_payment_of_a_customer_with_fiscal_data_creates_an_invoice_to_stamp(): void
    {
        ['loan' => $loan] = $this->withFiscalData($this->approvedLoan());

        $movement = app(PaymentRegistrar::class)->apply($loan, 1160, 'TRANSFERENCIA', 'SPEI-1');

        $invoice = Invoice::where('loan_payment_id', $movement->id)->sole();
        $this->assertSame('pago', $invoice->kind);
        $this->assertSame('por_timbrar', $invoice->status);
        $this->assertSame('03', $invoice->payment_form);
        $this->assertSame('PELA900101ABA', $invoice->receiver['rfc']);
        $keys = array_column($invoice->concepts, 'key');
        $this->assertContains('interest', $keys);
        $this->assertNotContains('principal', $keys, 'El capital no se factura');
        $this->assertEqualsWithDelta($invoice->subtotal + $invoice->iva, $invoice->total, 0.001);
        // Cada concepto lleva el IVA que realmente se cobró en el pago (prelación)
        $this->assertEqualsWithDelta(array_sum(array_column($invoice->concepts, 'iva')), $invoice->iva, 0.001);
        $this->assertGreaterThan(0, collect($invoice->concepts)->firstWhere('key', 'interest')['amount']);
    }

    public function test_customers_without_fiscal_data_go_to_the_monthly_global_invoice(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        config(['promas.cfdi.issuer_zip' => '80220']);
        app(PaymentRegistrar::class)->apply($loan, 1300, 'EFECTIVO');
        $this->assertSame(0, Invoice::count());

        $this->travelTo(Carbon::parse('2026-11-01 09:00'));
        $this->artisan('cfdi:process')->expectsOutputToContain('Factura global de 2026-10')->assertSuccessful();
        $this->artisan('cfdi:process')->assertSuccessful();

        $global = Invoice::where('kind', 'global')->sole();
        $this->assertSame('XAXX010101000', $global->receiver['rfc']);
        $this->assertSame('616', $global->receiver['regime']);
        $this->assertSame('2026-10-01', $global->period->toDateString());
        $this->assertContains('moratory', array_column($global->concepts, 'key'), 'La cuota vencida pagó moratorios');
    }

    public function test_reverting_a_payment_cancels_its_invoice(): void
    {
        ['loan' => $loan] = $this->withFiscalData($this->approvedLoan());
        $movement = app(PaymentRegistrar::class)->apply($loan, 1160, 'EFECTIVO');

        app(PaymentRegistrar::class)->revert($movement);

        $this->assertSame('cancelada', Invoice::where('loan_payment_id', $movement->id)->value('status'));
    }

    public function test_invoices_wait_until_facturapi_is_configured_and_then_get_stamped(): void
    {
        Storage::fake(config('filesystems.documents'));
        ['loan' => $loan] = $this->withFiscalData($this->approvedLoan());
        app(PaymentRegistrar::class)->apply($loan, 1160, 'STRIPE', 'pi_1');
        $manager = $this->userWithRole('Gerente');

        $this->artisan('cfdi:process')->expectsOutputToContain('El timbrado no está configurado')->assertSuccessful();
        $this->actingAs($manager)->postJson('/invoices/process')->assertStatus(422);
        $this->actingAs($manager)->get('/invoices')->assertInertia(fn ($page) => $page->where('ready', false)->where('pac', 'FacturaCenter')->has('invoices', 1));

        $this->configureFacturapi();
        $this->actingAs($manager)->postJson('/invoices/process')->assertOk();

        $invoice = Invoice::sole();
        $this->assertSame('timbrada', $invoice->status);
        $this->assertSame('AAAA-BBBB-CCCC', $invoice->uuid);
        Storage::disk(config('filesystems.documents'))->assertExists($invoice->pdf_path);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r['payment_form'] === '04'
            && $r['items'][0]['product']['product_key'] === '84121500' && $r['items'][0]['product']['tax_included'] === false
            && $r->hasHeader('Authorization', 'Bearer sk_test_x'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.stamped']);
    }

    public function test_the_global_invoice_payload_carries_the_global_information(): void
    {
        $invoice = Invoice::create([
            'kind' => 'global', 'period' => '2026-10-01', 'payment_form' => '99',
            'receiver' => ['rfc' => 'XAXX010101000', 'name' => 'PUBLICO EN GENERAL', 'regime' => '616', 'zip' => '80220', 'use' => 'S01'],
            'concepts' => [['key' => 'interest', 'description' => 'Intereses ordinarios', 'amount' => 100.0, 'iva' => 16.0]],
            'subtotal' => 100, 'iva' => 16, 'total' => 116,
        ]);

        $payload = app(\App\Services\Cfdi\FacturapiPac::class)->payload($invoice);

        $this->assertSame(['periodicity' => 'month', 'months' => '10', 'year' => 2026], $payload['global']);
        $this->assertSame('S01', $payload['use']);
    }

    public function test_customers_and_staff_capture_fiscal_data(): void
    {
        ['customer' => $customer, 'owner' => $owner] = $this->approvedLoan();
        $url = "/customers/{$customer->id}/fiscal";

        $this->actingAs($owner)->putJson($url, ['wants_invoice' => true])->assertStatus(422)->assertJsonValidationErrors(['tax_name', 'tax_regime', 'tax_zip', 'cfdi_use']);
        $this->actingAs($owner)->putJson($url, ['wants_invoice' => true, 'tax_name' => 'ANA PEREZ LOPEZ', 'tax_regime' => '605', 'tax_zip' => '80000', 'cfdi_use' => 'G03'])->assertOk();
        $this->assertTrue(app(Invoicing::class)->hasFiscalData($customer->fresh()));

        $this->actingAs($this->userWithRole('Customer'))->putJson($url, ['wants_invoice' => false])->assertForbidden();
        $this->actingAs($this->userWithRole('Advisor'))->putJson($url, ['wants_invoice' => false])->assertOk();
        $this->assertFalse($customer->fresh()->wants_invoice);
    }

    public function test_the_opening_fee_is_invoiced_at_disbursement(): void
    {
        ['loan' => $loan] = $this->withFiscalData($this->approvedLoan());
        $loan->forceFill(['disbursement_method' => 'SPEI'])->save();

        $invoice = app(Invoicing::class)->onDisbursement($loan->fresh());

        $this->assertSame('apertura', $invoice->kind);
        $this->assertSame('opening_fee', $invoice->concepts[0]['key']);
        $this->assertSame('03', $invoice->payment_form);
        $this->assertNull(app(Invoicing::class)->onDisbursement($loan->fresh()), 'Solo una vez');
    }
}
