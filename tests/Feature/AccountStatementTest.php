<?php

namespace Tests\Feature;

use App\Mail\AccountStatementMail;
use App\Models\AccountStatement;
use App\Services\PaymentRegistrar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class AccountStatementTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    /** Préstamo aprobado el 1/sep con cuotas el 5 de sep, oct y nov; un pago de $1,500 el 10 de octubre. */
    private function loanWithOctoberPayment(): array
    {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-10-01 10:00'));
        $built = $this->approvedLoan();

        $this->travelTo(Carbon::parse('2026-10-10 12:00'));
        app(PaymentRegistrar::class)->apply($built['loan'], 1500, 'EFECTIVO');

        $this->travelTo(Carbon::parse('2026-11-02 09:00'));

        return $built;
    }

    public function test_the_monthly_statement_is_generated_kept_and_sent_once(): void
    {
        ['loan' => $loan, 'owner' => $owner] = $this->loanWithOctoberPayment();

        $this->artisan('loans:statements')->expectsOutputToContain('Estados de cuenta de 2026-10: 1 generados')->assertSuccessful();
        $this->artisan('loans:statements')->expectsOutputToContain('0 generados')->assertSuccessful();

        $statement = AccountStatement::sole();
        $this->assertSame('2026-10-01', $statement->period_start->toDateString());
        $this->assertSame(1500.0, (float) $statement->totals['paid_total']);
        $this->assertSame(3000.0, (float) $statement->totals['principal_start']);
        $this->assertEqualsWithDelta(3000 - $statement->totals['paid_principal'], $statement->totals['principal_end'], 0.01);
        $this->assertNotNull($statement->sent_at);

        $document = $statement->documentation;
        $this->assertSame('Estado de cuenta', $document->type);
        $this->assertNotNull($document->sha256);
        $this->assertStringStartsWith('%PDF', Storage::disk(config('filesystems.documents'))->get($document->path));

        Mail::assertSent(AccountStatementMail::class, fn ($mail) => $mail->hasTo($owner->email) && count($mail->attachments()) === 1);
        Mail::assertSent(AccountStatementMail::class, 1);
        $this->assertSame($loan->id, $statement->loan_id);
    }

    public function test_only_the_owner_or_the_team_can_download_a_statement(): void
    {
        ['owner' => $owner] = $this->loanWithOctoberPayment();
        $this->artisan('loans:statements')->assertSuccessful();
        $statement = AccountStatement::sole();

        $this->actingAs($owner)->get("/statements/{$statement->id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->userWithRole('Advisor'))->get("/statements/{$statement->id}")->assertOk();
        $this->actingAs($this->userWithRole('Customer'))->get("/statements/{$statement->id}")->assertForbidden();

        $this->actingAs($owner)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('loans.0.statements.0.label', 'Octubre 2026'));
    }

    public function test_loans_paid_off_before_the_period_get_no_statement(): void
    {
        ['loan' => $loan] = $this->loanWithOctoberPayment();
        $loan->forceFill(['paid_at' => '2026-09-20 10:00:00'])->save();

        $this->artisan('loans:statements')->assertSuccessful();

        $this->assertSame(0, AccountStatement::count());
    }

    public function test_the_statement_lists_the_payment_breakdown_and_une_data(): void
    {
        config(['promas.une.phone' => '667 123 4567', 'promas.une.titular' => 'Lic. Ana Torres']);
        ['loan' => $loan] = $this->loanWithOctoberPayment();

        $data = app(\App\Services\AccountStatements::class)->build($loan, Carbon::parse('2026-10-01'));
        $html = view('pdf.account-statement', $data)->render();

        $this->assertCount(1, $data['movements']);
        $this->assertSame('Octubre 2026', $data['periodLabel']);
        $this->assertStringContainsString('Lic. Ana Torres', $html);
        $this->assertStringContainsString('667 123 4567', $html);
        $this->assertStringContainsString('CONDUSEF', $html);
        $this->assertStringContainsString('CAT', $html);
    }
}
