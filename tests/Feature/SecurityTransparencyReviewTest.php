<?php

namespace Tests\Feature;

use App\Mail\ComplaintAnswered;
use App\Mail\ComplaintReceived;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\CreditReportSnapshot;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\AccountStatements;
use App\Services\AuditLogger;
use App\Services\CreditReportSnapshots;
use Carbon\Carbon;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;
use ZipArchive;

/** Correcciones de la revisión de seguridad (CID, accesos, bitácora, continuidad) y de transparencia (CONDUSEF). */
class SecurityTransparencyReviewTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    // ---- Bitácora de auditoría -------------------------------------------------------------------

    public function test_audit_records_are_chained_and_tampering_is_detected(): void
    {
        $user = $this->userWithRole('Administrator');
        $this->actingAs($user);
        AuditLogger::record('product.updated', note: 'NORMAL', after: ['annual_rate' => 60.0, 'nested' => ['b' => 1, 'a' => true]]);
        AuditLogger::record('user.created', $user, after: ['email' => $user->email]);
        AuditLogger::record('cash.closed', after: ['total' => 1500.5]);

        $logs = AuditLog::orderBy('id')->get();
        $this->assertNull($logs[0]->prev_hash);
        $this->assertSame($logs[0]->hash, $logs[1]->prev_hash);
        $this->assertSame($logs[1]->hash, $logs[2]->prev_hash);
        $this->artisan('audit:verify')->expectsOutputToContain('Bitácora íntegra: 3')->assertSuccessful();

        // Un cambio hecho directo en la base (saltándose el modelo) rompe la cadena
        DB::table('audit_logs')->where('id', $logs[1]->id)->update(['note' => 'alterado']);
        $this->artisan('audit:verify')->expectsOutputToContain("#{$logs[1]->id}")->assertFailed();
    }

    public function test_deleting_an_audit_record_is_detected(): void
    {
        foreach (['a', 'b', 'c'] as $note) {
            AuditLogger::record('cash.closed', note: $note);
        }
        DB::table('audit_logs')->where('note', 'b')->delete();

        $this->artisan('audit:verify')->expectsOutputToContain('no enlaza')->assertFailed();
    }

    public function test_logins_failed_logins_and_logouts_are_audited(): void
    {
        $user = User::factory()->create(['password' => 'Clave-Segura-2026']);

        $this->post('/login', ['email' => $user->email, 'password' => 'incorrecta'])->assertSessionHasErrors('email');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed', 'user_id' => $user->id]);

        $this->post('/login', ['email' => 'nadie@example.com', 'password' => 'x'])->assertSessionHasErrors('email');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed', 'user_id' => null, 'note' => 'Correo: nadie@example.com']);

        $this->post('/login', ['email' => $user->email, 'password' => 'Clave-Segura-2026'])->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $user->id]);

        $this->post('/logout');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.logout', 'user_id' => $user->id]);
    }

    public function test_downloads_and_exports_of_personal_data_are_audited(): void
    {
        Carbon::setTestNow('2026-10-21 12:00');
        ['loan' => $loan] = $this->approvedLoan();
        $manager = $this->userWithRole('Gerente');

        $this->actingAs($manager)->get("/loans/{$loan->id}")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.viewed', 'loan_id' => $loan->id, 'user_id' => $manager->id]);

        $this->actingAs($manager)->get('/portfolio/overdue/export')->assertOk()->streamedContent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'data.exported', 'note' => 'Cartera vencida', 'user_id' => $manager->id]);
    }

    // ---- Accesos y autenticación ------------------------------------------------------------------

    public function test_weak_passwords_are_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('password');
    }

    public function test_changing_the_password_is_audited(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'Otra-Clave-Segura-1',
            'password_confirmation' => 'Otra-Clave-Segura-1',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_changed', 'user_id' => $user->id]);
    }

    public function test_the_reset_link_form_does_not_reveal_which_emails_exist(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $message = 'Si el correo tiene una cuenta, te enviamos un enlace para restablecer tu contraseña.';

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors()->assertSessionHas('status', $message);
        $this->post('/forgot-password', ['email' => 'no-existe@example.com'])->assertSessionHasNoErrors()->assertSessionHas('status', $message);
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_responses_carry_security_headers(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    // ---- Disponibilidad y continuidad ----------------------------------------------------------------

    public function test_the_health_check_answers_when_the_database_is_up(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_the_database_backup_is_stored_encrypted_and_can_be_decrypted(): void
    {
        Storage::fake('local');
        config(['backup.password' => 'respaldo-secreto', 'filesystems.documents' => 'public']);
        $this->userWithRole('Administrator', ['email' => 'admin@example.com']);

        $this->artisan('backup:database')->expectsOutputToContain('Respaldo guardado en backups/')->assertSuccessful();

        // Nunca en el disco público: se iría al privado
        $files = Storage::disk('local')->allFiles('backups');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.sql.gz.enc', $files[0]);
        $raw = Storage::disk('local')->get($files[0]);
        $this->assertStringStartsWith('SOFOMBK1', $raw);
        $this->assertStringNotContainsString('admin@example.com', $raw);

        $local = tempnam(sys_get_temp_dir(), 'bk').'.sql.gz.enc';
        file_put_contents($local, $raw);
        $this->artisan('backup:database', ['--decrypt' => $local])->assertSuccessful();
        $sql = gzdecode(file_get_contents(substr($local, 0, -4)));
        $this->assertStringContainsString('admin@example.com', $sql);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        @unlink($local);
        @unlink(substr($local, 0, -4));

        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.created']);
    }

    public function test_old_backups_are_pruned(): void
    {
        Storage::fake('local');
        config(['backup.disk' => 'local', 'backup.keep_days' => 30]);
        Storage::disk('local')->put('backups/2026/01/db-20260101-090000.sql.gz', 'viejo');

        $this->artisan('backup:database')->assertSuccessful();

        Storage::disk('local')->assertMissing('backups/2026/01/db-20260101-090000.sql.gz');
        $this->assertCount(1, Storage::disk('local')->allFiles('backups'));
    }

    // ---- Transparencia: carátula y contrato ----------------------------------------------------------

    private function approvedWithDocuments(string $type = 'NORMAL'): Loan
    {
        config(['filesystems.documents' => 'local']);
        Storage::fake('local');
        $this->role('Customer');
        $customer = Customer::create([
            'status_id' => $this->customerStatus('LOAN CREATED')->id,
            'name' => 'Laura', 'last_name' => 'Gómez', 'gender' => 'Femenino',
            'email' => 'laura'.uniqid().'@example.com', 'curp' => 'GOML900101MSLMRR01', 'rfc' => 'GOML900101AB1',
        ]);
        $loan = $this->readyForApproval(Loan::create(['customer_id' => $customer->id, 'type' => $type, 'amount' => 3000, 'term' => 9, 'purpose' => 'Negocio']));
        $this->actingAs($this->userWithRole('Administrator'))->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();

        return $loan->fresh();
    }

    private function docText(Loan $loan, string $type): string
    {
        $path = $loan->documentations()->where('type', $type)->value('path');
        $tmp = tempnam(sys_get_temp_dir(), 'dx');
        file_put_contents($tmp, Storage::disk('local')->get($path));
        $zip = new ZipArchive;
        $zip->open($tmp);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmp);

        return html_entity_decode(strip_tags(preg_replace('/<\/w:p>/', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public function test_the_cover_fills_moratory_rate_cutoff_date_reca_and_cat_date(): void
    {
        $cover = $this->docText($this->approvedWithDocuments(), 'ANEXO_A');

        $this->assertStringContainsString('MORATORIA: 42%', $cover);
        $this->assertStringContainsString('Fecha de corte: último día de cada mes', $cover);
        $this->assertStringContainsString('Registro de Contratos de Adhesión Núm.: 17405-140-044349/01-02081-0826', $cover);
        $this->assertStringContainsString('Fecha de cálculo: '.now()->format('d/m/Y'), $cover);
        $this->assertStringContainsString('Liquidación anticipada: sin penalización', $cover);
    }

    public function test_cover_and_contract_follow_the_moratory_rate_and_penalty_of_the_product(): void
    {
        LoanProduct::updateOrCreate(['type' => 'NORMAL'], LoanProduct::defaults('NORMAL'));
        LoanProduct::where('type', 'NORMAL')->update(['moratory_rate' => 36, 'early_payoff_penalty' => 2, 'min_forced_months' => 3]);
        $loan = $this->approvedWithDocuments();

        $cover = $this->docText($loan, 'ANEXO_A');
        $this->assertStringContainsString('MORATORIA: 36%', $cover);
        $this->assertStringNotContainsString('42.0%', $cover);
        $this->assertStringContainsString('Liquidación anticipada antes de 3 meses: 2 % sobre el saldo insoluto de capital', $cover);

        $contract = $this->docText($loan, 'CONTRATO');
        $this->assertStringContainsString('tasa anual equivalente al 36%', $contract);
        $this->assertStringContainsString('tasa de interés mensual fija del 3%', $contract);
        $this->assertStringContainsString('penalización del 2%', $contract);
        $this->assertStringNotContainsString('42.0%', $contract);
    }

    public function test_the_guarantee_cover_uses_its_own_reca(): void
    {
        $cover = $this->docText($this->approvedWithDocuments('FUNERARIO'), 'ANEXO_A');

        $this->assertStringContainsString('Registro de Contratos de Adhesión Núm.: 17405-140-044657/01-02617-1026', $cover);
    }

    // ---- Transparencia: estado de cuenta -------------------------------------------------------------

    public function test_the_statement_shows_cat_without_vat_charges_and_term(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 12:00');
        ['loan' => $loan, 'payment' => $payment] = $this->approvedLoan();
        $payment->forceFill(['cat_amount' => 1.6, 'cat_sin_iva' => 1.341])->save();

        $data = app(AccountStatements::class)->build($loan->fresh(), Carbon::parse('2026-10-01'));
        $html = view('pdf.account-statement', $data)->render();

        $this->assertSame(134.1, $data['cat']);
        $this->assertStringContainsString('134.1%</strong> sin IVA', $html);
        $this->assertSame(1000.0, $data['totals']['charged_principal']);
        $this->assertSame(160.0, $data['totals']['charged_interest']);
        $this->assertSame(3, $data['pendingInstallments']);
        $this->assertStringContainsString('Fecha de la última cuota', $html);
        $this->assertStringContainsString('Saldo para liquidar', $html);
        $this->assertStringContainsString('Comisión por apertura', $html);
        $this->assertStringContainsString('17405-140-044349/01-02081-0826', $html);
    }

    // ---- UNE --------------------------------------------------------------------------------------

    public function test_the_customer_gets_an_acknowledgment_and_the_answer_by_email(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 12:00');
        ['loan' => $loan, 'owner' => $owner] = $this->approvedLoan();

        $this->actingAs($owner)->postJson('/my/complaints', ['type' => 'aclaracion', 'loan_id' => $loan->id, 'description' => 'No reconozco un cargo de moratorios'])->assertOk();
        Mail::assertSent(ComplaintReceived::class, fn ($mail) => $mail->hasTo($owner->email) && $mail->complaint->folio === 'UNE-2026-00001');

        $complaint = Complaint::sole();
        $this->actingAs($this->userWithRole('Oficial de cumplimiento'))
            ->postJson("/complaints/{$complaint->id}/respond", ['resolution' => 'favorable', 'response' => 'Se bonificó el cargo.', 'amount_refunded' => 50])
            ->assertOk();
        Mail::assertSent(ComplaintAnswered::class, fn ($mail) => $mail->hasTo($owner->email));
    }

    public function test_amounts_under_clarification_are_not_reported_as_past_due(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 12:00');
        ['loan' => $loan, 'owner' => $owner] = $this->approvedLoan();
        $this->actingAs($owner)->postJson('/my/complaints', ['type' => 'aclaracion', 'loan_id' => $loan->id, 'description' => 'No reconozco un cargo de moratorios'])->assertOk();

        app(CreditReportSnapshots::class)->capture(Carbon::parse('2026-10-01'));
        $snapshot = CreditReportSnapshot::sole();

        $this->assertTrue($snapshot->in_clarification);
        $this->assertSame(0.0, $snapshot->past_due_amount);
        $this->assertSame(0, $snapshot->days_past_due);
        $this->assertSame('01', $snapshot->mop);
        $this->assertGreaterThan(0, $snapshot->current_balance, 'El saldo total sí se reporta');
    }
}
