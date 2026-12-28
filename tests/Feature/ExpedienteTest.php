<?php

namespace Tests\Feature;

use App\Mail\IntegrityAlert;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Documentation;
use App\Models\DocumentVersion;
use App\Models\Loan;
use App\Models\LoanSeal;
use App\Models\User;
use App\Services\Expediente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;
use ZipArchive;

class ExpedienteTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.documents' => 'local']);
        Storage::fake('local');
        $this->role('Customer');
    }

    private function pendingLoan(): Loan
    {
        $customer = Customer::create([
            'status_id' => $this->customerStatus('LOAN CREATED')->id,
            'name' => 'Laura', 'last_name' => 'Gómez', 'gender' => 'Femenino', 'email' => 'laura@example.com',
        ]);

        return $this->readyForApproval(Loan::create(['customer_id' => $customer->id, 'type' => 'NORMAL', 'amount' => 5000, 'term' => 6, 'purpose' => 'Negocio']));
    }

    private function approvedPendingLoan(): array
    {
        $loan = $this->pendingLoan();
        $manager = $this->userWithRole('Gerente');
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();

        return [$loan->fresh(), $manager];
    }

    public function test_every_document_keeps_its_fingerprint(): void
    {
        $loan = $this->pendingLoan();

        foreach ($loan->documentations as $document) {
            $content = Storage::disk('local')->get($document->path);
            $this->assertSame(hash('sha256', $content), $document->sha256);
            $this->assertSame(strlen($content), $document->size);
            $this->assertSame('ok', $document->integrity_status);
        }
    }

    public function test_approving_seals_the_expediente(): void
    {
        [$loan, $manager] = $this->approvedPendingLoan();

        $seal = LoanSeal::where('loan_id', $loan->id)->sole();
        $this->assertSame(1, $seal->sequence);
        $this->assertSame('Aprobación del crédito', $seal->reason);
        $this->assertSame($manager->id, $seal->created_by);
        // 4 documentos del cliente + contrato, 4 anexos y el formato KYC
        $this->assertCount(10, $seal->manifest['documents']);
        $this->assertTrue(app(Expediente::class)->chainIsValid($loan));
        $this->assertDatabaseHas('audit_logs', ['action' => 'expediente.sealed', 'loan_id' => $loan->id]);
    }

    public function test_a_sealed_expediente_cannot_lose_documents(): void
    {
        [$loan, $manager] = $this->approvedPendingLoan();
        $document = $loan->documentations()->first();

        $this->actingAs($manager)->deleteJson("/loans/{$loan->id}/documents/{$document->id}")->assertStatus(422);
        Storage::disk('local')->assertExists($document->path);

        $this->expectException(\LogicException::class);
        $document->delete();
    }

    public function test_regenerating_the_contract_keeps_the_previous_version_and_adds_a_seal(): void
    {
        [$loan, $manager] = $this->approvedPendingLoan();
        $contract = $loan->documentations()->where('type', 'CONTRATO')->firstOrFail();
        $oldPath = $contract->path;

        $this->travel(2)->seconds();
        $this->actingAs($manager)->postJson("/loans/{$loan->id}/payments", ['willSave' => true])->assertOk();

        $contract->refresh();
        $this->assertNotSame($oldPath, $contract->path);
        Storage::disk('local')->assertExists($oldPath);
        $version = DocumentVersion::where('documentation_id', $contract->id)->firstOrFail();
        $this->assertSame($oldPath, $version->path);
        $this->assertSame($manager->id, $version->replaced_by);

        $this->assertGreaterThan(1, LoanSeal::where('loan_id', $loan->id)->count());
        $this->assertTrue(app(Expediente::class)->chainIsValid($loan));
        $last = LoanSeal::where('loan_id', $loan->id)->orderByDesc('sequence')->first();
        $this->assertNotEmpty($last->manifest['versions']);
    }

    public function test_staff_uploads_with_the_same_name_do_not_overwrite_each_other(): void
    {
        $loan = $this->pendingLoan();
        $advisor = $this->userWithRole('Advisor');
        $upload = fn () => $this->actingAs($advisor)->post("/loans/{$loan->id}/documents", [
            'documents' => [UploadedFile::fake()->createWithContent('nomina.pdf', '%PDF-'.uniqid())],
            'documentsname' => ['Recibo de nómina'],
            'documentstype' => ['Comprobante de ingresos'],
        ], ['Accept' => 'application/json'])->assertOk();

        $upload();
        $this->travel(1)->seconds();
        $upload();

        $paths = $loan->documentations()->where('type', 'Comprobante de ingresos')->pluck('path');
        $this->assertCount(2, $paths->unique());
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
    }

    public function test_the_verification_detects_altered_and_missing_files_and_alerts_administrators(): void
    {
        Mail::fake();
        [$loan] = $this->approvedPendingLoan();
        $admin = $this->userWithRole('Administrator');
        [$altered, $missing] = $loan->documentations()->orderBy('id')->take(2)->get();
        Storage::disk('local')->put($altered->path, 'contenido cambiado');
        Storage::disk('local')->delete($missing->path);

        $this->artisan('expedientes:verify --all')->assertSuccessful();

        $this->assertSame('altered', $altered->fresh()->integrity_status);
        $this->assertSame('missing', $missing->fresh()->integrity_status);
        $this->assertSame(2, AuditLog::where('action', 'document.integrity_failed')->count());
        Mail::assertSent(IntegrityAlert::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->problems->count() === 2);
    }

    public function test_changing_the_records_directly_breaks_the_seal_chain(): void
    {
        Mail::fake();
        [$loan] = $this->approvedPendingLoan();
        $seal = LoanSeal::where('loan_id', $loan->id)->first();
        $manifest = $seal->manifest;
        $manifest['documents'][0]['sha256'] = str_repeat('0', 64);
        DB::table('loan_seals')->where('id', $seal->id)->update(['manifest' => json_encode($manifest)]);

        $this->assertFalse(app(Expediente::class)->chainIsValid($loan));
        $this->assertTrue(app(Expediente::class)->brokenChains()->contains($loan->id));
        $this->artisan('expedientes:verify')->expectsOutputToContain('Cadenas de sellos rotas: 1')->assertSuccessful();
    }

    public function test_loans_approved_before_this_feature_get_sealed_by_the_daily_check(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        $this->assertFalse(app(Expediente::class)->isSealed($loan));

        $this->artisan('expedientes:verify')->expectsOutputToContain('Expedientes sellados por primera vez: 1')->assertSuccessful();

        $this->assertSame('Sellado inicial del expediente aprobado', LoanSeal::where('loan_id', $loan->id)->value('reason'));
    }

    public function test_records_under_retention_cannot_be_deleted(): void
    {
        ['loan' => $loan, 'customer' => $customer, 'owner' => $owner] = $this->approvedLoan();
        $expediente = app(Expediente::class);

        $this->assertNull($expediente->retentionUntil($loan));
        $loan->forceFill(['paid_at' => '2026-01-15 10:00:00'])->save();
        $this->assertSame('2036-01-15', $expediente->retentionUntil($loan)->toDateString());

        // El cliente no puede borrar su cuenta desde su perfil
        $this->actingAs($owner)->delete('/profile', ['password' => 'password'])->assertSessionHasErrors('password');
        $this->assertNotNull(User::find($owner->id));

        try {
            $customer->delete();
            $this->fail('Se pudo borrar un cliente con expediente vigente.');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $loan->delete();
    }

    public function test_an_unsent_request_can_still_be_deleted(): void
    {
        $customer = Customer::create(['status_id' => $this->customerStatus('LOAN CREATED')->id, 'name' => 'Iván', 'last_name' => 'Ruiz', 'gender' => 'Masculino', 'email' => 'ivan@example.com']);
        $loan = Loan::create(['customer_id' => $customer->id, 'type' => 'NORMAL', 'amount' => 3000, 'term' => 6]);

        $loan->delete();

        $this->assertNull(Loan::find($loan->id));
    }

    public function test_managers_download_the_whole_expediente(): void
    {
        [$loan, $manager] = $this->approvedPendingLoan();

        $this->actingAs($this->userWithRole('Advisor'))->get("/loans/{$loan->id}/expediente")->assertForbidden();

        $response = $this->actingAs($manager)->get("/loans/{$loan->id}/expediente")->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->getFile()->getPathname());
        $index = json_decode($zip->getFromName('indice.json'), true);
        $this->assertNotFalse($zip->getFromName('LEEME.txt'));
        $zip->close();

        $this->assertCount(10, $index['archivos']);
        $this->assertTrue($index['cadena_de_sellos_valida']);
        $this->assertSame(['íntegro'], array_values(array_unique(array_column($index['archivos'], 'estado'))));
        $this->assertDatabaseHas('audit_logs', ['action' => 'expediente.exported', 'loan_id' => $loan->id]);
    }

    public function test_the_loan_page_shows_the_expediente_status(): void
    {
        [$loan, $manager] = $this->approvedPendingLoan();

        $this->actingAs($manager)->get("/loans/{$loan->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('expediente.sealed', true)
                ->where('expediente.chain_ok', true)
                ->where('expediente.can_download', true)
                ->where('expediente.retention_until', null));
    }
}
