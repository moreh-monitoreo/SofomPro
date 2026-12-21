<?php

namespace App\Services\Regulatory;

use App\Support\BusinessDays;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Reportes y trámites periódicos de la sociedad (SOFOM, E.N.R.), armados con los documentos de la empresa:
 * dictamen técnico de PLD de la CNBV, Manual PLD/FT (que trae las Disposiciones de CONDUSEF), contrato con
 * TransUnion (Buró de Crédito) y constancia de situación fiscal.
 *
 * Al ser entidad no regulada no entrega a la CNBV los reportes regulatorios R01…R04 de las SOFOM reguladas: con la
 * CNBV solo tiene PLD/FT (a través del SITI); el resto es con CONDUSEF, la sociedad de información crediticia y el SAT.
 *
 * Cada obligación trae cómo se calcula su siguiente fecha límite:
 * - monthly_business_days: N.º día hábil de cada mes (información del mes anterior).
 * - quarterly_business_days: N.º día hábil de enero, abril, julio y octubre (trimestre anterior).
 * - quarterly_month_end: último día hábil del mes siguiente al cierre de cada trimestre.
 * - monthly_day: día N del mes siguiente. monthly_last_day: último día del mes siguiente.
 * - yearly: fecha fija cada año. fixed: una sola fecha. event: depende de un hecho (sin fecha fija).
 */
