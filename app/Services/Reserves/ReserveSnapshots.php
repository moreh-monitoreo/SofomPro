<?php

namespace App\Services\Reserves;

use App\Models\Loan;
use App\Models\ReserveSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Guarda la reserva de cada crédito al cierre de mes con los parámetros de ese momento. Corre con las tareas diarias
 * y solo genera las que faltan; una foto tomada no se recalcula aunque los parámetros cambien después.
 */
class ReserveSnapshots
{
    public function __construct(private ReserveCalculator $calculator) {}

    public function capture(Carbon $period): int
    {
        $start = $period->copy()->startOfMonth()->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();
        $settings = $this->calculator->settings();
        $method = $settings->all()['method'];
        $validated = $settings->isValidated();
        $hash = $settings->hash();
        $taken = 0;
        $existing = ReserveSnapshot::whereDate('period', $start)->pluck('loan_id')->flip();

        $this->calculator->activeLoans($end)
            ->reject(fn (Loan $loan) => $existing->has($loan->id))
            ->each(function (Loan $loan) use ($start, $end, $method, $validated, $hash, &$taken) {
                $row = $this->calculator->forLoan($loan, $end);
                ReserveSnapshot::create([
                    'period' => $start->toDateString(),
                    'loan_id' => $loan->id,
                    'stage' => $row['stage'],
                    'bucket' => $row['bucket'],
                    'days_overdue' => $row['days_overdue'],
                    'principal_balance' => $row['principal_balance'],
                    'interest_balance' => $row['interest_balance'],
                    'base_balance' => $row['base_balance'],
                    'rate' => $row['rate'],
                    'reserve' => $row['reserve'],
                    'pi' => $row['pi'],
                    'sp' => $row['sp'],
                    'variables' => $row['variables'],
                    'method' => $method,
                    'params_validated' => $validated,
                    'params_hash' => $hash,
                    'created_at' => now(),
                ]);
                $taken++;
            });

        return $taken;
    }

    /** Renglones de una foto con el mismo formato que el cálculo en vivo. */
    public function rows(Carbon $period): Collection
    {
        $labels = $this->calculator->settings()->labels();

        return ReserveSnapshot::with('loan.customer')
            ->whereDate('period', $period->copy()->startOfMonth())
            ->orderByDesc('days_overdue')->orderBy('loan_id')
            ->get()
            ->map(fn (ReserveSnapshot $s) => [
                'loan_id' => $s->loan_id,
                'folio' => $s->loan?->folio ?: sprintf('PRM-%06d', $s->loan_id),
                'customer' => $s->loan?->customer?->full_name,
                'type' => $s->loan?->type ?: 'NORMAL',
                'days_overdue' => $s->days_overdue,
                'bucket' => $s->bucket,
                'bucket_label' => $labels[$s->bucket] ?? $s->bucket,
                'stage' => $s->stage,
                'principal_balance' => $s->principal_balance,
                'interest_balance' => $s->interest_balance,
                'base_balance' => $s->base_balance,
                'rate' => $s->rate,
                'reserve' => $s->reserve,
                'pi' => $s->pi,
                'sp' => $s->sp,
                'group' => null,
                'variables' => $s->variables,
            ]);
    }

    /** Total reservado en el último mes con foto, para comparar contra hoy. */
    public function latestTotal(): ?array
    {
        $period = ReserveSnapshot::max('period');
        if (! $period) {
            return null;
        }
        $period = Carbon::parse($period);

        return [
            'period' => $period->format('Y-m'),
            'label' => $period->locale('es')->translatedFormat('F Y'),
            'reserve' => round((float) ReserveSnapshot::whereDate('period', $period)->sum('reserve'), 2),
            'params_validated' => ! ReserveSnapshot::whereDate('period', $period)->where('params_validated', false)->exists(),
        ];
    }
}
