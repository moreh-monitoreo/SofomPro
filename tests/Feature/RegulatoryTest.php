<?php

namespace Tests\Feature;

use App\Services\Regulatory\RegulatoryCalendar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class RegulatoryTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    public function test_deadlines_are_counted_in_business_days(): void
    {
        $calendar = app(RegulatoryCalendar::class);
        $today = Carbon::parse('2026-12-21');

        // Primeros 5 días hábiles de enero de 2027: el 1 es festivo
        $this->assertSame('2027-01-08', $calendar->nextDue(['monthly_business_days', 5], $today)[0]->toDateString());
        $this->assertSame('2027-01-15', $calendar->nextDue(['quarterly_business_days', 10], $today)[0]->toDateString());
        // Relevantes: los 10 últimos días hábiles de enero
        [$due, $opens] = $calendar->nextDue(['quarterly_month_end'], $today);
        $this->assertSame('2027-01-29', $due->toDateString());
        $this->assertSame('2027-01-18', $opens->toDateString());
        $this->assertSame('2027-01-17', $calendar->nextDue(['monthly_day', 17], $today)[0]->toDateString());
        $this->assertSame('2027-03-31', $calendar->nextDue(['yearly', '03-31'], $today)[0]->toDateString());
        $this->assertNull($calendar->nextDue(['event'], $today)[0]);

        $keys = array_column(RegulatoryCalendar::obligations(), 'key');
        $this->assertContains('reco_cartera', $keys);
        $this->assertContains('pld_relevantes', $keys);
        $this->assertContains('sic_mensual', $keys);
    }

    public function test_the_reco_figures_split_current_and_past_due_portfolio(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 10:00'));
        $this->approvedLoan();
        $this->travelTo(Carbon::parse('2027-01-05 10:00'));
        $officer = $this->userWithRole('Oficial de cumplimiento');

        $this->actingAs($this->userWithRole('Advisor'))->get('/reports/regulatory')->assertForbidden();
        $this->actingAs($officer)->get('/reports/regulatory')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Reports/Regulatory')
            ->where('reco.period', '2026-12')
            ->where('reco.vencida.contracts', 1)
            ->where('reco.vigente.contracts', 0));

        $csv = $this->actingAs($officer)->get('/reports/regulatory/reco/export?period=2026-10')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Cartera vigente (etapas 1 y 2)",1,3000.00', $csv);
        $this->assertStringContainsString('"Cartera vencida (etapa 3)",0,0.00,0.00,0.00', $csv);

        $this->actingAs($officer)->get('/reports/regulatory/reco/export?period=2027-01')->assertStatus(422);
    }
}
