<?php

namespace App\Services\Cfdi;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Services\AuditLogger;
use App\Services\Expediente;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Facturación de lo que lleva IVA: intereses, moratorios, penalizaciones y la comisión por apertura (el capital no
 * se factura). Propuesta inicial, configurable, mientras el contador confirma el esquema:
 * - Cliente que pidió factura y tiene datos fiscales completos: una factura por cada pago (y una por la comisión
 *   por apertura al desembolsar).
 * - Los demás: una factura global mensual a "público en general" con lo cobrado en el mes.
 * Las facturas nacen "por timbrar"; se timbran con Facturapi cuando hay llave y clave de producto configuradas.
 */
class Invoicing
{
    public const PAYMENT_FORMS = ['EFECTIVO' => '01', 'TRANSFERENCIA' => '03', 'DEPOSITO' => '03', 'STRIPE' => '04', 'SPEI' => '03', 'CHEQUE' => '02', 'OTRO' => '99'];

    public function __construct(private Pac $pac)
    {
    }

    public function hasFiscalData(?Customer $customer): bool
    {
        return $customer && $customer->wants_invoice && filled($customer->rfc) && filled($customer->tax_name)
            && filled($customer->tax_regime) && preg_match('/^\d{5}$/', (string) $customer->tax_zip) && filled($customer->cfdi_use);
    }

    /** Conceptos gravados de un pago, a partir de cómo se aplicó (prelación). */
    public function conceptsOf(LoanPayment $movement): array
    {
        $sum = ['interest' => 0.0, 'iva' => 0.0, 'moratory' => 0.0, 'moratory_iva' => 0.0];
        foreach ($movement->allocations['details'] ?? [] as $row) {
            foreach (array_keys($sum) as $k) {
                $sum[$k] += (float) ($row[$k] ?? 0);
            }
        }
        $penalty = (float) ($movement->allocations['penalty'] ?? 0);
        $penaltyIva = (float) ($movement->allocations['penalty_iva'] ?? 0);

        return array_values(array_filter([
            $this->concept('interest', $sum['interest'], $sum['iva']),
            $this->concept('moratory', $sum['moratory'], $sum['moratory_iva']),
            $this->concept('penalty', $penalty, $penaltyIva),
        ]));
    }

    /** Factura individual del pago, si el cliente la pidió; los demás pagos van a la global del mes. */
    public function onPayment(LoanPayment $movement): ?Invoice
    {
        $movement->loadMissing('loan.customer');
        $customer = $movement->loan?->customer;
        $concepts = $this->conceptsOf($movement);
        if (! $concepts || ! $this->hasFiscalData($customer) || Invoice::where('loan_payment_id', $movement->id)->exists()) {
            return null;
        }

        return $this->create('pago', $concepts, $this->receiver($customer), self::PAYMENT_FORMS[$movement->method] ?? '99', [
            'loan_id' => $movement->loan_id,
            'customer_id' => $customer->id,
            'loan_payment_id' => $movement->id,
        ]);
    }

    /** Comisión por apertura al desembolsar (si el cliente pidió factura). */
    public function onDisbursement(Loan $loan): ?Invoice
    {
        $loan->loadMissing('customer');
        if (! $this->hasFiscalData($loan->customer) || Invoice::where('loan_id', $loan->id)->where('kind', 'apertura')->exists()) {
            return null;
        }
        [$fee, $iva] = $this->openingFee($loan);
        if ($fee <= 0) {
            return null;
        }

        return $this->create('apertura', [$this->concept('opening_fee', $fee, $iva)], $this->receiver($loan->customer),
            self::PAYMENT_FORMS[$loan->disbursement_method] ?? '99', ['loan_id' => $loan->id, 'customer_id' => $loan->customer_id]);
    }

