<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Loan;
use App\Models\PldAlert;
use App\Models\PldMatch;
use App\Models\WatchlistEntry;
use App\Services\PaymentRegistrar;
use App\Services\Pld\PldRisk;
use App\Services\Pld\PldScreening;
use App\Services\Pld\WatchlistImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class PldTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    private const SDN = "9001,\"PEREZ GARCIA, Juan Carlos\",\"individual\",\"SDNTK\",-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,\"DOB 15 Mar 1975; R.F.C. PEGJ750315AB1 (Mexico); C.U.R.P. PEGJ750315HSLRRN09 (Mexico).\"\n"
        ."9002,\"ACME TRADING LTD\",\"-0- \",\"SDGT\",-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- \n"
        ."9003,\"LOPEZ RUIZ, Maria\",\"individual\",\"SDNTK\",-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,-0- ,\"DOB 1950.\"\n";

    private const ALT = "9001,100,\"aka\",\"PEREZ, El Gallo\",-0- \n";

    private const UN = '<?xml version="1.0" encoding="UTF-8"?><CONSOLIDATED_LIST><INDIVIDUALS>'
        .'<INDIVIDUAL><DATAID>6907993</DATAID><FIRST_NAME>ERIC</FIRST_NAME><SECOND_NAME>BADEGE</SECOND_NAME><UN_LIST_TYPE>DRC</UN_LIST_TYPE>'
        .'<REFERENCE_NUMBER>CDi.001</REFERENCE_NUMBER><INDIVIDUAL_ALIAS><QUALITY/><ALIAS_NAME/></INDIVIDUAL_ALIAS>'
        .'<INDIVIDUAL_DATE_OF_BIRTH><TYPE_OF_DATE>EXACT</TYPE_OF_DATE><YEAR>1971</YEAR></INDIVIDUAL_DATE_OF_BIRTH></INDIVIDUAL>'
        .'</INDIVIDUALS><ENTITIES/></CONSOLIDATED_LIST>';

    public const SAT_69B = "\"Informacion actualizada al 31 de octubre de 2026\",,,\n"
        ."Listado completo de contribuyentes (Articulo 69-B del CFF),,,\n"
        ."No,RFC,Nombre del Contribuyente,Situacion del contribuyente\n"
        ."1,AAA080808HL8,\"FACTURERA DEL NORTE, S.A. DE C.V.\",Definitivo\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->role('Customer');
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
    }

    private function fakeLists(): void
    {
        Http::fake([
            '*SDN.CSV' => Http::response(self::SDN),
            '*ALT.CSV' => Http::response(self::ALT),
            '*consolidated.xml' => Http::response(self::UN),
            '*Listado_Completo_69-B.csv' => Http::response(self::SAT_69B),
        ]);
    }

    private function importLists(): void
    {
        $this->fakeLists();
        $importer = app(WatchlistImporter::class);
        $importer->run('OFAC', fn () => $importer->importOfac());
        $importer->run('ONU', fn () => $importer->importUn());
    }

    /** Solicitud lista para aprobar de un cliente con el nombre indicado. */
    private function pendingLoan(array $customer = []): Loan
    {
        $customer = Customer::create($customer + [
            'status_id' => $this->customerStatus('LOAN CREATED')->id,
            'name' => 'Laura', 'last_name' => 'Gómez', 'gender' => 'Femenino', 'email' => 'laura'.uniqid().'@example.com',
        ]);

        return $this->readyForApproval(Loan::create(['customer_id' => $customer->id, 'type' => 'NORMAL', 'amount' => 5000, 'term' => 6]));
    }

    public function test_public_lists_are_imported_with_aliases_and_ids(): void
    {
        $this->importLists();

        $this->assertSame(2, WatchlistEntry::where('source', 'OFAC')->count(), 'Solo personas físicas');
        $juan = WatchlistEntry::where('external_id', '9001')->sole();
        $this->assertSame('Juan Carlos PEREZ GARCIA', $juan->name);
        $this->assertSame('PEGJ750315AB1', $juan->rfc);
        $this->assertSame('PEGJ750315HSLRRN09', $juan->curp);
        $this->assertSame([1975], $juan->birth_years);
        $this->assertSame(['EL GALLO PEREZ'], $juan->aliases);
        $this->assertSame(1, WatchlistEntry::where('source', 'ONU')->count());
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('watchlist_imports')->where('status', 'ok')->count());
    }

    public function test_a_failed_download_keeps_the_previous_list(): void
    {
        $this->importLists();
        config(['promas.pld.ofac_sdn_url' => 'https://listas.example.test/caida.csv']);
        Http::fake(['listas.example.test/*' => Http::response('', 500)]);

        $result = app(WatchlistImporter::class)->run('OFAC', fn () => app(WatchlistImporter::class)->importOfac());

        $this->assertFalse($result['ok']);
        $this->assertSame(2, WatchlistEntry::where('source', 'OFAC')->count());
        $this->assertDatabaseHas('watchlist_imports', ['source' => 'OFAC', 'status' => 'error']);
    }

    public function test_a_name_match_blocks_the_approval_until_compliance_resolves_it(): void
    {
        $this->importLists();
        $loan = $this->pendingLoan(['name' => 'Juan', 'second_name' => 'Carlos', 'last_name' => 'Pérez', 'maiden_name' => 'García', 'birthday' => '1975-03-15']);

        $matches = app(PldScreening::class)->screen($loan->customer, $loan);
        $this->assertCount(1, $matches);
        $this->assertSame('nombre', $matches->first()->matched_on);

        $manager = $this->userWithRole('Gerente');
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'El cliente tiene 1 posible(s) coincidencia(s) en listas por revisar: el oficial de cumplimiento debe resolverlas antes de aprobar.']);

        $officer = $this->userWithRole('Oficial de cumplimiento');
        $this->actingAs($manager)->postJson("/pld/matches/{$matches->first()->id}/resolve", ['status' => 'descartada', 'note' => 'Otra persona: CURP distinta'])->assertForbidden();
        $this->actingAs($officer)->postJson("/pld/matches/{$matches->first()->id}/resolve", ['status' => 'descartada', 'note' => 'corto'])->assertStatus(422);
        $this->actingAs($officer)->postJson("/pld/matches/{$matches->first()->id}/resolve", ['status' => 'descartada', 'note' => 'Otra persona: CURP y domicilio distintos'])->assertOk();

        // Un segundo cotejo no vuelve a abrir la coincidencia descartada
        $this->assertCount(0, app(PldScreening::class)->screen($loan->customer->fresh(), $loan));
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.match_resolved']);
    }

    public function test_a_confirmed_match_blocks_the_customer_and_makes_them_high_risk(): void
    {
        $this->importLists();
        $loan = $this->pendingLoan(['name' => 'Iván', 'last_name' => 'Soto', 'rfc' => 'PEGJ750315XYZ']);

        $match = app(PldScreening::class)->screen($loan->customer, $loan)->sole();
        $this->assertSame('rfc', $match->matched_on);

        $this->actingAs($this->userWithRole('Oficial de cumplimiento'))
            ->postJson("/pld/matches/{$match->id}/resolve", ['status' => 'confirmada', 'note' => 'Mismo RFC y fecha de nacimiento'])->assertOk();

        $this->assertSame('alto', $loan->customer->fresh()->risk_level);
        $this->actingAs($this->userWithRole('Gerente'))->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'El cliente tiene una coincidencia confirmada en listas de personas bloqueadas o sancionadas: la solicitud no se puede aprobar.']);
    }

    public function test_names_that_only_share_one_word_or_a_different_birth_year_do_not_match(): void
    {
        $this->importLists();
        $screening = app(PldScreening::class);

        $sharesSurname = $this->pendingLoan(['name' => 'Pedro', 'last_name' => 'Pérez', 'maiden_name' => 'Núñez']);
        $this->assertCount(0, $screening->screen($sharesSurname->customer));

        $otherYear = $this->pendingLoan(['name' => 'Juan', 'second_name' => 'Carlos', 'last_name' => 'Pérez', 'maiden_name' => 'García', 'birthday' => '1990-01-01']);
        $this->assertCount(0, $screening->screen($otherYear->customer));

        $typo = $this->pendingLoan(['name' => 'Juan', 'second_name' => 'Carlos', 'last_name' => 'Peres', 'maiden_name' => 'Garcia']);
        $this->assertCount(1, $screening->screen($typo->customer), 'Una letra de diferencia en palabras largas sigue coincidiendo');
    }

    public function test_a_politically_exposed_customer_needs_enhanced_due_diligence(): void
    {
        $loan = $this->pendingLoan();
        $loan->customer->forceFill(['is_pep' => true, 'pep_details' => 'Regidor municipal'])->save();
        $manager = $this->userWithRole('Gerente');

        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Cliente de riesgo alto: faltan documentos de debida diligencia reforzada: Comprobante de ingresos.']);

        $loan->documentations()->create(['type' => 'Comprobante de ingresos', 'name' => 'Recibos de nómina', 'path' => 'x/nomina.pdf']);
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])
            ->assertStatus(422)->assertJsonPath('pld_high_risk', true);

        $note = 'Entrevista presencial; recursos provienen de su salario, se revisaron 3 recibos de nómina.';
        $this->actingAs($manager)->postJson("/loans/{$loan->id}/kyc/enhanced", [
            'interview_date' => '2026-10-20', 'interview_mode' => 'presencial',
            'relationship_purpose' => 'Crédito para remodelar su vivienda.',
            'funds_origin_detail' => 'Salario como regidora municipal, depositado por nómina.',
            'income_verified' => true, 'income_verification' => '3 recibos de nómina',
            'home_visit' => false, 'references_checked' => false,
            'pep_detail' => 'Regidora municipal 2024-2027; patrimonio de su salario.',
            'conclusion' => $note, 'recommendation' => 'favorable',
        ])->assertOk();
        $this->actingAs($manager)->putJson("/loans/{$loan->id}", ['status' => 'accepted'])->assertOk();

        $loan->refresh();
        $this->assertSame($note, $loan->pld_review_note);
        $this->assertSame($manager->id, $loan->pld_reviewed_by);
        $this->assertSame('alto', $loan->customer->risk_level);
    }

    public function test_the_risk_matrix_adds_up_factors(): void
    {
        config(['promas.pld.high_risk_states' => ['Sinaloa']]);
        $loan = $this->pendingLoan();
        $risk = app(PldRisk::class);

        $this->assertSame('bajo', $risk->evaluate($loan->customer, $loan)['level']);

        $loan->customer->employment()->update(['pld_activity' => 'Casas de empeño']);
        $this->assertSame('medio', $risk->evaluate($loan->customer->fresh(), $loan)['level']);

        $loan->customer->addresses()->update(['state' => 'Sinaloa']);
        $loan->forceFill(['amount' => 9000])->save();
        $result = $risk->evaluate($loan->customer->fresh(), $loan->fresh());
        $this->assertSame('alto', $result['level']);
        $this->assertSame(4, $result['points']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pld.risk_changed']);
    }

    public function test_payments_raise_relevant_and_unusual_alerts(): void
    {
        config(['promas.pld.relevant_usd' => 100, 'promas.pld.usd_rate' => 18]);
        ['loan' => $loan] = $this->approvedLoan();
        $registrar = app(PaymentRegistrar::class);

        // Efectivo de $1,800 o más: relevante
        $registrar->apply($loan, 2000, 'EFECTIVO');
        $this->assertTrue(PldAlert::where('type', 'relevante')->where('rule', 'efectivo_relevante')->exists());

        // Liquidación al mes de entregar el crédito: inusual
        $payoff = app(\App\Services\LoanLedger::class)->payoff($loan->fresh('payment.details'), now())['total'];
        $registrar->apply($loan->fresh(), $payoff, 'TRANSFERENCIA', 'SPEI-1', null, null, null, 'liquidacion');
        $this->assertTrue(PldAlert::where('type', 'inusual')->where('rule', 'liquidacion_temprana')->exists());

        $this->assertSame(0, PldAlert::where('rule', 'pago_muy_alto')->count(), 'Una liquidación no cuenta como pago desproporcionado');
    }

    public function test_compliance_reviews_alerts_and_staff_can_report_internal_concerns(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        $advisor = $this->userWithRole('Advisor');
        $officer = $this->userWithRole('Oficial de cumplimiento');

        $this->actingAs($advisor)->postJson("/loans/{$loan->id}/pld-alerts", ['description' => 'El cliente pidió pagar con dinero de un tercero sin explicar'])->assertOk();
        $alert = PldAlert::sole();
        $this->assertSame('interna', $alert->type);
        $this->assertSame($advisor->id, $alert->created_by);

        $this->actingAs($advisor)->get('/pld')->assertForbidden();
        $this->actingAs($officer)->get('/pld')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Pld/Index')->has('alerts', 1)->has('lists', 4));

        // Las internas preocupantes las dictamina el comité en sesión
        $this->actingAs($officer)->postJson("/pld/alerts/{$alert->id}/resolve", ['status' => 'reportar', 'note' => 'Se presenta reporte de operación interna preocupante'])
            ->assertStatus(422)->assertJsonValidationErrors('committee_session_id');
        $session = \App\Models\ComplianceCommitteeSession::create(['held_at' => today(), 'attendees' => []]);
        $this->actingAs($officer)->postJson("/pld/alerts/{$alert->id}/resolve", ['status' => 'reportar', 'note' => 'Se presenta reporte de operación interna preocupante', 'committee_session_id' => $session->id])->assertOk();
        $this->assertSame('reportar', $alert->fresh()->status);

        $csv = $this->actingAs($officer)->get('/pld/alerts/export?from=2026-10-01&to=2026-10-31')->assertOk()->streamedContent();
        $this->assertStringContainsString('Operación interna preocupante', $csv);
    }

    public function test_the_compliance_officer_uploads_the_blocked_persons_list(): void
    {
        $loan = $this->pendingLoan(['name' => 'Rosa', 'last_name' => 'Méndez', 'maiden_name' => 'Ortiz']);
        $officer = $this->userWithRole('Oficial de cumplimiento');
        $csv = "nombre,rfc,curp,fecha_nacimiento,alias\nRosa Mendez Ortiz,,,1980-02-01,La Güera|Rosita Mendez\nOtra Persona Bloqueada,OTPB800101AAA,,,\n";

        $this->actingAs($officer)->post('/pld/lists/uif', ['file' => UploadedFile::fake()->createWithContent('bloqueadas.csv', $csv)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.entries', 2)->assertJsonPath('data.new_matches', 1);

        $this->assertSame(2, WatchlistEntry::where('source', 'UIF')->count());
        $this->assertSame('UIF', PldMatch::where('customer_id', $loan->customer_id)->sole()->source);
    }

    public function test_the_daily_refresh_downloads_lists_and_screens_active_customers(): void
    {
        config(['promas.pld.auto_refresh' => true]);
        $this->fakeLists();
        $loan = $this->pendingLoan(['name' => 'Eric', 'last_name' => 'Badege']);

        $this->artisan('pld:refresh-lists')->expectsOutputToContain('Coincidencias nuevas: 1')->assertSuccessful();
        $this->artisan('pld:refresh-lists')->expectsOutputToContain('Las listas están al día.')->assertSuccessful();

        $this->assertSame('ONU', PldMatch::where('customer_id', $loan->customer_id)->sole()->source);
    }

    public function test_submitting_the_application_screens_and_rates_the_customer(): void
    {
        $this->importLists();
        $loan = $this->pendingLoan(['name' => 'Juan', 'second_name' => 'Carlos', 'last_name' => 'Pérez', 'maiden_name' => 'García']);
        $loan->forceFill(['validated_at' => null, 'validated_by' => null, 'validation_started_at' => null])->save();

        $this->actingAs($this->userWithRole('Analista de crédito'))->post("/loans/{$loan->id}/validate", [
            'bureau_folio' => 'BC-1', 'bureau_result' => 'Sin atrasos', 'bureau_score' => 700, 'pld_result' => 'sin_coincidencias',
            'pld_evidence' => UploadedFile::fake()->create('cotejo.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonFragment(['message' => 'Solicitud validada. Ya puede aprobarla un Gerente u otro Administrador. El cotejo automático encontró 1 posible(s) coincidencia(s) en listas: el oficial de cumplimiento debe revisarlas antes de aprobar.']);

        $this->assertNotNull($loan->customer->fresh()->risk_level);
    }
}
