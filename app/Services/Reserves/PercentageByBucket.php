<?php

namespace App\Services\Reserves;

/** Reserva = saldo × porcentaje del tramo de atraso (o del producto, si tiene uno propio para ese tramo). */
class PercentageByBucket implements ReserveMethod
{
    public function reserve(array $exposure, ReserveSettings $settings): array
    {
        $rate = $settings->rateFor($exposure['bucket'], $exposure['product_type']);
        $interestRate = $exposure['stage'] === 3 && $settings->all()['stage3_interest_full'] ? 100.0 : $rate;

        return [
            'rate' => $rate,
            'reserve' => round($exposure['principal'] * $rate / 100 + $exposure['interest'] * $interestRate / 100, 2),
        ];
    }
}
