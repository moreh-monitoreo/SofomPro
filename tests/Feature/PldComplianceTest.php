<?php

namespace Tests\Feature;

use App\Mail\PldReviewsDue;
use App\Models\ComplianceCommitteeMember;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\PaymentRegistrar;
use App\Services\Pld\KycReviews;
use App\Services\Pld\PldMonitor;
use App\Services\Pld\PldScreening;
use App\Services\Pld\PldSettings;
use App\Services\Pld\WatchlistImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

/** Fase PLD: umbrales configurables, lista 69-B, perfil transaccional, desembolsos, comité y revisión de expedientes. */
class PldComplianceTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->role('Customer');
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
    }

    /** El SAT publica la lista en Windows-1252 con líneas de título antes de los encabezados. */
    private function sat69b(): string
    {
        $csv = "\"Información actualizada al 31 de octubre de 2026; los listados son de carácter público.\",,,,\n"
            ."Listado completo de contribuyentes (Artículo 69-B del CFF),,,,\n"
            ."No,RFC,Nombre del Contribuyente,Situación del contribuyente,Número y fecha de oficio\n"
            ."1,PELA900101ABA,\"PÉREZ LÓPEZ ANA\",Definitivo,500-05-2018\n"
            ."2,GOMJ800101AB1,\"GÓMEZ MARTÍNEZ JUAN\",Presunto,500-05-2019\n"
            ."3,AAA080808HL8,\"ASESORES EN AVALÚOS Y ACTIVOS, S.A. DE C.V.\",Sentencia Favorable,500-05-2018\n"
            ."4,AAA091014835,\"AQUAERIS, S.C.\",Desvirtuado,500-05-2016\n";

        return mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
    }

    public function test_the_sat_69b_list_keeps_only_listed_taxpayers_and_matches_by_full_rfc(): void
    {
        $importer = app(WatchlistImporter::class);
        $result = $importer->run('SAT69B', fn () => $importer->importSat69b($this->sat69b()));

        $this->assertTrue($result['ok']);
        $this->assertSame(2, WatchlistEntry::where('source', 'SAT69B')->count(), 'Sin desvirtuados ni sentencias favorables');
        $entry = WatchlistEntry::where('external_id', 'PELA900101ABA')->sole();
        $this->assertSame('PÉREZ LÓPEZ ANA', $entry->name);
        $this->assertSame('Art. 69-B CFF: Definitivo', $entry->program);

        // Mismo RFC completo: coincidencia
        ['customer' => $customer, 'loan' => $loan] = $this->approvedLoan();
        $match = app(PldScreening::class)->screen($customer, $loan)->sole();
        $this->assertSame('SAT69B', $match->source);
        $this->assertSame('rfc', $match->matched_on);

        // Mismos 10 primeros caracteres pero otra homoclave, o mismo nombre con otro RFC: no es la misma persona
        $homonym = Customer::create(['status_id' => $this->customerStatus('LOAN CREATED')->id, 'gender' => 'Masculino', 'name' => 'Juan', 'last_name' => 'Gómez', 'maiden_name' => 'Martínez', 'rfc' => 'GOMJ800101ZZ9', 'email' => 'jg@example.com']);
        $this->assertCount(0, app(PldScreening::class)->screen($homonym));
    }

    public function test_the_automatic_refresh_includes_the_69b_list(): void
    {
        config(['promas.pld.auto_refresh' => true]);
        \Illuminate\Support\Facades\Http::fake([
            '*SDN.CSV' => \Illuminate\Support\Facades\Http::response("9001,\"PEREZ, Juan\",\"individual\",\"SDNTK\",-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- \n"),
            '*ALT.CSV' => \Illuminate\Support\Facades\Http::response(''),
            '*consolidated.xml' => \Illuminate\Support\Facades\Http::response('<?xml version="1.0"?><CONSOLIDATED_LIST><INDIVIDUALS><INDIVIDUAL><DATAID>1</DATAID><FIRST_NAME>ERIC</FIRST_NAME><SECOND_NAME>BADEGE</SECOND_NAME></INDIVIDUAL></INDIVIDUALS></CONSOLIDATED_LIST>'),
            '*Listado_Completo_69-B.csv' => \Illuminate\Support\Facades\Http::response($this->sat69b()),
        ]);

        $results = app(WatchlistImporter::class)->refreshIfDue();

        $this->assertSame(['OFAC', 'ONU', 'SAT69B'], array_keys($results));
        $this->assertTrue($results['SAT69B']['ok']);
        $this->assertSame(2, $results['SAT69B']['entries']);
    }

    public function test_compliance_configures_thresholds_and_the_monitor_uses_them(): void
    {
        $officer = $this->userWithRole('Oficial de cumplimiento');
        $manager = $this->userWithRole('Gerente');
        $value = app(PldSettings::class)->all();

        $this->actingAs($manager)->get('/pld/settings')->assertForbidden();
        $this->actingAs($officer)->get('/pld/settings')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Pld/Settings')->where('status.validated', false));

        $this->actingAs($officer)->put('/pld/settings', ['relevant_usd' => 0] + $value)->assertSessionHasErrors('relevant_usd');
        $this->actingAs($officer)->put('/pld/settings', ['relevant_usd' => 100, 'usd_rate' => 18, 'high_risk_states' => ['Sinaloa', ' ', 'Sinaloa']] + $value)
            ->assertSessionHasNoErrors();

        $settings = app(PldSettings::class);
        $this->assertSame(1800.0, $settings->relevantMxn());
        $this->assertSame(['Sinaloa'], $settings->get('high_risk_states'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'report_settings.updated']);

        ['loan' => $loan] = $this->approvedLoan();
        app(PaymentRegistrar::class)->apply($loan, 1900, 'EFECTIVO');
        $this->assertTrue(PldAlert::where('rule', 'efectivo_relevante')->exists(), 'El umbral guardado en pantalla manda sobre el de config');

        $this->actingAs($officer)->post('/pld/settings/validate')->assertRedirect();
        $this->assertTrue(app(PldSettings::class)->status()['validated']);
    }

    /** Cliente con perfil declarado: paga por transferencia, una vez al mes, unos $1,200. */
    private function profiledLoan(array $profile = []): Loan
    {
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $this->meetsCreditPolicy($customer);
        $customer->forceFill($profile + [
            'funds_source' => 'Sueldo o salario', 'owner_is_self' => true,
            'expected_payment_method' => 'TRANSFERENCIA', 'expected_monthly_operations' => 1, 'expected_monthly_amount' => 1200,
        ])->save();

        return $loan->fresh();
    }

    public function test_payments_outside_the_declared_profile_raise_alerts_once(): void
    {
        $loan = $this->profiledLoan();
        $registrar = app(PaymentRegistrar::class);

        // Cuota normal por la forma declarada: sin alertas
        $registrar->apply($loan, 1160, 'TRANSFERENCIA', 'SPEI-1');
        $this->assertSame(0, PldAlert::count());

        // Efectivo cuando declaró transferencia
        $registrar->apply($loan->fresh(), 500, 'EFECTIVO');
        $this->assertTrue(PldAlert::where('rule', 'fuera_perfil_forma_pago')->exists());

        // $2,160 en 30 días contra $1,200 declarados (+50 %): fuera de perfil por monto; y 3 pagos contra 1 + 2 tolerados: aún no
        $registrar->apply($loan->fresh(), 500, 'TRANSFERENCIA', 'SPEI-2');
        $this->assertSame(1, PldAlert::where('rule', 'fuera_perfil_monto')->count());
        $this->assertSame(0, PldAlert::where('rule', 'fuera_perfil_frecuencia')->count());

        // Cuarto pago: frecuencia fuera de perfil; el de monto no se repite dentro de la ventana
        $registrar->apply($loan->fresh(), 100, 'TRANSFERENCIA', 'SPEI-3');
        $this->assertSame(1, PldAlert::where('rule', 'fuera_perfil_frecuencia')->count());
        $this->assertSame(1, PldAlert::where('rule', 'fuera_perfil_monto')->count());
        $this->assertSame('inusual', PldAlert::where('rule', 'fuera_perfil_frecuencia')->value('type'));
    }

    public function test_customers_without_a_declared_profile_only_get_the_income_rule(): void
    {
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $this->meetsCreditPolicy($customer, ['monthly_income' => 2000, 'other_income' => 0]);

        app(PaymentRegistrar::class)->apply($loan, 2500, 'EFECTIVO');

        $this->assertSame(0, PldAlert::where('rule', 'like', 'fuera_perfil%')->count());
        $alert = PldAlert::where('rule', 'pagos_mayores_ingreso')->sole();
        $this->assertStringContainsString('ingreso mensual declarado ($2,000.00)', $alert->description);
    }

    public function test_paying_with_someone_elses_money_raises_the_risk(): void
    {
        $loan = $this->profiledLoan(['owner_is_self' => false, 'beneficial_owner' => 'Pedro Ruiz, hermano']);

        $risk = app(\App\Services\Pld\PldRisk::class)->evaluate($loan->customer, $loan);

        $this->assertSame('medio', $risk['level']);
        $this->assertContains('Los recursos son de otra persona: Pedro Ruiz, hermano', $risk['factors']);
    }

    public function test_disbursements_are_monitored(): void
    {
        config(['promas.pld.relevant_usd' => 100, 'promas.pld.usd_rate' => 18]);
        ['loan' => $loan, 'customer' => $customer] = $this->approvedLoan();
        $customer->forceFill(['clabe' => '002010077777777771'])->save();

        $loan->forceFill(['disbursed_at' => now(), 'disbursement_method' => 'SPEI', 'disbursement_clabe' => '012180015555555556', 'disbursed_amount' => 2800])->save();
        $alerts = app(PldMonitor::class)->onDisbursement($loan->fresh());
        $this->assertSame(['desembolso_cuenta_tercero'], array_map(fn ($a) => $a->rule, $alerts));
        $this->assertCount(0, app(PldMonitor::class)->onDisbursement($loan->fresh()), 'No se repite');

        $loan->forceFill(['disbursement_method' => 'EFECTIVO', 'disbursement_clabe' => null])->save();
        $this->assertSame('relevante', app(PldMonitor::class)->onDisbursement($loan->fresh())[0]->type);
        $this->assertSame(2, PldAlert::whereNull('loan_payment_id')->where('loan_id', $loan->id)->count());
    }

    public function test_the_compliance_committee_tracks_changes_and_pending_notices(): void
    {
        $officer = $this->userWithRole('Oficial de cumplimiento');
        $this->actingAs($this->userWithRole('Gerente'))->get('/pld/committee')->assertForbidden();

        $this->actingAs($officer)->post('/pld/committee', [
            'name' => 'María Torres', 'position' => 'Directora general', 'role' => 'presidente', 'appointed_at' => '2026-10-01', 'appointment_reference' => 'Acta 3/2026',
        ])->assertSessionHasNoErrors();
        $this->actingAs($officer)->post('/pld/committee', [
            'name' => 'Otro Presidente', 'position' => 'Director', 'role' => 'presidente', 'appointed_at' => '2026-10-02',
        ])->assertSessionHasErrors('role');

        $member = ComplianceCommitteeMember::sole();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.committee_appointed']);

        // Plazo por defecto: 10 días; el alta del 1 de octubre ya venció el 11
        $pending = ComplianceCommitteeMember::pendingNotices(10);
        $this->assertCount(1, $pending);
        $this->assertSame('2026-10-11', $pending[0]['due_at']->toDateString());

        $this->actingAs($officer)->post("/pld/committee/{$member->id}/notified", ['change' => 'alta', 'notified_at' => '2026-09-01'])->assertSessionHasErrors('notified_at');
        $this->actingAs($officer)->post("/pld/committee/{$member->id}/notified", ['change' => 'alta', 'notified_at' => '2026-10-05'])->assertSessionHasNoErrors();
        $this->assertCount(0, ComplianceCommitteeMember::pendingNotices(10));

        $this->actingAs($officer)->post("/pld/committee/{$member->id}/remove", ['removed_at' => '2026-10-20', 'removal_reason' => 'Renuncia al cargo'])->assertSessionHasNoErrors();
        $pending = ComplianceCommitteeMember::pendingNotices(10);
        $this->assertSame('baja', $pending[0]['change']);

        $this->actingAs($officer)->get('/pld/committee')->assertOk()->assertInertia(fn ($page) => $page->component('Pld/Committee')
            ->has('active', 0)->has('history', 1)->has('pending', 1));
    }

    public function test_customer_files_are_due_for_review_by_risk_level(): void
    {
        Mail::fake();
        $officer = $this->userWithRole('Oficial de cumplimiento');
        ['customer' => $low] = $this->approvedLoan();
        ['customer' => $high] = $this->approvedLoan();
        $low->forceFill(['risk_level' => 'bajo', 'kyc_reviewed_at' => now()->subMonths(13)])->saveQuietly();
        $high->forceFill(['risk_level' => 'alto', 'kyc_reviewed_at' => now()->subMonths(13)])->saveQuietly();

        $due = app(KycReviews::class)->due();
        $this->assertSame([$high->id], $due->map(fn ($row) => $row['customer']->id)->all(), 'Riesgo alto: cada 12 meses; bajo: cada 36');

        $this->artisan('pld:kyc-reviews')->expectsOutputToContain('1 expediente(s) por actualizar')->assertSuccessful();
        Mail::assertSent(PldReviewsDue::class, fn ($mail) => $mail->hasTo($officer->email) && $mail->due->count() === 1);

        $this->actingAs($officer)->getJson('/pld')->assertOk();
        $this->actingAs($officer)->postJson("/pld/customers/{$high->id}/kyc-review", ['note' => 'corto'])->assertStatus(422);
        $this->actingAs($officer)->postJson("/pld/customers/{$high->id}/kyc-review", ['note' => 'Se actualizó INE y comprobante de domicilio'])->assertOk();

        $this->assertCount(0, app(KycReviews::class)->due());
        $this->assertSame($officer->id, $high->fresh()->kyc_reviewed_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.kyc_reviewed']);
    }
}
