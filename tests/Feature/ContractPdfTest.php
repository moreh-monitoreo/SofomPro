<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Documentation;
use App\Models\DocumentVersion;
use App\Models\Loan;
use App\Services\Documents\DocxHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class ContractPdfTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    private function approvedWithContracts(): array
    {
        $this->role('Customer');
        $customer = Customer::create([
            'status_id' => $this->customerStatus('LOAN CREATED')->id,
            'name' => 'Laura', 'last_name' => 'Gómez', 'gender' => 'Femenino', 'email' => 'laura@example.com',
        ]);
        $loan = $this->readyForApproval(Loan::create(['customer_id' => $customer->id, 'type' => 'NORMAL', 'amount' => 5000, 'term' => 6, 'purpose' => 'Negocio']));
        $manager = $this->userWithRole('Gerente');
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();

        return [$loan->fresh(), $manager];
    }

    public function test_the_word_template_becomes_html_with_header_tables_and_lists(): void
    {
        $html = app(DocxHtml::class)->render(base_path('document/sin-garantia/ANEXO A. CARÁTULA CONTRATO.docx'));

        $this->assertStringContainsString('id="header"', $html);
        $this->assertStringContainsString('RECA', $html);
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('data:image/png;base64', $html);
        $this->assertStringContainsString('CONDUSEF', $html);
        $this->assertStringContainsString('Registro de Contratos de Adhesi', $html);
    }

    public function test_staff_convert_selected_documents_or_all_of_them(): void
    {
        [$loan, $manager] = $this->approvedWithContracts();
        $contract = $loan->documentations()->where('type', 'CONTRATO')->firstOrFail();

        $this->actingAs($manager)->postJson("/loans/{$loan->id}/documents/pdf", ['ids' => []])->assertStatus(422);

        $this->actingAs($manager)->postJson("/loans/{$loan->id}/documents/pdf", ['ids' => [$contract->id]])
            ->assertOk()->assertJsonFragment(['message' => 'Se generó 1 PDF.']);

        $pdf = Documentation::where('converted_from_id', $contract->id)->sole();
        $this->assertSame('CONTRATO_PDF', $pdf->type);
        $this->assertStringEndsWith(' (PDF)', $pdf->name);
        $this->assertStringStartsWith('%PDF', Storage::disk(config('filesystems.documents'))->get($pdf->path));
        $this->assertSame($contract->sha256, $pdf->source_sha256);
        $this->assertNotNull($pdf->sha256);

        $this->actingAs($manager)->postJson("/loans/{$loan->id}/documents/pdf")
            ->assertOk()->assertJsonFragment(['message' => 'Se generaron 5 PDF.'])
            ->assertJsonCount(5, 'contracts');

        // Volver a convertir reemplaza el PDF (no lo duplica) y el expediente sellado conserva el anterior
        $this->assertSame(5, Documentation::whereNotNull('converted_from_id')->where('loan_id', $loan->id)->count());
        $this->assertTrue(DocumentVersion::where('documentation_id', $pdf->id)->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.converted', 'loan_id' => $loan->id]);
    }

    public function test_a_pdf_becomes_outdated_when_its_word_changes(): void
    {
        [$loan, $manager] = $this->approvedWithContracts();
        $this->actingAs($manager)->postJson("/loans/{$loan->id}/documents/pdf")->assertOk();

        $this->actingAs($manager)->get("/loans/{$loan->id}")
            ->assertInertia(fn ($page) => $page->has('contracts', 5)->where('contracts.0.pdf.outdated', false));

        // Al regenerar el plan se regeneran los Word: sus PDF quedan desactualizados
        $this->travel(2)->seconds();
        $this->actingAs($manager)->postJson("/loans/{$loan->id}/payments", ['willSave' => true])->assertOk();

        $this->actingAs($manager)->get("/loans/{$loan->id}")
            ->assertInertia(fn ($page) => $page->where('contracts.0.pdf.outdated', true));
    }

    public function test_a_loan_without_word_documents_has_nothing_to_convert(): void
    {
        ['loan' => $loan] = $this->approvedLoan();

        $this->actingAs($this->userWithRole('Advisor'))->postJson("/loans/{$loan->id}/documents/pdf")
            ->assertStatus(422)->assertJsonFragment(['message' => 'Este préstamo no tiene documentos de Word para convertir.']);
    }
}