    /** Si el pago se revierte, su factura se cancela (o queda pendiente de cancelar ante el SAT si ya estaba timbrada). */
    public function onRevert(LoanPayment $movement): void
    {
        $invoice = Invoice::where('loan_payment_id', $movement->id)->first();
        if (! $invoice || in_array($invoice->status, ['cancelada', 'cancelacion_pendiente'], true)) {
            return;
        }
        $timbrada = $invoice->status === 'timbrada';
        $invoice->forceFill(['status' => $timbrada ? 'cancelacion_pendiente' : 'cancelada', 'cancelled_at' => $timbrada ? null : now()])->save();
        AuditLogger::record('invoice.cancel_requested', $invoice, $invoice->loan_id, note: 'El pago se revirtió');
    }

    /** Factura global del mes a "público en general" con lo cobrado a clientes sin factura individual. */
    public function buildGlobal(Carbon $period): ?Invoice
    {
        if (! config('promas.cfdi.global_enabled', true)) {
            return null;
        }
        $start = $period->copy()->startOfMonth()->startOfDay();
        $end = $start->copy()->endOfMonth();
        if (Invoice::where('kind', 'global')->whereDate('period', $start)->exists()) {
            return null;
        }

        $individualPayments = Invoice::whereNotNull('loan_payment_id')->pluck('loan_payment_id')->all();
        $totals = ['interest' => [0.0, 0.0], 'moratory' => [0.0, 0.0], 'penalty' => [0.0, 0.0], 'opening_fee' => [0.0, 0.0]];
        $byForm = [];

        LoanPayment::whereNull('reverted_at')->whereBetween('paid_at', [$start, $end])->whereNotIn('id', $individualPayments ?: [0])
            ->each(function (LoanPayment $m) use (&$totals, &$byForm) {
                foreach ($this->conceptsOf($m) as $c) {
                    $totals[$c['key']][0] += $c['amount'];
                    $totals[$c['key']][1] += $c['iva'];
                    $form = self::PAYMENT_FORMS[$m->method] ?? '03';
                    $byForm[$form] = ($byForm[$form] ?? 0) + $c['amount'];
                }
            });

        $withOpeningInvoice = Invoice::where('kind', 'apertura')->pluck('loan_id')->all();
        Loan::whereNotNull('disbursed_at')->whereBetween('disbursed_at', [$start, $end])->whereNotIn('id', $withOpeningInvoice ?: [0])
            ->each(function (Loan $loan) use (&$totals, &$byForm) {
                [$fee, $iva] = $this->openingFee($loan);
                $totals['opening_fee'][0] += $fee;
                $totals['opening_fee'][1] += $iva;
                $form = self::PAYMENT_FORMS[$loan->disbursement_method] ?? '03';
                $byForm[$form] = ($byForm[$form] ?? 0) + $fee;
            });

        // Con pago en una sola exhibición (PUE) el SAT no acepta "99 Por definir": se usa la forma predominante del mes
        arsort($byForm);
        $globalForm = array_key_first(array_diff_key($byForm, ['99' => 0])) ?? '03';

        $concepts = array_values(array_filter(array_map(fn ($key) => $this->concept($key, $totals[$key][0], $totals[$key][1]), array_keys($totals))));
        if (! $concepts) {
            return null;
        }

        return $this->create('global', $concepts, [
            'rfc' => 'XAXX010101000', 'name' => 'PUBLICO EN GENERAL', 'regime' => '616',
            'zip' => config('promas.cfdi.issuer_zip'), 'use' => 'S01',
        ], $globalForm, ['period' => $start->toDateString()]);
    }

