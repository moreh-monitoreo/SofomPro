<?php

namespace App\Services\Reserves;

use App\Models\Loan;
use App\Models\PaymentDetail;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Variables de la metodología de la CNBV para cartera de consumo no revolvente (CUB, art. 91 Bis), calculadas con
 * el historial propio del crédito. Los planes de pago son mensuales, así que un periodo de facturación es una cuota
 * y el ATR no necesita la tabla de equivalencias por periodicidad.
 *
 * - ATR: cuotas vencidas sin cubrir a la fecha.
 * - MAXATR: el ATR más alto de los últimos 4 meses, incluido el mes de cálculo.
 * - %PAGO: promedio de pago realizado / monto exigible en los últimos N periodos (4 si es mensual); si hay menos,
 *   con los que haya. Sin periodos vencidos todavía se toma 1.
 * - MESES: meses desde el último atraso de más de un día en los últimos 13 meses (13 si no hubo).
 * - %SDOIMP: saldo del crédito / importe original.
 */
class CnbvVariables
{
    public function for(Loan $loan, CarbonInterface $date, int $window = 4): array
    {
        $date = Carbon::instance($date)->startOfDay();
        $loan->loadMissing(['payment.details', 'movements']);
        $details = $loan->payment?->details->sortBy('number')->values() ?? collect();
        $grace = (int) $loan->product()->grace_days;
        $payments = $this->payments($loan, $details);

        $atr = $this->atr($details, $payments, $date, $grace);
        $maxatr = $atr;
        $meses = $this->daysLate($details, $payments, $date, $grace) > 1 ? 0 : null;
        for ($i = 1; $i <= 13; $i++) {
            $point = $date->copy()->subMonthsNoOverflow($i)->endOfMonth()->startOfDay();
            if ($i <= 3) {
                $maxatr = max($maxatr, $this->atr($details, $payments, $point, $grace));
            }
            if ($meses === null && $this->daysLate($details, $payments, $point, $grace) > 1) {
                $meses = $i;
            }
        }

        $original = (float) ($loan->payment?->request_amount ?? $loan->amount);
        $principal = $details->isEmpty()
            ? $original
            : $original - $details->sum(fn ($d) => (float) $d->principal_paid) - (float) ($loan->payment->prepaid_principal ?? 0);

        return [
            'atr' => $atr,
            'maxatr' => $maxatr,
            'pago' => $this->paymentRatio($loan, $details, $payments, $date, $window),
            'meses' => min($meses ?? 13, 13),
            'sdoimp' => $original > 0 ? round(max($principal, 0) / $original, 6) : 0.0,
        ];
    }

    /**
     * Pagos recibidos con su fecha: los abonos registrados (los revertidos cuentan hasta que se revirtieron) o, en
     * préstamos anteriores a los abonos, lo pagado en cada cuota.
     *
     * @return Collection<int, array{at: Carbon, until: ?Carbon, amount: float}>
     */
    private function payments(Loan $loan, Collection $details): Collection
    {
        if ($loan->movements->isNotEmpty()) {
            return $loan->movements->map(fn ($m) => [
                'at' => Carbon::parse($m->paid_at)->startOfDay(),
                'until' => $m->reverted_at ? Carbon::parse($m->reverted_at)->startOfDay() : null,
                'amount' => (float) $m->amount,
            ])->values();
        }

        return $details->where('status', 'S')->map(fn (PaymentDetail $d) => [
            'at' => $d->payed_at ? Carbon::parse($d->payed_at)->startOfDay() : $d->dueDate(),
            'until' => null,
            'amount' => (float) ($d->payment_total ?: $d->monthly_payment),
        ])->values();
    }

    private function paidUntil(Collection $payments, Carbon $t): float
    {
        return round($payments->filter(fn ($p) => $p['at']->lte($t) && (! $p['until'] || $p['until']->gt($t)))->sum('amount'), 2);
    }

    /** Cuotas vencidas a la fecha que lo pagado hasta entonces no alcanza a cubrir, de la más antigua a la más reciente. */
    private function overdueAt(Collection $details, Collection $payments, Carbon $t, int $grace): Collection
    {
        $limit = $t->copy()->subDays($grace);
        $due = $details->filter(fn (PaymentDetail $d) => $d->dueDate()->lt($limit))->values();
        $paid = $this->paidUntil($payments, $t);

        // El último pago se aplica a los periodos vencidos más antiguos
        return $due->filter(function (PaymentDetail $d) use (&$paid) {
            $amount = (float) $d->monthly_payment;
            if ($paid + 0.005 >= $amount) {
                $paid -= $amount;

                return false;
            }
            $paid = 0.0;

            return true;
        })->values();
    }

    private function atr(Collection $details, Collection $payments, Carbon $t, int $grace): int
    {
        return $this->overdueAt($details, $payments, $t, $grace)->count();
    }

    private function daysLate(Collection $details, Collection $payments, Carbon $t, int $grace): int
    {
        $oldest = $this->overdueAt($details, $payments, $t, $grace)->first();

        return $oldest ? (int) $oldest->dueDate()->diffInDays($t) : 0;
    }

    private function paymentRatio(Loan $loan, Collection $details, Collection $payments, Carbon $date, int $window): float
    {
        $due = $details->filter(fn (PaymentDetail $d) => $d->dueDate()->lte($date))->values();
        if ($due->isEmpty()) {
            return 1.0;
        }

        $start = Carbon::parse($loan->disbursed_at ?? $loan->approved_at ?? $due->first()->dueDate()->copy()->subMonth())->startOfDay();
        $ratios = [];
        foreach ($due as $i => $detail) {
            $from = $i === 0 ? $start : $due[$i - 1]->dueDate();
            $to = $detail->dueDate();
            $owed = round($due->take($i + 1)->sum(fn ($d) => (float) $d->monthly_payment), 2);
            $exigible = $owed - $this->paidUntil($payments, $from);
            $paid = $this->paidUntil($payments, $to) - $this->paidUntil($payments, $from);
            $ratios[] = $exigible > 0.005 ? max($paid, 0) / $exigible : 1.0;
        }

        $last = array_slice($ratios, -$window);

        return round(array_sum($last) / count($last), 6);
    }
}
