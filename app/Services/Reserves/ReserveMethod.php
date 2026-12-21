<?php

namespace App\Services\Reserves;

/**
 * Una metodología de cálculo de la estimación preventiva: la de la CNBV ({@see CnbvConsumerMethod}) o el porcentaje
 * por tramo. Otra se agrega como clase sin tocar la clasificación, las fotos ni los reportes.
 */
interface ReserveMethod
{
    /**
     * @param  array{principal: float, interest: float, days_overdue: int, bucket: array, stage: int, product_type: string, loan: \App\Models\Loan, date: \Carbon\Carbon}  $exposure
     * @return array{rate: float, reserve: float, pi?: float, sp?: float, group?: string, variables?: array}
     */
    public function reserve(array $exposure, ReserveSettings $settings): array;
}