class RegulatoryCalendar
{
    public static function obligations(): array
    {
        return [
            // CNBV / UIF — PLD/FT, por el SITI PLD/FT
            ['key' => 'pld_relevantes', 'authority' => 'CNBV (UIF)', 'name' => 'Reporte de operaciones relevantes',
                'frequency' => 'Trimestral', 'rule' => ['quarterly_month_end'],
                'detail' => 'Dentro de los 10 últimos días hábiles del mes siguiente al cierre del trimestre. Si no hubo operaciones, se envía en ceros.',
                'channel' => 'SITI PLD/FT, formato oficial de la SHCP', 'source' => 'Manual PLD/FT, cap. 4.1.2', 'system' => 'pld'],
            ['key' => 'pld_inusuales', 'authority' => 'CNBV (UIF)', 'name' => 'Reporte de operaciones inusuales',
                'frequency' => 'Por evento', 'rule' => ['event'],
                'detail' => '3 días hábiles después de la sesión del Comité de Comunicación y Control que la dictaminó (60 días naturales para dictaminar).',
                'channel' => 'SITI PLD/FT', 'source' => 'Manual PLD/FT, cap. 4.3.1', 'system' => 'pld'],
            ['key' => 'pld_internas', 'authority' => 'CNBV (UIF)', 'name' => 'Reporte de operaciones internas preocupantes',
                'frequency' => 'Por evento', 'rule' => ['event'], 'detail' => 'Mismo plazo que las inusuales.',
                'channel' => 'SITI PLD/FT', 'source' => 'Manual PLD/FT, cap. 4', 'system' => 'pld'],
            ['key' => 'pld_24h', 'authority' => 'CNBV (UIF)', 'name' => 'Reporte de 24 horas (Lista de Personas Bloqueadas o indicios urgentes)',
                'frequency' => 'Por evento', 'rule' => ['event'], 'detail' => 'Dentro de las 24 horas siguientes a que se conozca.',
                'channel' => 'SITI PLD/FT', 'source' => 'Manual PLD/FT, cap. 4.3.1 y 13', 'system' => 'pld'],
            ['key' => 'dictamen_pld', 'authority' => 'CNBV', 'name' => 'Renovación del dictamen técnico de PLD/FT',
                'frequency' => 'Cada 3 años', 'rule' => ['fixed', '2028-09-21', '2028-04-25'],
                'detail' => 'Vigente del 22-sep-2025 al 22-sep-2028 (folio 6900000-2025-174400-NDT). La renovación se solicita entre el 25-abr-2028 y el 21-sep-2028.',
                'channel' => 'CNBV', 'source' => 'Resolución positiva del dictamen técnico', 'system' => null],
            ['key' => 'cuota_supervision', 'authority' => 'CNBV', 'name' => 'Cuota anual de supervisión PLD',
                'frequency' => 'Anual', 'rule' => ['event'], 'detail' => 'Según el aviso de pago de la CNBV; conservar el comprobante.',
                'channel' => 'CNBV', 'source' => 'Comprobante de pago de cuota de supervisión', 'system' => null],

            // CONDUSEF — Portal Único de Registros (SIPRES, RECO, REUNE, REDECO)
            ['key' => 'reco_cartera', 'authority' => 'CONDUSEF', 'name' => 'RECO: cartera total, vigente y vencida y número de contratos',
                'frequency' => 'Mensual', 'rule' => ['monthly_business_days', 5],
                'detail' => 'Primeros 5 días hábiles del mes, con las cifras al cierre del mes anterior, aunque no haya operaciones. Se puede corregir una sola vez.',
                'channel' => 'PUR / RECO', 'source' => 'Disposiciones CONDUSEF, arts. 12 frac. V y 115', 'system' => 'reco'],
            ['key' => 'sipres', 'authority' => 'CONDUSEF', 'name' => 'SIPRES: validación de datos y reporte de calidad de información de la SIC',
                'frequency' => 'Mensual', 'rule' => ['monthly_business_days', 5],
                'detail' => 'Validar los datos del registro y subir el reporte de calidad de información o constancia que emite TransUnion por los créditos reportados.',
                'channel' => 'PUR / SIPRES', 'source' => 'Disposiciones CONDUSEF, art. 12 fracs. I y II', 'system' => null],
            ['key' => 'reune_validacion', 'authority' => 'CONDUSEF', 'name' => 'REUNE: validación de datos de la UNE',
                'frequency' => 'Mensual', 'rule' => ['monthly_business_days', 5], 'detail' => 'UNE, medios de recepción y niveles de atención.',
                'channel' => 'PUR / REUNE', 'source' => 'Disposiciones CONDUSEF, art. 12 frac. III', 'system' => null],
            ['key' => 'reune_trimestral', 'authority' => 'CONDUSEF', 'name' => 'REUNE: informe trimestral de consultas, reclamaciones y aclaraciones',
                'frequency' => 'Trimestral', 'rule' => ['quarterly_business_days', 10],
                'detail' => 'Primeros 10 días hábiles de enero, abril, julio y octubre, con el trimestre anterior.',
                'channel' => 'PUR / REUNE (o API)', 'source' => 'Disposiciones CONDUSEF, arts. 12 y 71', 'system' => 'reune'],
            ['key' => 'redeco', 'authority' => 'CONDUSEF', 'name' => 'REDECO: quejas de cobranza y validación de despachos de cobranza',
                'frequency' => 'Mensual', 'rule' => ['monthly_business_days', 5],
                'detail' => 'Informe de quejas por gestión de cobranza y validación de los despachos registrados; si no hay despachos, se informa así.',
                'channel' => 'PUR / REDECO', 'source' => 'Disposiciones CONDUSEF, arts. 124, 130 y 131', 'system' => null],
            ['key' => 'reus', 'authority' => 'CONDUSEF', 'name' => 'REUS: actividades publicitarias',
                'frequency' => 'Mensual', 'rule' => ['monthly_business_days', 5], 'detail' => 'Registro y actualización de publicidad y mercadotecnia.',
                'channel' => 'PUR / REUS', 'source' => 'Disposiciones CONDUSEF, art. 12 frac. VIII', 'system' => null],
            ['key' => 'reco_comisiones', 'authority' => 'CONDUSEF', 'name' => 'RECO: alta o aumento de comisiones',
                'frequency' => 'Por evento', 'rule' => ['event'],
                'detail' => 'Al menos 30 días naturales antes de cobrar una comisión nueva o mayor (2 días si baja); CONDUSEF tiene 15 días hábiles para revisarla.',
                'channel' => 'PUR / RECO', 'source' => 'Disposiciones CONDUSEF, art. 113', 'system' => null],
            ['key' => 'reca', 'authority' => 'CONDUSEF', 'name' => 'RECA: registro de contratos de adhesión',
                'frequency' => 'Por evento', 'rule' => ['event'], 'detail' => 'Antes de usar un contrato nuevo o modificado.',
                'channel' => 'PUR / RECA', 'source' => 'Disposiciones CONDUSEF, título sexto', 'system' => null],

            // Sociedad de información crediticia
            ['key' => 'sic_mensual', 'authority' => 'TransUnion (Buró de Crédito)', 'name' => 'Actualización mensual de la base de datos de créditos',
                'frequency' => 'Mensual', 'rule' => ['event'],
                'detail' => 'Cuando menos cada mes, en las fechas del calendario del Anexo C del contrato y en formato INTF (Anexo D). Los pagos que eliminan una clave de observación se informan en 5 días hábiles.',
                'channel' => 'Transmisión electrónica, formato INTF', 'source' => 'Contrato TransUnion del 24-abr-2026, cláusula quinta', 'system' => 'sic'],
            ['key' => 'sic_inicial', 'authority' => 'TransUnion (Buró de Crédito)', 'name' => 'Entrega inicial de toda la base de datos',
                'frequency' => 'Única', 'rule' => ['fixed', '2026-05-24'],
                'detail' => '30 días naturales después de firmar el contrato (24-abr-2026). Confirmar que se entregó.',
                'channel' => 'Formato INTF', 'source' => 'Contrato TransUnion, cláusula quinta (a)', 'system' => 'sic'],
            ['key' => 'sic_sipres', 'authority' => 'CONDUSEF', 'name' => 'Subir a SIPRES la renovación del contrato con la SIC',
                'frequency' => 'Por evento', 'rule' => ['event'], 'detail' => '10 días hábiles después del vencimiento del contrato o de un convenio modificatorio.',
                'channel' => 'PUR / SIPRES', 'source' => 'Disposiciones CONDUSEF, art. 52', 'system' => null],

            // SAT (constancia de situación fiscal)
            ['key' => 'sat_iva', 'authority' => 'SAT', 'name' => 'Pago definitivo mensual de IVA', 'frequency' => 'Mensual', 'rule' => ['monthly_day', 17],
                'detail' => 'A más tardar el día 17 del mes siguiente.', 'channel' => 'SAT', 'source' => 'Constancia de situación fiscal', 'system' => 'accounting'],
            ['key' => 'sat_isr_retenciones', 'authority' => 'SAT', 'name' => 'Retenciones de ISR por sueldos y salarios', 'frequency' => 'Mensual',
                'rule' => ['monthly_day', 17], 'detail' => 'A más tardar el día 17 del mes siguiente.', 'channel' => 'SAT', 'source' => 'Constancia de situación fiscal', 'system' => null],
            ['key' => 'sat_isr_provisional', 'authority' => 'SAT', 'name' => 'Pago provisional de ISR', 'frequency' => 'Según régimen',
                'rule' => ['monthly_day', 17], 'detail' => 'A más tardar el día 17 del mes siguiente al periodo.', 'channel' => 'SAT', 'source' => 'Constancia de situación fiscal', 'system' => 'accounting'],
            ['key' => 'sat_diot', 'authority' => 'SAT', 'name' => 'Declaración informativa de operaciones con terceros (DIOT)', 'frequency' => 'Mensual',
                'rule' => ['monthly_last_day'], 'detail' => 'A más tardar el último día del mes siguiente.', 'channel' => 'SAT', 'source' => 'Constancia de situación fiscal', 'system' => null],
            ['key' => 'sat_anual', 'authority' => 'SAT', 'name' => 'Declaración anual de ISR', 'frequency' => 'Anual', 'rule' => ['yearly', '03-31'],
                'detail' => 'Dentro de los tres meses siguientes al cierre del ejercicio.', 'channel' => 'SAT', 'source' => 'Constancia de situación fiscal', 'system' => 'accounting'],
        ];
    }