    /** Timbra las facturas por timbrar y cancela las pendientes. No hace nada si el PAC no está configurado. */
    public function process(int $limit = 50): array
    {
        $result = ['stamped' => 0, 'failed' => 0, 'cancelled' => 0, 'skipped' => ! $this->ready()];
        if ($result['skipped']) {
            return $result;
        }

        foreach (Invoice::whereIn('status', ['por_timbrar', 'error'])->where('attempts', '<', 5)->orderBy('id')->limit($limit)->get() as $invoice) {
            $this->stamp($invoice) ? $result['stamped']++ : $result['failed']++;
        }
        foreach (Invoice::where('status', 'cancelacion_pendiente')->whereNotNull('uuid')->limit($limit)->get() as $invoice) {
            try {
                $this->pac->cancel($invoice);
                $invoice->forceFill(['status' => 'cancelada', 'cancelled_at' => now(), 'error' => null])->save();
                AuditLogger::record('invoice.cancelled', $invoice, $invoice->loan_id, after: ['uuid' => $invoice->uuid]);
                $result['cancelled']++;
            } catch (\Throwable $e) {
                $invoice->forceFill(['error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            }
        }

        return $result;
    }

    /** ¿Está todo lo necesario para timbrar con el PAC configurado? */
    public function ready(): bool
    {
        return $this->pac->configured();
    }

    /** @return list<string> lo que falta configurar para timbrar */
    public function missing(): array
    {
        return $this->pac->missing();
    }

    public function pacName(): string
    {
        return $this->pac instanceof FacturaCenterPac ? 'FacturaCenter' : 'Facturapi';
    }

    public function stamp(Invoice $invoice): bool
    {
        $invoice->increment('attempts');
        try {
            $stamped = $this->pac->stamp($invoice);
            $values = ['status' => 'timbrada', 'pac_id' => $stamped['pac_id'], 'uuid' => $stamped['uuid'], 'stamped_at' => now(), 'error' => null];

            // XML y PDF al expediente del crédito (o a la carpeta de facturas globales)
            $folder = $invoice->loan_id ? "loans/{$invoice->loan_id}/cfdi" : 'cfdi/global';
            $name = $stamped['uuid'] ?: ($stamped['pac_id'] ?: 'factura-'.$invoice->id);
            $disk = app(Expediente::class)->disk();
            if ($stamped['xml']) {
                $disk->put("{$folder}/{$name}.xml", $stamped['xml']);
                $values['xml_path'] = "{$folder}/{$name}.xml";
            }
            $pdf = $stamped['pdf'];
            if (! $pdf && $stamped['xml']) {
                try {
                    $pdf = app(CfdiPdf::class)->render($invoice, $stamped['xml']);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            if ($pdf) {
                $disk->put("{$folder}/{$name}.pdf", $pdf);
                $values['pdf_path'] = "{$folder}/{$name}.pdf";
            }

            $invoice->forceFill($values)->save();
            AuditLogger::record('invoice.stamped', $invoice, $invoice->loan_id, after: ['uuid' => $invoice->uuid, 'total' => $invoice->total, 'pac' => $this->pacName()]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            $invoice->forceFill(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            return false;
        }
    }

    private function create(string $kind, array $concepts, array $receiver, string $paymentForm, array $extra): Invoice
    {
        $subtotal = round(array_sum(array_column($concepts, 'amount')), 2);
        $iva = round(array_sum(array_column($concepts, 'iva')), 2);

        return DB::transaction(function () use ($kind, $concepts, $receiver, $paymentForm, $extra, $subtotal, $iva) {
            $invoice = Invoice::create($extra + [
                'kind' => $kind,
                'payment_form' => $paymentForm,
                'receiver' => $receiver,
                'concepts' => $concepts,
                'subtotal' => $subtotal,
                'iva' => $iva,
                'total' => round($subtotal + $iva, 2),
                'status' => 'por_timbrar',
            ]);
            AuditLogger::record('invoice.created', $invoice, $invoice->loan_id, after: ['kind' => $kind, 'total' => $invoice->total]);

            return $invoice;
        });
    }

    private function receiver(Customer $customer): array
    {
        return [
            'rfc' => strtoupper($customer->rfc),
            'name' => mb_strtoupper($customer->tax_name),
            'regime' => $customer->tax_regime,
            'zip' => $customer->tax_zip,
            'use' => $customer->cfdi_use,
            'email' => $customer->email,
        ];
    }

    private function concept(string $key, float $amount, float $iva): ?array
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        return ['key' => $key, 'description' => \App\Models\Invoice::CONCEPTS[$key], 'amount' => $amount, 'iva' => round($iva, 2)];
    }

    /** @return array{0: float, 1: float} comisión por apertura sin IVA y su IVA */
    private function openingFee(Loan $loan): array
    {
        $product = $loan->product();
        $fee = round((float) $loan->amount * $product->opening_fee / 100, 2);

        return [$fee, round($fee * $product->iva / 100, 2)];
    }
}
