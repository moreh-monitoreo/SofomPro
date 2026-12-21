<?php

namespace App\Services\Reserves;

/**
 * Metodología de la CNBV para cartera de consumo no revolvente (CUB, arts. 91 Bis a 91 Bis 4):
 * reserva = PI × SP × EI.
 *
 * - PI = 1 / (1 + e^-z), con z = β0 + Σ βi · variable i, y coeficientes del grupo del producto (Personal u Otro).
 *   Es 100 % si el ATR pasa del tope o el atraso llega a los días de cartera vencida (o el tramo es etapa 3).
 * - SP: porcentaje de la tabla del grupo según el ATR.
 * - EI: saldo del crédito (capital más, si así se configura, intereses devengados no cobrados).
 *
 * Los datos que salen del buró (endeudamiento, VECES, ALTO/MEDIO/BAJO) usan los valores que la CUB fija para
 * cuando no se tiene esa información, salvo que contabilidad configure otros.
 */
class CnbvConsumerMethod implements ReserveMethod
{
    public function __construct(private CnbvVariables $variables) {}

    public function reserve(array $exposure, ReserveSettings $settings): array
    {
        $cnbv = $settings->all()['cnbv'];
        $type = $exposure['product_type'];
        $groupKey = $cnbv['product_groups'][$type] ?? 'P';
        $group = $cnbv['groups'][$groupKey];

        $vars = $this->variables->for($exposure['loan'], $exposure['date'], (int) $cnbv['payment_window']);
        $vars += [
            'del' => ! empty($cnbv['payroll_deduction'][$type]) ? 1 : 0,
            'alto' => (float) $cnbv['bureau_defaults']['alto'],
            'medio' => (float) $cnbv['bureau_defaults']['medio'],
            'bajo' => (float) $cnbv['bureau_defaults']['bajo'],
            'veces' => (float) $cnbv['bureau_defaults']['veces'],
        ];

        $full = $vars['atr'] > $cnbv['pi_full_atr'] || $exposure['days_overdue'] >= $cnbv['pi_full_days'] || $exposure['stage'] === 3;
        if ($full) {
            $pi = 1.0;
        } else {
            $z = (float) ($group['coefficients']['const'] ?? 0);
            foreach (ReserveSettings::CNBV_VARIABLES[$groupKey] as $name) {
                $z += (float) ($group['coefficients'][$name] ?? 0) * (float) $vars[ReserveSettings::CNBV_INPUT[$name]];
            }
            $pi = 1 / (1 + exp(-$z));
        }
        $sp = $this->severity($group['severity'], $vars['atr']) / 100;

        $principalReserve = $exposure['principal'] * $pi * $sp;
        $interestReserve = $exposure['stage'] === 3 && $settings->all()['stage3_interest_full']
            ? $exposure['interest']
            : $exposure['interest'] * $pi * $sp;
        $reserve = round($principalReserve + $interestReserve, 2);
        $base = $exposure['principal'] + $exposure['interest'];

        return [
            'rate' => $base > 0 ? round($reserve / $base * 100, 4) : round($pi * $sp * 100, 4),
            'reserve' => $reserve,
            'pi' => round($pi, 6),
            'sp' => round($sp, 6),
            'group' => $groupKey,
            'variables' => $vars,
        ];
    }

    /** Porcentaje de severidad del primer renglón cuyo tope de ATR alcanza; el último no tiene tope. */
    private function severity(array $table, int $atr): float
    {
        foreach ($table as $row) {
            if ($row['max_atr'] === null || $atr <= $row['max_atr']) {
                return (float) $row['sp'];
            }
        }

        return 100.0;
    }
}