    /** Obligaciones con su siguiente fecha límite (o la vigente si aún no pasa) y los días hábiles que faltan. */
    public function upcoming(?CarbonInterface $today = null): array
    {
        $today = Carbon::instance($today ?? today())->startOfDay();

        return array_map(function (array $o) use ($today) {
            [$due, $opens] = $this->nextDue($o['rule'], $today);

            return $o + [
                'due_at' => $due?->toDateString(),
                'opens_at' => $opens?->toDateString(),
                'business_days_left' => $due ? BusinessDays::between($today, $due) : null,
            ];
        }, self::obligations());
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} fecha límite y, si aplica, desde cuándo se puede presentar */
    public function nextDue(array $rule, Carbon $today): array
    {
        $month = $today->copy()->startOfMonth();
        $candidates = match ($rule[0]) {
            'monthly_business_days' => fn (Carbon $m) => [BusinessDays::add($m->copy()->subDay(), $rule[1]), $m->copy()],
            'quarterly_business_days' => fn (Carbon $m) => in_array($m->month, [1, 4, 7, 10], true) ? [BusinessDays::add($m->copy()->subDay(), $rule[1]), $m->copy()] : null,
            'quarterly_month_end' => function (Carbon $m) {
                if (! in_array($m->month, [1, 4, 7, 10], true)) {
                    return null;
                }
                $last = $m->copy()->endOfMonth()->startOfDay();
                while (! BusinessDays::isBusinessDay($last)) {
                    $last->subDay();
                }
                $opens = $last->copy();
                for ($i = 1; $i < 10; $i++) {
                    do {
                        $opens->subDay();
                    } while (! BusinessDays::isBusinessDay($opens));
                }

                return [$last, $opens];
            },
            'monthly_day' => fn (Carbon $m) => [$m->copy()->day($rule[1]), null],
            'monthly_last_day' => fn (Carbon $m) => [$m->copy()->endOfMonth()->startOfDay(), null],
            'yearly' => fn (Carbon $m) => $m->month === 1 ? [Carbon::parse($m->year.'-'.$rule[1]), null] : null,
            default => null,
        };

        if ($rule[0] === 'fixed') {
            return [Carbon::parse($rule[1]), isset($rule[2]) ? Carbon::parse($rule[2]) : null];
        }
        if (! $candidates) {
            return [null, null];
        }

        for ($i = 0; $i < 15; $i++) {
            $result = $candidates($month->copy()->addMonthsNoOverflow($i));
            if ($result && $result[0]->gte($today)) {
                return $result;
            }
        }

        return [null, null];
    }
}
