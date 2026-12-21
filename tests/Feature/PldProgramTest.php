<?php

namespace Tests\Feature;

use App\Mail\PldReviewsDue;
use App\Models\PldAlert;
use App\Models\PldDocument;
use App\Models\PldQuarterlyFiling;
use App\Models\PldTraining;
use App\Services\PaymentRegistrar;
use App\Services\Pld\PldQuarterlyReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

/** PLD: reporte trimestral de relevantes, documentos del programa y capacitación anual. */
class PldProgramTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->role('Customer');
        Storage::fake(config('filesystems.documents'));
    }

    public function test_quarter_ranges_and_deadlines(): void
    {
        [$start, $end] = PldQuarterlyReport::range('2026-T3');
        $this->assertSame('2026-07-01 00:00:00', $start->toDateTimeString());
        $this->assertSame('2026-09-30 23:59:59', $end->toDateTimeString());
        $this->assertSame('2026-T3', PldQuarterlyReport::lastClosed(Carbon::parse('2026-10-21')));
        // 10 días hábiles después del 30 de septiembre
        $this->assertSame('2026-10-14', app(PldQuarterlyReport::class)->dueAt('2026-T3')->toDateString());
        $this->expectException(\InvalidArgumentException::class);
        PldQuarterlyReport::range('2026-Q3');
    }

    public function test_the_quarterly_report_lists_relevant_cash_operations_by_operation_date_and_is_filed_once(): void
    {
        config(['promas.pld.relevant_usd' => 50, 'promas.pld.usd_rate' => 18]);
        $this->travelTo(Carbon::parse('2026-10-05 12:00'));
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $customer->forceFill(['birthday' => '1990-01-01'])->save();
        $this->meetsCreditPolicy($customer, [], ['suburb' => 'Centro', 'municipality' => 'Culiacán', 'state' => 'Sinaloa']);
        $registrar = app(PaymentRegistrar::class);

        // Se registra en octubre un pago en efectivo hecho el 28 de septiembre: cuenta para el tercer trimestre
        $registrar->apply($loan, 1000, 'EFECTIVO', 'REC-9', Carbon::parse('2026-09-28 10:00'));
        // Pago en efectivo de octubre: es del cuarto trimestre
        $registrar->apply($loan->fresh(), 1000, 'EFECTIVO', 'REC-10');
        $this->assertSame(2, PldAlert::where('type', 'relevante')->count());

        $report = app(PldQuarterlyReport::class);
        $rows = $report->rows('2026-T3');
        $this->assertCount(1, $rows);
        $this->assertSame('2026-09-28', $rows[0]['fecha_operacion']);
        $this->assertSame('1000.00', $rows[0]['monto']);
        $this->assertSame('PELA900101ABA', $rows[0]['rfc']);
        $this->assertSame('Culiacán', $rows[0]['municipio']);
        $this->assertCount(1, $report->operations('2026-T4'));

        $officer = $this->userWithRole('Oficial de cumplimiento');
        $csv = $this->actingAs($officer)->get('/pld/quarters/2026-T3/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('REC-9', $csv);
        $this->assertStringNotContainsString('REC-10', $csv);

        $this->actingAs($officer)->post('/pld/quarters/2026-T4/filed', ['filed_at' => '2026-10-05', 'folio' => 'X'], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($officer)->post('/pld/quarters/2026-T3/filed', ['filed_at' => '2026-10-05'], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('folio');
        $this->actingAs($officer)->post('/pld/quarters/2026-T3/filed', [
            'filed_at' => '2026-10-05', 'folio' => 'SITI-REL-2026T3', 'receipt' => UploadedFile::fake()->create('acuse.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonFragment(['message' => 'Reporte trimestral 2026-T3 registrado: 1 operación(es).']);
        $this->actingAs($officer)->post('/pld/quarters/2026-T3/filed', ['filed_at' => '2026-10-05', 'folio' => 'otra'], ['Accept' => 'application/json'])->assertStatus(409);

        $filing = PldQuarterlyFiling::sole();
        $this->assertEquals(1000, $filing->total_amount);
        $included = PldAlert::find($rows[0]['alerta']);
        $this->assertSame('SITI-REL-2026T3', $included->report_folio);
        $this->assertSame('reportar', $included->status);
        $this->assertNull(PldAlert::where('id', '!=', $included->id)->value('reported_at'), 'La operación del cuarto trimestre sigue pendiente');
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.quarterly_filed']);

        $this->actingAs($officer)->get('/pld')->assertInertia(fn ($page) => $page->has('quarters', 5)
            ->where('quarters.0.period', '2026-T4')->where('quarters.0.closed', false)
            ->where('quarters.1.period', '2026-T3')->where('quarters.1.filing.folio', 'SITI-REL-2026T3'));
    }

    public function test_an_unfiled_quarter_shows_up_in_the_daily_email_even_without_operations(): void
    {
        Mail::fake();
        $this->userWithRole('Oficial de cumplimiento');

        $this->travelTo(Carbon::parse('2026-10-08 09:00'));
        $this->artisan('pld:kyc-reviews')->expectsOutputToContain('reporte trimestral 2026-T3 sin presentar')->assertSuccessful();
        Mail::assertSent(PldReviewsDue::class, fn ($mail) => $mail->quarter['period'] === '2026-T3' && $mail->quarter['operations'] === 0);

        PldQuarterlyFiling::create(['period' => '2026-T3', 'due_at' => now(), 'filed_at' => now(), 'folio' => 'CEROS']);
        $this->artisan('pld:kyc-reviews')->expectsOutputToContain('No hay expedientes')->assertSuccessful();
    }

    public function test_program_documents_keep_every_version_and_flag_reviews(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00'));
        $officer = $this->userWithRole('Oficial de cumplimiento');
        $this->actingAs($this->userWithRole('Gerente'))->get('/pld/program')->assertForbidden();

        $upload = fn (array $data) => $this->actingAs($officer)->post('/pld/program/documents', $data + [
            'type' => 'manual', 'title' => 'Manual de PLD', 'approved_by_body' => 'Consejo de administración',
            'file' => UploadedFile::fake()->create('manual.pdf', 100, 'application/pdf'),
        ]);

        $upload(['version' => '1.0', 'approved_at' => '2025-06-01'])->assertSessionHasNoErrors();
        $upload(['version' => '1.0', 'approved_at' => '2025-07-01'])->assertSessionHasErrors('version');

        $status = collect($this->actingAs($officer)->get('/pld/program')->assertOk()->viewData('page')['props']['status'])->keyBy('type');
        $this->assertSame('revisar', $status['manual']['status'], 'Aprobado hace más de 12 meses');
        $this->assertSame('falta', $status['auditoria']['status']);

        $upload(['version' => '2.0', 'approved_at' => '2026-11-15'])->assertSessionHasNoErrors();
        $this->assertSame(2, PldDocument::where('type', 'manual')->count(), 'La versión anterior se conserva');
        $status = collect($this->actingAs($officer)->get('/pld/program')->viewData('page')['props']['status'])->keyBy('type');
        $this->assertSame('vigente', $status['manual']['status']);
        $this->assertSame('2.0', $status['manual']['current']['version']);
        $this->assertSame(64, strlen($status['manual']['current']['sha256']));

        $this->actingAs($officer)->get('/pld/program/documents/'.PldDocument::first()->id)->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.program_document']);
    }

    public function test_annual_training_is_recorded_and_untrained_staff_is_listed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00'));
        $officer = $this->userWithRole('Oficial de cumplimiento', ['name' => 'Olga Oficial']);
        $advisor = $this->userWithRole('Advisor', ['name' => 'Arturo Asesor']);
        $analyst = $this->userWithRole('Analista de crédito', ['name' => 'Ana Analista']);

        $this->actingAs($officer)->post('/pld/program/trainings', ['title' => 'PLD 2026', 'held_at' => '2026-11-10', 'hours' => 4, 'modality' => 'presencial'])
            ->assertSessionHasErrors('attendees');
        $this->actingAs($officer)->post('/pld/program/trainings', [
            'title' => 'Capacitación anual PLD 2026', 'held_at' => '2026-11-10', 'hours' => 4, 'modality' => 'en_linea', 'instructor' => 'Despacho externo',
            'attendees' => [
                ['user_id' => $officer->id, 'score' => 95, 'passed' => 1],
                ['user_id' => $advisor->id, 'score' => 50, 'passed' => 0],
            ],
            'evidence' => UploadedFile::fake()->create('constancias.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $training = PldTraining::sole();
        $this->assertSame(2, $training->users()->count());
        $this->actingAs($officer)->get("/pld/program/trainings/{$training->id}/evidence")->assertOk();

        // Quien no aprobó cuenta como sin capacitación; el año pasado no cuenta para este
        $this->actingAs($officer)->get('/pld/program')->assertInertia(fn ($page) => $page->component('Pld/Program')
            ->where('untrained', fn ($list) => collect($list)->pluck('name')->sort()->values()->all() === ['Ana Analista', 'Arturo Asesor'])
            ->has('trainings', 1));
        $this->actingAs($officer)->get('/pld/program?year=2025')->assertInertia(fn ($page) => $page->has('untrained', 3));
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.training_recorded']);
        $this->assertNotNull($analyst);
    }
}
