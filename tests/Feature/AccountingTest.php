<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Loan;
use App\Services\Accounting\ContpaqExport;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\JournalBuilder;
use App\Services\PaymentRegistrar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLoans;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    use BuildsLoans, RefreshDatabase;

    private Loan $loan;

    private $details;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-21 10:00'));
        ['loan' => $this->loan, 'details' => $this->details] = $this->approvedLoan();
        // Comisión de apertura de 3 % (90) más IVA (14.40) descontada del desembolso
        $this->loan->forceFill(['disbursed_at' => Carbon::parse('2026-09-21 12:00'), 'disbursed_amount' => 2895.60])->save();
    }

    private function entries(string $month): \Illuminate\Support\Collection
    {
        return app(JournalBuilder::class)->forMonth(Carbon::createFromFormat('!Y-m', $month));
    }

    private function lines(array $entry): array
    {
        return collect($entry['lines'])->groupBy('account')
            ->map(fn ($l) => round($l->sum('debit') - $l->sum('credit'), 2))->all();
    }

    public function test_the_disbursement_and_month_end_entries_of_september(): void
    {
        $entries = $this->entries('2026-09')->keyBy('source');

        $this->assertEqualsCanonicalizing(['desembolso', 'devengo', 'comision', 'reserva'], $entries->keys()->all(), 'Sin traspasos: al 30 de septiembre estaba en etapa 1');
        $this->assertSame('egreso', $entries['desembolso']['type']);
        $this->assertSame(['1301' => 3000.0, '1102' => -2895.6, '2301' => -90.0, '2101' => -14.4], $this->lines($entries['desembolso']));
        $this->assertSame(['1304' => 160.0, '4101' => -160.0], $this->lines($entries['devengo']), 'Interés de la cuota del 5 de septiembre');
        $this->assertSame(['2301' => 30.0, '4201' => -30.0], $this->lines($entries['comision']), 'Un tercio de la comisión por cuota');
        $this->assertGreaterThan(0, $this->lines($entries['reserva'])['5101']);

        foreach ($entries as $entry) {
            $this->assertEquals($entry['debit'], $entry['credit'], "La póliza de {$entry['source']} cuadra");
        }
    }

    public function test_a_payment_is_split_by_how_it_was_applied_and_october_moves_the_loan_to_stage_2(): void
    {
        app(PaymentRegistrar::class)->markPaid($this->details[0]->fresh(), 'TRANSFERENCIA', 'SPEI-1', null, Carbon::parse('2026-10-10 12:00'));
        $this->travelTo(Carbon::parse('2026-11-02 09:00'));

        $entries = $this->entries('2026-10')->groupBy('source');
        $collection = $this->lines($entries['cobro'][0]);
        $this->assertSame('ingreso', $entries['cobro'][0]['type']);
        $this->assertEquals(-1000.0, $collection['1301']);
        $this->assertEquals(-160.0, $collection['1304'], 'El interés de septiembre ya estaba devengado');
        $this->assertGreaterThan(0, -($collection['4102'] ?? 0), 'Pagó moratorios');
        $this->assertEqualsWithDelta(0, array_sum($collection), 0.001);

        // Al 31 de octubre debía la cuota del 5 de octubre (26 días): etapa 1, sin traspaso
        $this->assertArrayNotHasKey('traspaso', $entries->all());

        // En noviembre ya no paga: al 30 de noviembre lleva 56 días y pasa a etapa 2
        $this->travelTo(Carbon::parse('2026-12-02 09:00'));
        $transfer = $this->entries('2026-11')->firstWhere('source', 'traspaso');
        $this->assertSame(['1302' => 2000.0, '1301' => -2000.0], $this->lines($transfer));
    }

    public function test_a_reverted_payment_reverses_its_entry(): void
    {
        $registrar = app(PaymentRegistrar::class);
        $registrar->markPaid($this->details[0]->fresh(), 'EFECTIVO', null, null, Carbon::parse('2026-10-10 12:00'));
        $this->travelTo(Carbon::parse('2026-10-15 12:00'));
        $registrar->revert($this->loan->movements()->sole(), null);

        $entries = $this->entries('2026-10');
        $collection = $this->lines($entries->firstWhere('source', 'cobro'));
        $reversal = $this->lines($entries->firstWhere('source', 'reverso'));

        $this->assertGreaterThan(0, $collection['1101'], 'Cobro en efectivo a caja');
        foreach ($collection as $account => $amount) {
            $this->assertEquals(-$amount, $reversal[$account]);
        }
    }

    public function test_the_trial_balance_and_statements_add_up(): void
    {
        app(PaymentRegistrar::class)->markPaid($this->details[0]->fresh(), 'TRANSFERENCIA', 'SPEI-1', null, Carbon::parse('2026-10-10 12:00'));
        JournalEntry::create(['date' => '2026-09-01', 'type' => 'diario', 'concept' => 'Aportación de capital'])
            ->lines()->createMany([['account' => '1102', 'debit' => 50000], ['account' => '3101', 'credit' => 50000]]);
        $this->travelTo(Carbon::parse('2026-11-02 09:00'));

        $statements = app(FinancialStatements::class);
        $balance = $statements->trialBalance(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-01'));
        $this->assertEquals($balance['totals']['debit'], $balance['totals']['credit']);
        $this->assertEquals($balance['totals']['closing_debit'], $balance['totals']['closing_credit']);
        $bank = collect($balance['rows'])->firstWhere('code', '1102');
        $this->assertEqualsWithDelta(50000 - 2895.60, $bank['opening'], 0.001, 'Saldo inicial de octubre: aportación menos desembolso');

        $s = $statements->build(Carbon::parse('2026-10-01'));
        $this->assertEquals(0.0, $s['balance_sheet']['difference'], 'Activo = pasivo + capital');
        $income = collect($s['income_statement']['year']['income'])->keyBy('line');
        $this->assertGreaterThanOrEqual(320.0, $income['Ingresos por intereses']['amount'], 'Devengo de septiembre y octubre más moratorios');
        $this->assertEquals(60.0, $income['Comisiones y tarifas cobradas']['amount']);
    }

    public function test_the_contpaq_file_uses_fixed_columns(): void
    {
        $txt = app(ContpaqExport::class)->txt($this->entries('2026-09'));
        $lines = preg_split('/\r\n/', trim($txt));

        $this->assertStringStartsWith('P  20260921    2', $lines[0], 'Póliza de egreso del desembolso');
        $this->assertSame(' 1', substr($lines[0], 24, 2));
        $this->assertSame('Desembolsos del 21/09/2026', trim(substr($lines[0], 40, 100)));

        $first = $lines[1];
        $this->assertSame('M1 ', substr($first, 0, 3));
        $this->assertSame('1301', trim(substr($first, 3, 31)));
        $this->assertSame('PRM-'.str_pad((string) $this->loan->id, 6, '0', STR_PAD_LEFT), trim(substr($first, 34, 31)));
        $this->assertSame('0', $first[65], 'Cargo');
        $this->assertSame('3000.00', trim(substr($first, 67, 21)));
        $this->assertSame('0.0', substr($first, 99, 3));
        $this->assertSame('1', $lines[2][65], 'Abono');
        $this->assertStringContainsString('Desembolso', $txt);
    }

    public function test_managers_capture_balanced_manual_entries_and_download_the_files(): void
    {
        $manager = $this->userWithRole('Gerente');
        $this->actingAs($this->userWithRole('Advisor'))->get('/reports/accounting')->assertForbidden();

        $this->actingAs($manager)->post('/reports/accounting/entries', [
            'date' => '2026-10-05', 'type' => 'egreso', 'concept' => 'Renta de oficina',
            'lines' => [['account' => '5301', 'debit' => 8000], ['account' => '1102', 'credit' => 7000]],
        ])->assertSessionHasErrors('lines');
        $this->actingAs($manager)->post('/reports/accounting/entries', [
            'date' => '2026-10-05', 'type' => 'egreso', 'concept' => 'Renta de oficina',
            'lines' => [['account' => '9999', 'debit' => 8000], ['account' => '1102', 'credit' => 8000]],
        ])->assertSessionHasErrors('lines.0.account');
        $this->actingAs($manager)->post('/reports/accounting/entries', [
            'date' => '2026-10-05', 'type' => 'egreso', 'concept' => 'Renta de oficina',
            'lines' => [['account' => '5301', 'debit' => 8000, 'reference' => 'F-12'], ['account' => '1102', 'credit' => 8000]],
        ])->assertSessionHasNoErrors();

        $manual = $this->entries('2026-10')->firstWhere('source', 'manual');
        $this->assertSame('Renta de oficina', $manual['concept']);
        $this->assertSame(['5301' => 8000.0, '1102' => -8000.0], $this->lines($manual));

        $this->actingAs($manager)->get('/reports/accounting?month=2026-09')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Accounting')->where('statements.balance_sheet.difference', 0));
        $txt = $this->actingAs($manager)->get('/reports/accounting/contpaq?month=2026-10')->assertOk()->getContent();
        $this->assertStringContainsString('Renta de oficina', $txt);
        $csv = $this->actingAs($manager)->get('/reports/accounting/entries/export?month=2026-09')->assertOk()->streamedContent();
        $this->assertStringContainsString('CATÁLOGO DE CUENTAS PROVISIONAL', $csv);
        $this->actingAs($manager)->get('/reports/accounting/trial-balance/export?month=2026-09')->assertOk();
        $this->actingAs($manager)->get('/reports/accounting/statements/export?month=2026-09')->assertOk();

        $this->actingAs($manager)->delete('/reports/accounting/entries/'.JournalEntry::sole()->id)->assertSessionHasNoErrors();
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_chart_of_accounts_is_edited_and_every_concept_needs_an_account(): void
    {
        $manager = $this->userWithRole('Gerente');
        $settings = \App\Services\Accounting\AccountingSettings::defaults();
        $settings['accounts'][1]['code'] = '102-001';
        $this->actingAs($manager)->put('/reports/settings/accounting', $settings)->assertSessionHasErrors('map.bank');

        $settings['map']['bank'] = '102-001';
        $this->actingAs($manager)->put('/reports/settings/accounting', $settings)->assertSessionHasNoErrors();
        $this->assertSame('102-001', app(\App\Services\Accounting\AccountingSettings::class)->account('bank'));
        $this->assertSame(['1301' => 3000.0, '102-001' => -2895.6, '2301' => -90.0, '2101' => -14.4],
            $this->lines(app(JournalBuilder::class)->forMonth(Carbon::parse('2026-09-01'))->firstWhere('source', 'desembolso')));
    }
}
