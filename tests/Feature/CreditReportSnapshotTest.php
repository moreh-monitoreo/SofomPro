<?php

namespace Tests\Feature;

use App\Models\CreditReportSnapshot;
use App\Services\CreditReportSnapshots;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class CreditReportSnapshotTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Préstamo aprobado el 21/sep con cuotas de $1,160 el 5 de sep, oct y nov, ninguna pagada
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
    }

    public function test_the_month_end_snapshot_records_balances_delay_and_mop(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        $this->travelTo(Carbon::parse('2026-11-01 09:00'));

        $this->artisan('credit-report:snapshot')->expectsOutputToContain('Foto de cartera de 2026-10: 1 crédito(s).')->assertSuccessful();
        $this->artisan('credit-report:snapshot')->expectsOutputToContain(': 0 crédito(s).')->assertSuccessful();

        $snapshot = CreditReportSnapshot::sole();
        $this->assertSame($loan->id, $snapshot->loan_id);
        $this->assertSame('abierta', $snapshot->account_status);
        $this->assertSame(2, $snapshot->past_due_installments);
        $this->assertSame(56, $snapshot->days_past_due, 'Del 5 de septiembre al 31 de octubre');
        $this->assertSame('03', $snapshot->mop);
        $this->assertGreaterThan(2320, $snapshot->past_due_amount, 'Dos cuotas más moratorios');
        $this->assertEqualsWithDelta($snapshot->past_due_amount + 1160, $snapshot->current_balance, 0.01);
        $this->assertSame('PELA900101ABA', $snapshot->borrower['rfc']);
    }

    public function test_a_paid_off_loan_is_reported_closed_in_its_last_month(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        $loan->forceFill(['paid_at' => '2026-10-15 10:00:00'])->save();
        $loan->payment->details()->update(['status' => 'S']);

        app(CreditReportSnapshots::class)->capture(Carbon::parse('2026-10-01'));
        $snapshot = CreditReportSnapshot::sole();
        $this->assertSame('cerrada', $snapshot->account_status);
        $this->assertSame('01', $snapshot->mop);
        $this->assertSame(0.0, $snapshot->current_balance);
        $this->assertSame('2026-10-15', $snapshot->closed_at->toDateString());

        // El mes siguiente ya no se reporta
        $this->assertSame(0, app(CreditReportSnapshots::class)->capture(Carbon::parse('2026-11-01')));
    }

    public function test_mop_codes_follow_days_past_due(): void
    {
        $this->assertSame('00', CreditReportSnapshot::mopFor(0, false));
        $this->assertSame('01', CreditReportSnapshot::mopFor(0, true));
        $this->assertSame('02', CreditReportSnapshot::mopFor(29, true));
        $this->assertSame('03', CreditReportSnapshot::mopFor(30, true));
        $this->assertSame('05', CreditReportSnapshot::mopFor(119, true));
        $this->assertSame('07', CreditReportSnapshot::mopFor(400, true));
    }

    public function test_managers_download_the_monthly_base(): void
    {
        $this->approvedLoan();
        $this->travelTo(Carbon::parse('2026-11-03 09:00'));

        $this->actingAs($this->userWithRole('Advisor'))->get('/reports/credit-bureau/export?period=2026-10')->assertForbidden();
        $csv = $this->actingAs($this->userWithRole('Gerente'))->get('/reports/credit-bureau/export?period=2026-10')->assertOk()->streamedContent();

        $this->assertStringContainsString('MOP', $csv);
        $this->assertStringContainsString('PELA900101ABA', $csv);
        $this->assertSame(1, CreditReportSnapshot::count(), 'Al descargar un mes cerrado sin foto, la toma');
    }
}
