<?php

namespace App\Services\Pld;

use App\Models\PldAlert;
use App\Models\PldQuarterlyFiling;
use App\Services\AuditLogger;
use App\Support\BusinessDays;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Reporte trimestral de operaciones relevantes: todas las alertas "relevante" (pagos y entregas en efectivo desde el
 * umbral) cuya operación cae en el trimestre, salvo las que el oficial descartó como error. Se arma el archivo con
 * los datos del cliente y la operación (insumo para capturar en el SITI mientras no haya layout oficial) y se registra
 * la presentación con su acuse. El plazo es N días hábiles después del cierre (PldSettings).
 */
class PldQuarterlyReport
{
    public function __construct(private PldSettings $settings) {}

    /** @return array{0: Carbon, 1: Carbon} */
    public static function range(string $period): array
    {
        if (! preg_match('/^(\d{4})-T([1-4])$/', $period, $m)) {
            throw new InvalidArgumentException('El periodo debe tener la forma AAAA-T1 a AAAA-T4.');
        }
        $start = Carbon::create((int) $m[1], ((int) $m[2] - 1) * 3 + 1, 1)->startOfDay();

        return [$start, $start->copy()->lastOfQuarter()->endOfDay()];
    }

    public static function periodOf(Carbon $date): string
    {
        return $date->year.'-T'.$date->quarter;
    }

    /** El último trimestre ya cerrado. */
    public static function lastClosed(?Carbon $on = null): string
    {
        return self::periodOf(($on ?? now())->copy()->firstOfQuarter()->subDay());
    }

    public function dueAt(string $period): Carbon
    {
        return BusinessDays::add(self::range($period)[1], (int) $this->settings->get('relevant_report_business_days'))->endOfDay();
    }

    /** Fecha de la operación: la del pago, o la de la entrega del crédito. */
    public static function operationDate(PldAlert $alert): Carbon
    {
        return Carbon::parse($alert->payment?->paid_at ?? ($alert->loan_payment_id ? null : $alert->loan?->disbursed_at) ?? $alert->created_at);
    }

    /** @return Collection<int, PldAlert> */
    public function operations(string $period): Collection
    {
        [$start, $end] = self::range($period);

        // Un pago se puede registrar días después con su fecha real: se busca con holgura y se filtra por la operación
        return PldAlert::with('customer.addresses', 'loan:id,folio,disbursed_at,disbursement_method,disbursement_reference', 'payment')
            ->where('type', 'relevante')->where('status', '!=', 'no_reportar')
            ->whereBetween('created_at', [$start->copy()->subMonth(), $end->copy()->addMonths(2)])
            ->get()
            ->filter(fn (PldAlert $a) => self::operationDate($a)->between($start, $end))
            ->sortBy(fn (PldAlert $a) => self::operationDate($a)->timestamp)
            ->values();
    }

    public function summary(string $period): array
    {
        $operations = $this->operations($period);
        $filing = PldQuarterlyFiling::where('period', $period)->first();

        return [
            'period' => $period,
            'operations' => $operations->count(),
            'total' => round((float) $operations->sum('amount'), 2),
            'due_at' => $this->dueAt($period)->toIso8601String(),
            'overdue' => ! $filing && $this->dueAt($period)->isPast(),
            'filing' => $filing ? [
                'filed_at' => $filing->filed_at->toDateString(),
                'folio' => $filing->folio,
                'operations' => $filing->operations,
                'has_receipt' => (bool) $filing->receipt_path,
                'on_time' => $filing->filed_at->lte($filing->due_at),
            ] : null,
        ];
    }

    /** Renglones del archivo: uno por operación. */
    public function rows(string $period): array
    {
        return $this->operations($period)->map(function (PldAlert $a) {
            $c = $a->customer;
            $address = $c?->addresses->sortByDesc('id')->first();
            $isPayment = (bool) $a->loan_payment_id;

            return [
                'fecha_operacion' => self::operationDate($a)->format('Y-m-d'),
                'tipo_operacion' => $isPayment ? 'Pago de crédito' : 'Entrega del crédito',
                'instrumento' => 'Efectivo',
                'monto' => number_format((float) $a->amount, 2, '.', ''),
                'moneda' => 'MXN',
                'credito' => $a->loan ? ($a->loan->folio ?: sprintf('PRM-%06d', $a->loan->id)) : '',
                'referencia' => $isPayment ? (string) $a->payment?->reference : (string) $a->loan?->disbursement_reference,
                'nombre' => (string) $c?->name.($c?->second_name ? " {$c->second_name}" : ''),
                'apellido_paterno' => (string) $c?->last_name,
                'apellido_materno' => (string) $c?->maiden_name,
                'rfc' => (string) $c?->rfc,
                'curp' => (string) $c?->curp,
                'fecha_nacimiento' => $c?->birthday ? Carbon::parse($c->birthday)->format('Y-m-d') : '',
                'domicilio' => $address ? trim("{$address->street} {$address->outdoor_number}".($address->interior_number ? " int. {$address->interior_number}" : '').", {$address->suburb}") : '',
                'municipio' => (string) $address?->municipality,
                'estado' => (string) ($address?->state ?? $c?->state),
                'codigo_postal' => (string) $address?->postal_code,
                'alerta' => $a->id,
            ];
        })->all();
    }

    public function file(string $period, Carbon $filedAt, string $folio, ?string $receiptPath, int $userId): PldQuarterlyFiling
    {
        $operations = $this->operations($period);
        $filing = PldQuarterlyFiling::create([
            'period' => $period,
            'operations' => $operations->count(),
            'total_amount' => round((float) $operations->sum('amount'), 2),
            'due_at' => $this->dueAt($period),
            'filed_at' => $filedAt,
            'folio' => $folio,
            'receipt_path' => $receiptPath,
            'filed_by' => $userId,
        ]);

        // Cada operación incluida queda como reportada con el folio del acuse trimestral
        foreach ($operations->whereNull('reported_at') as $alert) {
            $alert->forceFill([
                'status' => 'reportar',
                'resolved_at' => $alert->resolved_at ?? $filedAt,
                'resolved_by' => $alert->resolved_by ?? $userId,
                'resolution_note' => $alert->resolution_note ?? "Incluida en el reporte trimestral de relevantes {$period}.",
                'report_due_at' => $filing->due_at,
                'reported_at' => $filedAt,
                'report_folio' => $folio,
                'reported_by' => $userId,
            ])->save();
        }

        AuditLogger::record('pld.quarterly_filed', $filing, null, after: [
            'period' => $period, 'operations' => $filing->operations, 'total' => $filing->total_amount,
            'folio' => $folio, 'on_time' => $filedAt->lte($filing->due_at),
        ]);

        return $filing;
    }

    /** Si el último trimestre cerrado sigue sin presentarse y vence pronto (o ya venció), para el aviso diario. */
    public function pendingFiling(int $businessDays = 5): ?array
    {
        $period = self::lastClosed();
        if (PldQuarterlyFiling::where('period', $period)->exists()) {
            return null;
        }
        $due = $this->dueAt($period);
        if ($due->gt(BusinessDays::add(now(), $businessDays)->endOfDay())) {
            return null;
        }

        return ['period' => $period, 'due_at' => $due, 'operations' => $this->operations($period)->count()];
    }
}
