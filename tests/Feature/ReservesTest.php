<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ReportSetting;
use App\Models\ReserveSnapshot;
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

    public function test_default_buckets_keep_the_previous_aging_keys(): void
    {
        $keys = array_column(app(ReserveSettings::class)->buckets(), 'key');

        $this->assertSame(['current', '1_30', '31_60', '61_90', '90_plus'], $keys);
        $this->assertSame('31_60', app(ReserveSettings::class)->bucketFor(46)['key']);
        $this->assertSame('90_plus', app(ReserveSettings::class)->bucketFor(400)['key']);
    }

    public function test_a_late_loan_gets_the_rate_of_its_bucket(): void
    {
        $loan = $this->approvedLoan()['loan'];

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame(46, $row['days_overdue']);
        $this->assertSame('31_60', $row['bucket']);
        $this->assertSame(2, $row['stage']);
        $this->assertEquals(3000, $row['principal_balance']);
        $this->assertEquals(20.0, $row['rate']);
        $this->assertEquals(600.0, $row['reserve']);
    }

    public function test_changing_the_parameters_changes_the_classification_and_reserve(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->saveReserves([
            'buckets' => [
                ['label' => 'Vigente', 'max_days' => 0, 'stage' => 1, 'rate' => 0.5],
                ['label' => 'Hasta 30', 'max_days' => 30, 'stage' => 2, 'rate' => 10],
                ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 75],
            ],
            'product_rates' => ['NORMAL' => ['30_plus' => 80]],
        ]);

        $row = app(ReserveCalculator::class)->forLoan($loan, today());

        $this->assertSame('30_plus', $row['bucket']);
        $this->assertSame(3, $row['stage']);
        $this->assertEquals(80.0, $row['rate'], 'El porcentaje del producto gana sobre el general');
        $this->assertEquals(2400.0, $row['reserve']);

        // La cartera por antigüedad usa los mismos tramos
        $aging = collect(app(PortfolioReport::class)->aging()['buckets'])->keyBy('key');
        $this->assertSame(['current', '1_30', '30_plus'], $aging->keys()->all());
        $this->assertSame(1, $aging['30_plus']['count']);
    }

    public function test_interest_base_adds_unpaid_interest_and_stage_3_reserves_it_in_full(): void
    {
        $loan = $this->approvedLoan()['loan'];
        $this->saveReserves([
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
        $this->assertEquals(600.0, $snapshot->reserve);
        $this->assertFalse($snapshot->params_validated);

        // Cambiar los parámetros después no recalcula la foto
        $this->saveReserves(['buckets' => [
            ['label' => 'Vigente', 'max_days' => 0, 'stage' => 1, 'rate' => 1],
            ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 100],
        ]]);
        $this->artisan('reserves:snapshot')->assertSuccessful();
        $this->assertEquals(600.0, ReserveSnapshot::sole()->reserve);
    }

    public function test_managers_edit_and_validate_the_parameters_and_it_is_audited(): void
    {
        $payload = [
            'method' => 'porcentaje_por_tramo',
            'base' => 'capital',
            'stage3_interest_full' => true,
            'buckets' => [
                ['label' => 'Al corriente', 'max_days' => 0, 'stage' => 1, 'rate' => 0.5],
                ['label' => 'Con atraso', 'max_days' => 90, 'stage' => 2, 'rate' => 25],
                ['label' => 'Vencida', 'max_days' => null, 'stage' => 3, 'rate' => 100],
            ],
            'product_rates' => ['FUNERARIO' => ['1_90' => 15, 'current' => null], 'OTRO' => ['current' => 9]],
        ];

        $this->actingAs($this->userWithRole('Advisor'))->get('/reports/settings')->assertForbidden();
        $this->actingAs($this->userWithRole('Advisor'))->put('/reports/settings/reserves', $payload)->assertForbidden();

        $manager = $this->userWithRole('Gerente');
        $this->actingAs($manager)->get('/reports/settings')->assertOk();
        $this->actingAs($manager)->put('/reports/settings/reserves', $payload)->assertSessionHasNoErrors();

        $stored = ReportSetting::where('key', 'reserves')->sole();
        $this->assertSame(['current', '1_90', '90_plus'], array_column($stored->value['buckets'], 'key'));
        $this->assertEquals(['FUNERARIO' => ['1_90' => 15]], $stored->value['product_rates'], 'Sin vacíos ni productos desconocidos');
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
        $this->approvedLoan();
        $manager = $this->userWithRole('Gerente');

        $this->actingAs($manager)->get('/reports')->assertOk()->assertInertia(fn ($page) => $page
            ->where('reserves.totals.reserve', 600)
            ->where('reserves.status.validated', false)
            ->has('reserves.buckets', 5));

        $csv = $this->actingAs($manager)->get('/reports/reserves/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('PARÁMETROS PROVISIONALES', $csv);
        $this->assertStringContainsString('600.00', $csv);

        $this->travelTo(Carbon::parse('2026-11-03 09:00'));
        $csv = $this->actingAs($manager)->get('/reports/reserves/export?period=2026-10')->assertOk()->streamedContent();
        $this->assertStringContainsString('31 a 60 días', $csv);
        $this->assertSame(1, ReserveSnapshot::count(), 'Al descargar un mes cerrado sin foto, la toma');
    }
}
