<?php

namespace App\Services\Reserves;

/**
 * Una metodología de cálculo de la estimación preventiva. Hoy existe el porcentaje por tramo; la de la CNBV o la de
 * pérdida esperada (NIF C-16) se agregan como otra clase sin tocar la clasificación, las fotos ni los reportes.
 */
interface ReserveMethod
{
    /**
     * @param  array{principal: float, interest: float, days_overdue: int, bucket: array, stage: int, product_type: string}  $exposure
     * @return array{rate: float, reserve: float}
     */
    public function reserve(array $exposure, ReserveSettings $settings): array;
}
