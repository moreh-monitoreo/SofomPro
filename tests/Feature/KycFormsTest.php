<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Loan;
use App\Services\Pld\KycForms;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class KycFormsTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->role('Customer');
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
        Storage::fake(config('filesystems.documents'));
    }

    private function pendingLoan(array $customer = []): Loan
    {
        $customer = Customer::create($customer + [
            'status_id' => $this->customerStatus('LOAN CREATED')->id,
            'name' => 'Laura', 'last_name' => 'Gómez', 'gender' => 'Femenino', 'email' => 'laura'.uniqid().'@example.com',
            'rfc' => 'GOLA800101AB1', 'curp' => 'GOLA800101MDFMRR01',
            'funds_source' => 'Sueldo o salario', 'owner_is_self' => true, 'expected_monthly_amount' => 1200,
            'expected_monthly_operations' => 1, 'expected_payment_method' => 'transferencia',
        ]);

        return $this->readyForApproval(Loan::create(['customer_id' => $customer->id, 'type' => 'NORMAL', 'amount' => 5000, 'term' => 6]));
    }

    private function enhanced(array $overrides = []): array
    {
        return $overrides + [
            'interview_date' => '2026-10-20', 'interview_mode' => 'presencial', 'interview_place' => 'Sucursal',
            'relationship_purpose' => 'Crédito para capital de trabajo de su negocio.',
            'funds_origin_detail' => 'Ventas de su negocio; se revisaron estados de cuenta de 3 meses.',
            'income_verified' => true, 'income_verification' => 'Estados de cuenta bancarios',
            'home_visit' => true, 'home_visit_date' => '2026-10-19', 'home_visit_notes' => 'El domicilio coincide.',
            'references_checked' => true, 'references_notes' => 'Se confirmaron dos referencias.',
            'pep_detail' => 'Regidora municipal 2024-2027; patrimonio de su salario.',
            'conclusion' => 'Los recursos tienen origen lícito comprobado y el perfil es congruente.',
            'recommendation' => 'favorable',
        ];
    }

    public function test_staff_can_download_the_kyc_form_and_it_is_stored_on_approval(): void
    {
        $loan = $this->pendingLoan();

        $response = $this->actingAs($this->userWithRole('Analista de crédito'))->get("/loans/{$loan->id}/kyc/normal");
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.kyc_form_downloaded']);

        $this->actingAs($this->userWithRole('Gerente'))->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();

        $document = $loan->documentations()->where('type', 'Formato KYC')->sole();
        Storage::disk(config('filesystems.documents'))->assertExists($document->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.kyc_form_stored']);
    }

    public function test_customers_cannot_download_the_forms(): void
    {
        $loan = $this->pendingLoan();
        $customer = $this->userWithRole('Customer');

        $this->actingAs($customer)->get("/loans/{$loan->id}/kyc/normal")->assertForbidden();
        $this->actingAs($this->userWithRole('Gestor de cobranza'))->postJson("/loans/{$loan->id}/kyc/enhanced", $this->enhanced())->assertForbidden();
    }

    public function test_a_high_risk_customer_needs_the_enhanced_form_with_a_favorable_recommendation(): void
    {
        $loan = $this->pendingLoan(['is_pep' => true, 'pep_details' => 'Regidora municipal']);
        $loan->documentations()->create(['type' => 'Comprobante de ingresos', 'name' => 'Recibos', 'path' => 'x/nomina.pdf']);
        $manager = $this->userWithRole('Gerente');
        $analyst = $this->userWithRole('Analista de crédito');

        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonPath('pld_high_risk', true);

        // PEP: el detalle del cargo es obligatorio; la visita pide fecha y resultado
        $this->actingAs($analyst)->postJson("/loans/{$loan->id}/kyc/enhanced", $this->enhanced(['pep_detail' => '', 'home_visit_date' => null]))
            ->assertStatus(422)->assertJsonValidationErrors(['pep_detail', 'home_visit_date']);

        $this->actingAs($analyst)->postJson("/loans/{$loan->id}/kyc/enhanced", $this->enhanced(['recommendation' => 'desfavorable']))->assertOk();
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'La debida diligencia reforzada tiene recomendación desfavorable: la solicitud no se puede aprobar.']);

        $this->actingAs($analyst)->postJson("/loans/{$loan->id}/kyc/enhanced", $this->enhanced())->assertOk();
        $this->assertSame(1, $loan->documentations()->where('type', 'Formato KYC reforzado')->count(), 'Se reemplaza, no se duplica');
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.enhanced_review']);

        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();
        $loan->refresh();
        $this->assertSame('favorable', $loan->pld_enhanced['recommendation']);
        $this->assertTrue($loan->pld_enhanced['home_visit']);
        $this->assertSame($analyst->id, $loan->pld_reviewed_by);
        $this->assertNotNull($loan->approved_at);

        // Ya aprobada, el formato reforzado no se modifica, pero se puede descargar
        $this->actingAs($analyst)->postJson("/loans/{$loan->id}/kyc/enhanced", $this->enhanced())->assertStatus(409);
        $this->actingAs($analyst)->get("/loans/{$loan->id}/kyc/reforzado")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_the_kyc_form_includes_the_customer_profile(): void
    {
        $loan = $this->pendingLoan(['owner_is_self' => false, 'beneficial_owner' => 'Pedro Gómez, hermano']);
        $html = view('pdf.kyc', app(KycForms::class)->data($loan))->render();

        $this->assertStringContainsString('GOLA800101AB1', $html);
        $this->assertStringContainsString('Sueldo o salario', $html);
        $this->assertStringContainsString('Pedro Gómez, hermano', $html);
        $this->assertStringContainsString('Declaro bajo protesta de decir verdad', $html);
        // Entidad de nacimiento y nacionalidad a partir de la CURP
        $this->assertStringContainsString('Ciudad de México', $html);
        $this->assertStringContainsString('Mexicana', $html);
        $this->assertSame('Nacido en el extranjero', app(KycForms::class)->birthFromCurp('GOLA800101MNEMRR01')['entity']);
    }
}
