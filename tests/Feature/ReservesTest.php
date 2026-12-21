<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ReportSetting;
use App\Models\ReserveSnapshot;
use App\Services\PaymentRegistrar;
use App\Services\PortfolioReport;
use App\Services\Reserves\ReserveCalculator;
use App\Services\Reserves\ReserveSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class ReservesTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Cuotas del préstamo de prueba: 5 sep, 5 oct y 5 nov de 2026; al 21 de octubre lleva 46 días de atraso
        $this->travelTo(Carbon::parse('2026-10-21 10:00'));
    }

    private function saveReserves(array $overrides = []): void
    {
        $value = array_replace(ReserveSettings::defaults(), $overrides);
        app(\App\Services\ReportSettings::class)->put(ReserveSettings::KEY, ReserveSettings::normalize($value), null);
    }

    /** Metodología de porcentaje fijo sobre capital, la que se usaba antes de la CNBV. */
    private function percentageMethod(array $overrides = []): void
    {
        $this->saveReserves($overrides + ['method' => 'porcentaje_por_tramo', 'base' => 'capital']);
    }

    private function logistic(float $z): float
    {
        return 1 / (1 + exp(-$z));
    }

    public function test_default_buckets_follow_the_cnbv_stages(): void
    {
        $settings = app(ReserveSettings::class);

        $this->assertSame('cnbv_consumo', $settings->all()['method']);
        $this->assertSame(['current', '1_30', '31_60', '61_89', '90_plus'], array_column($settings->buckets(), 'key'));
        $this->assertSame(2, $settings->bucketFor(89)['stage']);
        $this->assertSame(3, $settings->bucketFor(90)['stage'], 'Consumo: etapa 3 desde 90 días de atraso');
        $this->assertSame('90_plus', $settings->bucketFor(400)['key']);
    }

    public function test_cnbv_reserve_is_pi_times_sp_times_ei_for_a_late_loan(): void
    {
        $loan = $this->approvedLoan()['loan'];

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame(46, $row['days_overdue']);
        $this->assertSame(2, $row['stage']);
        $this->assertSame('P', $row['group']);
        $this->assertSame(2, $row['variables']['atr'], 'Septiembre y octubre vencidas sin pagar');
        $this->assertSame(2, $row['variables']['maxatr']);
        $this->assertEquals(0.0, $row['variables']['pago']);
        $this->assertSame(0, $row['variables']['meses'], 'Está atrasado hoy');

        // Grupo Personal sin información de buró: MEDIO = 1
        $pi = $this->logistic(-1.2924 + 0.8074 * 2 + 0.3155 * 2 - 0.8247 * 0 + 0.0405 - 0.0540 * 0);
        $this->assertEqualsWithDelta($pi, $row['pi'], 0.000001);
        $this->assertEquals(0.71, $row['sp'], 'ATR hasta 4: severidad de 71 %');
        $this->assertGreaterThan(3000, $row['base_balance'], 'La exposición incluye los intereses devengados no cobrados');
        $this->assertEqualsWithDelta($row['base_balance'] * $pi * 0.71, $row['reserve'], 0.01);
    }

    public function test_paying_the_arrears_lowers_the_probability_of_default(): void
    {
        ['loan' => $loan, 'details' => $details] = $this->approvedLoan();
        $late = app(ReserveCalculator::class)->forLoan($loan, today());

        app(PaymentRegistrar::class)->markPaid($details[1]->fresh(), 'TRANSFERENCIA', 'SPEI-1', null, Carbon::parse('2026-10-20 12:00'));
        $row = app(ReserveCalculator::class)->forLoan($loan->fresh(), today());

        $this->assertSame(0, $row['variables']['atr']);
        $this->assertSame(1, $row['variables']['maxatr'], 'Al cierre de septiembre debía una cuota');
        $this->assertSame(1, $row['variables']['meses'], 'Último atraso: septiembre');
        $this->assertSame(1, $row['stage']);
        $this->assertEqualsWithDelta($this->logistic(-1.2924 + 0.3155 + 0.0405 - 0.0540), $row['pi'], 0.000001);
        $this->assertLessThan($late['pi'], $row['pi']);
    }

    public function test_ninety_days_late_means_full_probability_and_full_interest(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->travelTo(Carbon::parse('2026-12-10 10:00'));

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame(96, $row['days_overdue']);
        $this->assertSame(3, $row['stage']);
        $this->assertEquals(1.0, $row['pi']);
        $this->assertEquals(0.71, $row['sp'], 'Tres cuotas vencidas: sigue en el primer renglón de severidad');
        $this->assertEqualsWithDelta($row['principal_balance'] * 0.71 + $row['interest_balance'], $row['reserve'], 0.01);
    }

    public function test_the_group_and_coefficients_come_from_the_parameters(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $cnbv = ReserveSettings::cnbvDefaults();
        $cnbv['product_groups']['NORMAL'] = 'O';
        $this->saveReserves(['cnbv' => $cnbv]);

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame('O', $row['group']);
        // Otro: ATR, %SDOIMP (saldo / original = 1), %PAGOS, VECES = 0.5 sin buró, MESES
        $pi = $this->logistic(-1.6044 + 1.1518 * 2 + 1.1215 * 1 - 1.8447 * 0 + 1.1554 * 0.5 - 0.0689 * 0);
        $this->assertEqualsWithDelta($pi, $row['pi'], 0.000001);
        $this->assertEquals(0.81, $row['sp']);
    }

    public function test_percentage_method_uses_the_rate_of_the_bucket(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->percentageMethod();

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame('31_60', $row['bucket']);
        $this->assertEquals(3000, $row['principal_balance']);
        $this->assertEquals(20.0, $row['rate']);
        $this->assertEquals(600.0, $row['reserve']);
        $this->assertNull($row['pi']);
    }

    public function test_changing_the_parameters_changes_the_classification_and_reserve(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->percentageMethod([
            'buckets' => [
                ['label' => 'Vigente', 'max_days' => 0, 'stage' => 1, 'rate' => 0.5],
                ['label' => 'Hasta 30', 'max_days' => 30, 'stage' => 2, 'rate' => 10],
                ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 75],
            ],
            'product_rates' => ['NORMAL' => ['31_plus' => 80]],
        ]);

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame('31_plus', $row['bucket']);
        $this->assertSame(3, $row['stage']);
        $this->assertEquals(80.0, $row['rate'], 'El porcentaje del producto gana sobre el general');
        $this->assertEquals(2400.0, $row['reserve']);

        // La cartera por antigüedad usa los mismos tramos
        $aging = collect(app(PortfolioReport::class)->aging()['buckets'])->keyBy('key');
        $this->assertSame(['current', '1_30', '31_plus'], $aging->keys()->all());
        $this->assertSame(1, $aging['31_plus']['count']);
    }

    public function test_interest_base_adds_unpaid_interest_and_stage_3_reserves_it_in_full(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->percentageMethod([
            'base' => 'capital_intereses',
            'buckets' => [
                ['label' => 'Vigente', 'max_days' => 0, 'stage' => 1, 'rate' => 1],
                ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 50],
            ],
        ]);

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertGreaterThan(320, $row['interest_balance'], 'Interés de las dos cuotas vencidas más el devengado de octubre');
        $this->assertEqualsWithDelta(3000 * 0.5 + $row['interest_balance'], $row['reserve'], 0.01);
    }

    public function test_the_month_end_snapshot_is_taken_once_and_keeps_its_parameters(): void
    {
        $this->approvedLoan();
        $this->travelTo(Carbon::parse('2026-11-01 09:00'));

        $this->artisan('reserves:snapshot')->expectsOutputToContain('Reservas de 2026-10: 1 crédito(s).')->assertSuccessful();
        $this->artisan('reserves:snapshot')->expectsOutputToContain(': 0 crédito(s).')->assertSuccessful();

        $snapshot = ReserveSnapshot::sole();
        $this->assertSame(56, $snapshot->days_overdue, 'Del 5 de septiembre al 31 de octubre');
        $this->assertSame('31_60', $snapshot->bucket);
        $this->assertSame('cnbv_consumo', $snapshot->method);
        $this->assertSame(2, $snapshot->variables['atr']);
        $this->assertEquals(0.71, $snapshot->sp);
        $this->assertEqualsWithDelta($snapshot->base_balance * $snapshot->pi * $snapshot->sp, $snapshot->reserve, 0.01);
        $this->assertFalse($snapshot->params_validated);
        $reserve = $snapshot->reserve;

        // Cambiar los parámetros después no recalcula la foto
        $this->percentageMethod(['buckets' => [
            ['label' => 'Vigente', 'max_days' => 0, 'stage' => 1, 'rate' => 1],
            ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 100],
        ]]);
        $this->artisan('reserves:snapshot')->assertSuccessful();
        $this->assertEquals($reserve, ReserveSnapshot::sole()->reserve);
    }

    public function test_managers_edit_and_validate_the_parameters_and_it_is_audited(): void
    {
        $payload = [
            'method' => 'porcentaje_por_tramo',
            'base' => 'capital',
            'stage3_interest_full' => true,
            'buckets' => [
                ['label' => 'Al corriente', 'max_days' => 0, 'stage' => 1, 'rate' => 0.5],
                ['label' => 'Con atraso', 'max_days' => 89, 'stage' => 2, 'rate' => 25],
                ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 100],
            ],
            'product_rates' => ['FUNERARIO' => ['1_89' => 15, 'current' => null], 'OTRO' => ['current' => 9]],
        ];

        $this->actingAs($this->userWithRole('Advisor'))->get('/reports/settings')->assertForbidden();
        $this->actingAs($this->userWithRole('Advisor'))->put('/reports/settings/reserves', $payload)->assertForbidden();

        $manager = $this->userWithRole('Gerente');
        $this->actingAs($manager)->get('/reports/settings')->assertOk()
            ->assertInertia(fn ($page) => $page->where('reserves.value.cnbv.groups.P.coefficients.atr', 0.8074)->has('accounting.value.accounts'));
        $this->actingAs($manager)->put('/reports/settings/reserves', $payload)->assertSessionHasNoErrors();

        $stored = ReportSetting::where('key', 'reserves')->sole();
        $this->assertSame(['current', '1_89', '90_plus'], array_column($stored->value['buckets'], 'key'));
        $this->assertEquals(['FUNERARIO' => ['1_89' => 15]], $stored->value['product_rates'], 'Sin vacíos ni productos desconocidos');
        $this->assertEquals(-1.2924, $stored->value['cnbv']['groups']['P']['coefficients']['const'], 'Sin parámetros CNBV se guardan los iniciales');
        $this->assertNull($stored->validated_at);
        $this->assertTrue(AuditLog::where('action', 'report_settings.updated')->exists());

        $this->actingAs($manager)->post('/reports/settings/reserves/validate')->assertSessionHasNoErrors();
        $this->assertNotNull($stored->fresh()->validated_at);
        $this->assertSame($manager->id, $stored->fresh()->validated_by);

        // Un cambio posterior los vuelve provisionales
        $payload['buckets'][1]['rate'] = 30;
        $this->actingAs($manager)->put('/reports/settings/reserves', $payload);
        $this->assertNull($stored->fresh()->validated_at);
    }

    public function test_cnbv_parameters_are_saved_from_the_form(): void
    {
        $manager = $this->userWithRole('Gerente');
        $cnbv = ReserveSettings::cnbvDefaults();
        $cnbv['groups']['P']['coefficients']['atr'] = 0.9;
        $cnbv['groups']['P']['severity'] = [['max_atr' => 10, 'sp' => 70], ['max_atr' => 4, 'sp' => 60], ['max_atr' => 30, 'sp' => 100]];
        $cnbv['payroll_deduction']['FUNERARIO'] = true;
        $payload = array_replace(ReserveSettings::defaults(), ['cnbv' => $cnbv]);

        $this->actingAs($manager)->put('/reports/settings/reserves', $payload)->assertSessionHasNoErrors();

        $stored = ReportSetting::where('key', 'reserves')->sole()->value['cnbv'];
        $this->assertEquals(0.9, $stored['groups']['P']['coefficients']['atr']);
        $this->assertSame([4, 10, null], array_column($stored['groups']['P']['severity'], 'max_atr'), 'Ordenada y con el último renglón abierto');
        $this->assertTrue($stored['payroll_deduction']['FUNERARIO']);

        $cnbv['groups']['P']['severity'][0]['sp'] = 120;
        $this->actingAs($manager)->put('/reports/settings/reserves', array_replace($payload, ['cnbv' => $cnbv]))
            ->assertSessionHasErrors('cnbv.groups.P.severity.0.sp');
    }

    public function test_bucket_limits_must_go_up_and_the_last_one_is_open(): void
    {
        $manager = $this->userWithRole('Gerente');
        $payload = [
            'method' => 'porcentaje_por_tramo', 'base' => 'capital', 'stage3_interest_full' => false,
            'buckets' => [
                ['label' => 'A', 'max_days' => 30, 'stage' => 1, 'rate' => 1],
                ['label' => 'B', 'max_days' => 20, 'stage' => 2, 'rate' => 10],
                ['label' => 'C', 'max_days' => 40, 'stage' => 3, 'rate' => 100],
            ],
        ];

        $this->actingAs($manager)->put('/reports/settings/reserves', $payload)
            ->assertSessionHasErrors(['buckets.1.max_days', 'buckets.2.max_days']);
        $this->assertFalse(ReportSetting::exists());
    }

    public function test_the_reports_page_and_csv_flag_provisional_parameters(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $manager = $this->userWithRole('Gerente');
        $expected = app(ReserveCalculator::class)->forLoan($loan, today())['reserve'];

        $this->actingAs($manager)->get('/reports')->assertOk()->assertInertia(fn ($page) => $page
            ->where('reserves.totals.reserve', $expected)
            ->where('reserves.status.validated', false)
            ->has('reserves.buckets', 5));

        $csv = $this->actingAs($manager)->get('/reports/reserves/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('PARÁMETROS PROVISIONALES', $csv);
        $this->assertStringContainsString(number_format($expected, 2, '.', ''), $csv);
        $this->assertStringContainsString('PI', $csv);

        $this->travelTo(Carbon::parse('2026-11-03 09:00'));
        $csv = $this->actingAs($manager)->get('/reports/reserves/export?period=2026-10')->assertOk()->streamedContent();
        $this->assertStringContainsString('31 a 60 días', $csv);
        $this->assertSame(1, ReserveSnapshot::count(), 'Al descargar un mes cerrado sin foto, la toma');
    }
}
