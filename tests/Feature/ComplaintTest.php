<?php

namespace Tests\Feature;

use App\Mail\ComplaintsDue;
use App\Mail\PaymentReminder;
use App\Models\Complaint;
use App\Support\BusinessDays;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class ComplaintTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-21 12:00'));
    }

    public function test_business_days_skip_weekends_and_official_holidays(): void
    {
        $this->assertContains('2026-02-02', BusinessDays::holidays(2026));
        $this->assertContains('2026-03-16', BusinessDays::holidays(2026));
        $this->assertContains('2026-11-16', BusinessDays::holidays(2026));
        $this->assertContains('2030-10-01', BusinessDays::holidays(2030));
        $this->assertNotContains('2026-10-01', BusinessDays::holidays(2026));

        // Viernes 18/dic + 5 hábiles: 21, 22, 23, 24 y (25 es feriado) 28
        $this->assertSame('2026-12-28', BusinessDays::add(Carbon::parse('2026-12-18'), 5)->toDateString());
        $this->assertSame(5, BusinessDays::between(Carbon::parse('2026-12-18'), Carbon::parse('2026-12-28')));
        $this->assertSame(-5, BusinessDays::between(Carbon::parse('2026-12-28'), Carbon::parse('2026-12-18')));
    }

    public function test_a_customer_files_a_complaint_from_their_account(): void
    {
        ['loan' => $loan, 'owner' => $owner] = $this->approvedLoan();
        ['loan' => $other] = $this->approvedLoan();

        $this->actingAs($owner)->postJson('/my/complaints', ['type' => 'aclaracion', 'loan_id' => $other->id, 'description' => 'No reconozco un cargo de moratorios'])
            ->assertStatus(422)->assertJsonValidationErrors('loan_id');

        $this->actingAs($owner)->postJson('/my/complaints', ['type' => 'aclaracion', 'loan_id' => $loan->id, 'description' => 'No reconozco un cargo de moratorios', 'amount_claimed' => 72.21])
            ->assertOk()->assertJsonPath('data.folio', 'UNE-2026-00001');

        $complaint = Complaint::sole();
        $this->assertSame('portal', $complaint->channel);
        $this->assertSame($loan->customer_id, $complaint->customer_id);
        $this->assertSame(BusinessDays::add(now(), 30)->toDateString(), $complaint->due_at->toDateString());
        $this->assertDatabaseHas('audit_logs', ['action' => 'complaint.created', 'loan_id' => $loan->id]);

        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn ($page) => $page->where('complaints.0.folio', 'UNE-2026-00001'));
    }

    public function test_an_open_clarification_stops_collection_and_reminders(): void
    {
        Mail::fake();
        ['loan' => $loan, 'details' => $details] = $this->approvedLoan();
        $advisor = $this->userWithRole('Advisor');

        $this->actingAs($advisor)->postJson('/complaints', ['loan_id' => $loan->id, 'type' => 'aclaracion', 'channel' => 'telefono', 'description' => 'Dice que ya pagó la cuota 1'])
            ->assertOk()->assertJsonPath('data.folio', 'UNE-2026-00001');

        $this->actingAs($advisor)->postJson("/loans/{$loan->id}/collection", ['channel' => 'llamada', 'outcome' => 'no_contesta'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'El cliente tiene una aclaración abierta en la UNE: no se hace cobranza hasta que se responda.']);

        // El recordatorio de la cuota de noviembre no sale mientras la aclaración siga abierta
        $details[0]->update(['status' => 'S']);
        $details[1]->update(['status' => 'S']);
        $this->travelTo(Carbon::parse('2026-11-02 09:00'));
        $this->artisan('loans:payment-reminders')->assertSuccessful();
        Mail::assertNotSent(PaymentReminder::class);

        $this->actingAs($advisor)->get('/portfolio/overdue')->assertOk();
    }

    public function test_only_managers_or_compliance_respond_and_only_once(): void
    {
        ['loan' => $loan] = $this->approvedLoan();
        $complaint = $this->actingAs($this->userWithRole('Advisor'))
            ->postJson('/complaints', ['loan_id' => $loan->id, 'type' => 'reclamacion', 'channel' => 'correo', 'description' => 'Cobro duplicado'])
            ->json('data');
        $answer = ['resolution' => 'favorable', 'response' => 'Se confirmó el cobro duplicado y se abona.', 'amount_refunded' => 1160];

        $this->actingAs($this->userWithRole('Advisor'))->postJson("/complaints/{$complaint['id']}/respond", $answer)->assertForbidden();
        $this->actingAs($this->userWithRole('Oficial de cumplimiento'))->postJson("/complaints/{$complaint['id']}/respond", $answer)->assertOk();
        $this->actingAs($this->userWithRole('Gerente'))->postJson("/complaints/{$complaint['id']}/respond", $answer)->assertStatus(409);

        $fresh = Complaint::find($complaint['id']);
        $this->assertSame('respondida', $fresh->status);
        $this->assertSame(1160.0, $fresh->amount_refunded);
        $this->assertFalse($loan->fresh()->hasOpenClarification());
        $this->assertDatabaseHas('audit_logs', ['action' => 'complaint.responded']);
    }

    public function test_the_une_is_alerted_before_the_deadline(): void
    {
        Mail::fake();
        config(['promas.une.email' => 'une@example.com']);
        $this->actingAs($this->userWithRole('Advisor'))
            ->postJson('/complaints', ['name' => 'Pedro Ruiz', 'phone' => '6671234567', 'type' => 'consulta', 'channel' => 'telefono', 'description' => 'Pregunta por la tasa'])
            ->assertOk();

        $this->artisan('complaints:alerts')->expectsOutputToContain('No hay quejas próximas')->assertSuccessful();

        $this->travelTo(BusinessDays::add(now(), 26));
        $this->artisan('complaints:alerts')->assertSuccessful();
        Mail::assertSent(ComplaintsDue::class, fn ($mail) => $mail->hasTo('une@example.com') && $mail->complaints->count() === 1);
    }

    public function test_the_quarterly_report_lists_the_complaints(): void
    {
        $this->actingAs($this->userWithRole('Advisor'))
            ->postJson('/complaints', ['name' => 'Pedro Ruiz', 'type' => 'consulta', 'channel' => 'telefono', 'description' => 'Pregunta por la tasa'])
            ->assertOk();

        $this->actingAs($this->userWithRole('Advisor'))->get('/complaints/export?year=2026&quarter=4')->assertForbidden();
        $csv = $this->actingAs($this->userWithRole('Gerente'))->get('/complaints/export?year=2026&quarter=4')->assertOk()->streamedContent();

        $this->assertStringContainsString('UNE-2026-00001', $csv);
        $this->assertStringContainsString('Pedro Ruiz', $csv);

        $this->actingAs($this->userWithRole('Advisor'))->get('/complaints')
            ->assertOk()->assertInertia(fn ($page) => $page->component('Complaints/Index')->has('complaints', 1)->where('counts.open', 1));
    }
}
