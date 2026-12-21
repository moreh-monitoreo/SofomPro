<?php

namespace Tests\Feature;

use App\Mail\PldReviewsDue;
use App\Models\ComplianceCommitteeMember;
use App\Models\ComplianceCommitteeSession;
use App\Models\Customer;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\PaymentRegistrar;
use App\Services\Pld\PldScreening;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

/** PLD: suspensión por listas, cotejo del propietario real, dictamen en sesión del comité y plazos y acuses de reportes. */
class PldReportingTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->role('Customer');
        // Miércoles
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
        PldScreening::flushStatic();
    }

    protected function tearDown(): void
    {
        PldScreening::flushStatic();
        parent::tearDown();
    }

    private function listed(string $name, ?string $rfc = null): WatchlistEntry
    {
        return WatchlistEntry::create([
            'source' => 'UIF', 'external_id' => uniqid(), 'name' => $name,
            'normalized_name' => \App\Services\Pld\NameNormalizer::normalize($name), 'aliases' => [], 'birth_years' => [], 'rfc' => $rfc,
            'program' => 'Lista de Personas Bloqueadas',
        ]);
    }

    public function test_a_confirmed_match_suspends_every_operation_until_compliance_lifts_it(): void
    {
        Storage::fake(config('filesystems.documents'));
        ['loan' => $loan, 'customer' => $customer, 'owner' => $owner, 'details' => $details] = $this->approvedLoan();
        $this->listed('Persona Bloqueada', $customer->rfc);
        $officer = $this->userWithRole('Oficial de cumplimiento');
        $admin = $this->userWithRole('Administrator');

        $match = app(PldScreening::class)->screen($customer, $loan)->sole();
        $this->actingAs($officer)->postJson("/pld/matches/{$match->id}/resolve", ['status' => 'confirmada', 'note' => 'Mismo RFC completo que la lista de la UIF'])
            ->assertOk()->assertJsonFragment(['message' => 'Coincidencia confirmada: se suspendieron las operaciones con el cliente (sin desembolsos ni pagos). Presenta el reporte a la autoridad a más tardar el 22/10/2026 12:00.']);

        $this->assertNotNull($customer->fresh()->pld_suspended_at);
        $alert = PldAlert::where('rule', 'persona_bloqueada')->sole();
        $this->assertSame('reportar', $alert->status);
        $this->assertSame('2026-10-22 12:00:00', $alert->report_due_at->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.customer_suspended']);

        // Sin pagos manuales, sin pago en línea (al cliente no se le dice por qué) y sin desembolso
        $this->actingAs($admin)->postJson("/loans/{$loan->id}/payments/receive", ['method' => 'EFECTIVO', 'amount' => 100])->assertStatus(423);
        $this->actingAs($owner)->postJson('/create-checkout-session', ['payment_id' => $details->first()->id])
            ->assertStatus(423)->assertJsonFragment(['message' => 'Por ahora no es posible pagar en línea. Comunícate con nosotros para continuar.']);
        $loan->forceFill(['disbursed_at' => null])->save();
        $this->actingAs($admin)->post("/loans/{$loan->id}/disburse", [
            'method' => 'EFECTIVO', 'reference' => 'REC-1', 'receipt' => UploadedFile::fake()->create('c.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(423);

        // Un pago en línea que entra de todos modos genera alerta
        app(PaymentRegistrar::class)->apply($loan->fresh(), 100, 'STRIPE', 'pi_1');
        $this->assertTrue(PldAlert::where('rule', 'pago_cliente_suspendido')->exists());

        $this->actingAs($officer)->postJson("/pld/customers/{$customer->id}/lift-suspension", ['note' => 'corto'])->assertStatus(422);
        $this->actingAs($officer)->postJson("/pld/customers/{$customer->id}/lift-suspension", ['note' => 'Oficio UIF 110/2026: la persona fue eliminada de la lista'])->assertOk();
        $this->assertNull($customer->fresh()->pld_suspended_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.customer_unsuspended']);
    }

    public function test_the_beneficial_owner_is_screened_too(): void
    {
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $this->listed('Pedro Ruiz Soto');
        $customer->forceFill(['owner_is_self' => false, 'beneficial_owner' => 'Pedro Ruiz Soto, hermano'])->save();

        $match = app(PldScreening::class)->screen($customer, $loan)->sole();

        $this->assertSame('propietario_real', $match->subject);
        $this->assertSame('Pedro Ruiz Soto', $match->subject_name);
        $this->assertSame('nombre', $match->matched_on);

        // Si los recursos son propios no se coteja a nadie más
        $customer->forceFill(['owner_is_self' => true])->save();
        PldMatch::query()->delete();
        $this->assertCount(0, app(PldScreening::class)->screen($customer->fresh(), $loan));
    }

    private function members(): array
    {
        return collect(['presidente' => 'María Torres', 'secretario' => 'Juan Ríos', 'vocal' => 'Ana Lima'])
            ->map(fn ($name, $role) => ComplianceCommitteeMember::create(['name' => $name, 'position' => 'Dirección', 'role' => $role, 'appointed_at' => '2026-01-10']))
            ->values()->all();
    }

    public function test_committee_sessions_record_attendees_and_minutes(): void
    {
        Storage::fake(config('filesystems.documents'));
        $officer = $this->userWithRole('Oficial de cumplimiento');
        [$president, $secretary, $vocal] = $this->members();
        $vocal->update(['removed_at' => '2026-05-01', 'removal_reason' => 'Renuncia']);

        $this->actingAs($officer)->post('/pld/committee/sessions', ['held_at' => '2026-10-21', 'attendees' => [$president->id]])->assertSessionHasErrors('attendees');
        $this->actingAs($officer)->post('/pld/committee/sessions', ['held_at' => '2026-10-21', 'attendees' => [$president->id, $vocal->id]])->assertSessionHasErrors('attendees');
        $this->actingAs($officer)->post('/pld/committee/sessions', [
            'held_at' => '2026-10-21', 'folio' => 'CCC-10/2026', 'attendees' => [$president->id, $secretary->id],
            'agreements' => 'Se dictaminaron las alertas del mes', 'minutes' => UploadedFile::fake()->create('acta.pdf', 30, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $session = ComplianceCommitteeSession::sole();
        $this->assertSame([$president->id, $secretary->id], $session->attendees);
        Storage::disk(config('filesystems.documents'))->assertExists($session->minutes_path);
        $this->actingAs($officer)->get("/pld/committee/sessions/{$session->id}/minutes")->assertOk();
        $this->actingAs($officer)->get('/pld/committee')->assertInertia(fn ($page) => $page->has('sessions', 1)->where('sessions.0.attendees', ['María Torres', 'Juan Ríos']));
    }

    public function test_dictamen_sets_report_deadlines_and_the_acknowledgement_closes_them(): void
    {
        Mail::fake();
        Storage::fake(config('filesystems.documents'));
        $officer = $this->userWithRole('Oficial de cumplimiento');
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $unusual = PldAlert::create(['type' => 'inusual', 'rule' => 'pago_muy_alto', 'loan_id' => $loan->id, 'customer_id' => $customer->id, 'description' => 'Pago alto', 'status' => 'pendiente']);
        $relevant = PldAlert::create(['type' => 'relevante', 'rule' => 'efectivo_relevante', 'loan_id' => $loan->id, 'customer_id' => $customer->id, 'description' => 'Efectivo', 'status' => 'pendiente']);
        $old = ComplianceCommitteeSession::create(['held_at' => '2026-09-01', 'attendees' => []]);
        $session = ComplianceCommitteeSession::create(['held_at' => '2026-10-21', 'folio' => 'CCC-10', 'attendees' => []]);

        $resolve = fn (PldAlert $a, array $extra = []) => $this->actingAs($officer)->postJson("/pld/alerts/{$a->id}/resolve", ['status' => 'reportar', 'note' => 'Se reporta por exceder el perfil'] + $extra);

        $resolve($unusual)->assertStatus(422)->assertJsonValidationErrors('committee_session_id');
        $resolve($unusual, ['committee_session_id' => $old->id])->assertStatus(422);
        $resolve($unusual, ['committee_session_id' => $session->id])->assertOk();
        // 3 días hábiles desde la sesión del miércoles 21: jueves, viernes y lunes
        $this->assertSame('2026-10-26', $unusual->fresh()->report_due_at->toDateString());
        $this->assertSame($session->id, $unusual->fresh()->committee_session_id);

        // Las relevantes no pasan por el comité: 10 días hábiles después del cierre del trimestre (1 de enero es inhábil)
        $resolve($relevant)->assertOk();
        $this->assertSame('2027-01-15', $relevant->fresh()->report_due_at->toDateString());

        $this->actingAs($officer)->get('/pld')->assertInertia(fn ($page) => $page->has('toReport', 2)->where('toReport.0.id', $unusual->id));

        // El aviso diario incluye el reporte que vence pronto
        $this->travelTo(Carbon::parse('2026-10-23 09:00'));
        $this->artisan('pld:kyc-reviews')->expectsOutputToContain('1 reporte(s) por vencer o vencidos')->assertSuccessful();
        Mail::assertSent(PldReviewsDue::class, fn ($mail) => $mail->reports->pluck('id')->all() === [$unusual->id]);

        // Acuse fuera de plazo: se registra y queda la constancia
        $this->travelTo(Carbon::parse('2026-10-27 10:00'));
        $this->actingAs($officer)->post("/pld/alerts/{$unusual->id}/reported", ['reported_at' => '2026-10-27'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('folio');
        $this->actingAs($officer)->post("/pld/alerts/{$unusual->id}/reported", [
            'reported_at' => '2026-10-27', 'folio' => 'SITI-000123', 'receipt' => UploadedFile::fake()->create('acuse.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonFragment(['message' => 'Reporte registrado fuera de plazo (vencía el 26/10/2026). Queda constancia en la bitácora.']);

        $unusual->refresh();
        $this->assertSame('SITI-000123', $unusual->report_folio);
        $this->actingAs($officer)->get("/pld/alerts/{$unusual->id}/receipt")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.alert_reported']);
        $this->actingAs($officer)->post("/pld/alerts/{$unusual->id}/reported", ['reported_at' => '2026-10-27', 'folio' => 'X'], ['Accept' => 'application/json'])->assertStatus(409);

        $csv = $this->actingAs($officer)->get('/pld/alerts/export?from=2026-10-01&to=2026-10-31')->assertOk()->streamedContent();
        $this->assertStringContainsString('SITI-000123', $csv);
        $this->assertStringContainsString('Sesión CCC-10 del 21/10/2026', $csv);
    }
}
