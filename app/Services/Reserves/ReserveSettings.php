<?php

namespace App\Services\Reserves;

use App\Services\ReportSettings;
use Illuminate\Validation\Rule;

/**
 * Parámetros de clasificación de cartera y reservas preventivas. Los define contabilidad; hasta que los valide,
 * se usan los iniciales (los tramos de siempre y porcentajes de ejemplo) y los reportes los marcan como provisionales.
 *
 * Estructura:
 * - method: metodología ('cnbv_consumo' o 'porcentaje_por_tramo'; otras se agregan como clases {@see ReserveMethod}).
 * - base: 'capital' o 'capital_intereses' (capital insoluto más interés devengado no cobrado, sin IVA).
 * - stage3_interest_full: en etapa 3 el interés devengado se reserva al 100 %.
 * - buckets: tramos por días de atraso, en orden; cada uno con su tope (null en el último), etapa y porcentaje.
 * - product_rates: porcentajes distintos por producto (tipo de préstamo => clave de tramo => %), opcional.
 * - cnbv: parámetros de la metodología de la CNBV ({@see CnbvConsumerMethod}): grupo de cada producto, coeficientes
 *   de la PI y tabla de severidad por grupo, topes para PI de 100 % y valores sin información de buró.
 *   Los coeficientes iniciales son los publicados en el DOF del 6 de enero de 2017 (CUB, art. 91 Bis);
 *   contabilidad debe confirmarlos contra el texto vigente antes de validarlos.
 */
class ReserveSettings
{
    public const KEY = 'reserves';

    public const METHODS = [
        'cnbv_consumo' => 'CNBV: consumo no revolvente (PI × SP × EI)',
        'porcentaje_por_tramo' => 'Porcentaje fijo por tramo de atraso',
    ];

    /** Grupos de la CUB que aplican a los productos de la sociedad (créditos personales a plazo fijo). */
    public const CNBV_GROUPS = ['P' => 'Personal', 'O' => 'Otro consumo no revolvente'];

    /** Variables de la PI de cada grupo, en el orden de sus coeficientes β1, β2… */
    public const CNBV_VARIABLES = [
        'P' => ['atr', 'del', 'maxatr', 'pago', 'alto', 'medio', 'bajo', 'meses'],
        'O' => ['atr', 'sdoimp', 'pagos', 'veces', 'meses'],
    ];

    /** De qué variable calculada sale cada coeficiente (%PAGOS del grupo Otro es el mismo %PAGO). */
    public const CNBV_INPUT = [
        'atr' => 'atr', 'del' => 'del', 'maxatr' => 'maxatr', 'pago' => 'pago', 'pagos' => 'pago', 'alto' => 'alto',
        'medio' => 'medio', 'bajo' => 'bajo', 'meses' => 'meses', 'sdoimp' => 'sdoimp', 'veces' => 'veces',
    ];

    public const CNBV_VARIABLE_LABELS = [
        'const' => 'Constante (β0)', 'atr' => 'ATR (cuotas vencidas)', 'del' => 'DEL (cobro por nómina)',
        'maxatr' => 'MAXATR (máximo ATR en 4 meses)', 'pago' => '%PAGO (promedio de pago)', 'pagos' => '%PAGOS (promedio de pago)',
        'alto' => 'ALTO', 'medio' => 'MEDIO', 'bajo' => 'BAJO', 'meses' => 'MESES (desde el último atraso)',
        'sdoimp' => '%SDOIMP (saldo / importe original)', 'veces' => 'VECES (pago / saldo en buró)',
    ];

    public const BASES = [
        'capital' => 'Capital insoluto',
        'capital_intereses' => 'Capital insoluto más intereses devengados no cobrados',
    ];

    public const STAGES = [1 => 'Etapa 1', 2 => 'Etapa 2', 3 => 'Etapa 3 (vencida)'];

    private ?array $current = null;

    public function __construct(private ReportSettings $settings) {}

    public static function defaults(): array
    {
        return [
            'method' => 'cnbv_consumo',
            'base' => 'capital_intereses',
            'stage3_interest_full' => true,
            // Etapas de la CUB para consumo: 3 (vencida) desde 90 días de atraso; 2 desde 31
            'buckets' => [
                ['label' => 'Al corriente', 'max_days' => 0, 'stage' => 1, 'rate' => 1.0],
                ['label' => '1 a 30 días', 'max_days' => 30, 'stage' => 1, 'rate' => 5.0],
                ['label' => '31 a 60 días', 'max_days' => 60, 'stage' => 2, 'rate' => 20.0],
                ['label' => '61 a 89 días', 'max_days' => 89, 'stage' => 2, 'rate' => 50.0],
                ['label' => '90 días o más', 'max_days' => null, 'stage' => 3, 'rate' => 100.0],
            ],
            'product_rates' => [],
            'cnbv' => self::cnbvDefaults(),
        ];
    }

    public static function cnbvDefaults(): array
    {
        $table = fn (array $rows) => array_map(fn ($max, $sp) => ['max_atr' => $max === 'mas' ? null : $max, 'sp' => $sp], array_keys($rows), $rows);

        return [
            'product_groups' => ['NORMAL' => 'P', 'FUNERARIO' => 'P'],
            'payroll_deduction' => ['NORMAL' => false, 'FUNERARIO' => false],
            'pi_full_atr' => 3,
            'pi_full_days' => 90,
            'payment_window' => 4,
            // CUB: sin información de buró, ALTO = 0, MEDIO = 1, BAJO = 0 y, para el grupo Otro, VECES = 0.5
            'bureau_defaults' => ['alto' => 0, 'medio' => 1, 'bajo' => 0, 'veces' => 0.5],
            'groups' => [
                'P' => [
                    'coefficients' => [
                        'const' => -1.2924, 'atr' => 0.8074, 'del' => -1.1984, 'maxatr' => 0.3155, 'pago' => -0.8247,
                        'alto' => 0.4404, 'medio' => 0.0405, 'bajo' => -0.4809, 'meses' => -0.0540,
                    ],
                    'severity' => $table([4 => 71, 5 => 73, 6 => 78, 7 => 82, 8 => 85, 9 => 87, 10 => 89, 11 => 90, 12 => 92, 14 => 93,
                        15 => 94, 17 => 95, 19 => 96, 'mas' => 100]),
                ],
                'O' => [
                    'coefficients' => ['const' => -1.6044, 'atr' => 1.1518, 'sdoimp' => 1.1215, 'pagos' => -1.8447, 'veces' => 1.1554, 'meses' => -0.0689],
                    'severity' => $table([4 => 81, 5 => 83, 6 => 88, 7 => 91, 8 => 94, 9 => 95, 10 => 96, 11 => 97, 14 => 98, 17 => 99, 'mas' => 100]),
                ],
            ],
        ];
    }

    public function all(): array
    {
        return $this->current ??= self::normalize($this->settings->value(self::KEY, self::defaults()));
    }

    public function isValidated(): bool
    {
        return $this->settings->isValidated(self::KEY);
    }

    public function status(): array
    {
        return $this->settings->status(self::KEY);
    }

    /** Tramos con su clave estable ('current', '1_30', '90_plus'…). */
    public function buckets(): array
    {
        return $this->all()['buckets'];
    }

    /** @return array<string, string> clave => etiqueta */
    public function labels(): array
    {
        return collect($this->buckets())->mapWithKeys(fn ($b) => [$b['key'] => $b['label']])->all();
    }

    public function bucketFor(int $days): array
    {
        $buckets = $this->buckets();
        foreach ($buckets as $bucket) {
            if ($bucket['max_days'] === null || $days <= $bucket['max_days']) {
                return $bucket;
            }
        }

        return end($buckets);
    }

    public function rateFor(array $bucket, ?string $productType): float
    {
        $override = $this->all()['product_rates'][$productType ?: 'NORMAL'][$bucket['key']] ?? null;

        return (float) ($override ?? $bucket['rate']);
    }

    /** Reglas de validación del formulario de parámetros. */
    public static function rules(array $productTypes): array
    {
        return [
            'method' => ['required', Rule::in(array_keys(self::METHODS))],
            'base' => ['required', Rule::in(array_keys(self::BASES))],
            'stage3_interest_full' => ['required', 'boolean'],
            'buckets' => ['required', 'array', 'min:2', 'max:10'],
            'buckets.*.label' => ['required', 'string', 'max:40'],
            'buckets.*.max_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'buckets.*.stage' => ['required', 'integer', Rule::in([1, 2, 3])],
            'buckets.*.rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'product_rates' => ['nullable', 'array'],
            'product_rates.*' => ['array'],
            'product_rates.*.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cnbv' => ['nullable', 'array'],
            'cnbv.product_groups' => ['nullable', 'array'],
            'cnbv.product_groups.*' => [Rule::in(array_keys(self::CNBV_GROUPS))],
            'cnbv.payroll_deduction' => ['nullable', 'array'],
            'cnbv.payroll_deduction.*' => ['boolean'],
            'cnbv.pi_full_atr' => ['nullable', 'integer', 'min:1', 'max:60'],
            'cnbv.pi_full_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'cnbv.payment_window' => ['nullable', 'integer', 'min:1', 'max:24'],
            'cnbv.bureau_defaults.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cnbv.groups' => ['nullable', 'array'],
            'cnbv.groups.*.coefficients.*' => ['nullable', 'numeric', 'min:-100', 'max:100'],
            'cnbv.groups.*.severity' => ['nullable', 'array', 'min:1', 'max:30'],
            'cnbv.groups.*.severity.*.max_atr' => ['nullable', 'integer', 'min:0', 'max:120'],
            'cnbv.groups.*.severity.*.sp' => ['required_with:cnbv.groups.*.severity', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /** Errores de forma que las reglas no cubren: orden de los topes y último tramo abierto. */
    public static function shapeErrors(array $data): array
    {
        $buckets = array_values($data['buckets'] ?? []);
        $errors = [];
        $previous = -1;
        foreach ($buckets as $i => $bucket) {
            $isLast = $i === count($buckets) - 1;
            $max = $bucket['max_days'] ?? null;
            if ($isLast && $max !== null && $max !== '') {
                $errors["buckets.{$i}.max_days"] = 'El último tramo no lleva tope: incluye todos los días siguientes.';
            } elseif (! $isLast && ($max === null || $max === '')) {
                $errors["buckets.{$i}.max_days"] = 'Indica hasta cuántos días de atraso abarca el tramo.';
            } elseif (! $isLast && (int) $max <= $previous) {
                $errors["buckets.{$i}.max_days"] = 'Cada tramo debe terminar después del anterior.';
            }
            if (! $isLast) {
                $previous = (int) $max;
            }
        }

        return $errors;
    }

    /** Ordena, tipa y pone clave a cada tramo; quita porcentajes por producto vacíos o de tramos que ya no existen. */
    public static function normalize(array $value): array
    {
        $value += self::defaults();
        $buckets = [];
        $min = 0;
        foreach (array_values($value['buckets']) as $i => $bucket) {
            $max = $bucket['max_days'] === null || $bucket['max_days'] === '' ? null : (int) $bucket['max_days'];
            $key = match (true) {
                $i === 0 && $max === 0 => 'current',
                $max === null => "{$min}_plus",
                default => "{$min}_{$max}",
            };
            $buckets[] = [
                'key' => $key,
                'label' => trim((string) $bucket['label']),
                'min_days' => $min,
                'max_days' => $max,
                'stage' => (int) $bucket['stage'],
                'rate' => round((float) $bucket['rate'], 4),
            ];
            $min = ($max ?? $min) + 1;
        }

        $keys = array_column($buckets, 'key');
        $productRates = [];
        foreach ((array) ($value['product_rates'] ?? []) as $type => $rates) {
            $rates = array_filter((array) $rates, fn ($rate, $key) => $rate !== null && $rate !== '' && in_array($key, $keys, true), ARRAY_FILTER_USE_BOTH);
            if ($rates) {
                $productRates[$type] = array_map(fn ($rate) => round((float) $rate, 4), $rates);
            }
        }

        return [
            'method' => (string) $value['method'],
            'base' => (string) $value['base'],
            'stage3_interest_full' => (bool) $value['stage3_interest_full'],
            'buckets' => $buckets,
            'product_rates' => $productRates,
            'cnbv' => self::normalizeCnbv((array) ($value['cnbv'] ?? [])),
        ];
    }

    /** Completa con los valores iniciales lo que falte y deja la tabla de severidad ordenada y con el último renglón abierto. */
    public static function normalizeCnbv(array $value): array
    {
        $defaults = self::cnbvDefaults();
        $groups = [];
        foreach (self::CNBV_GROUPS as $key => $label) {
            $given = (array) ($value['groups'][$key] ?? []);
            $coefficients = [];
            foreach (array_merge(['const'], self::CNBV_VARIABLES[$key]) as $name) {
                $raw = $given['coefficients'][$name] ?? null;
                $coefficients[$name] = $raw === null || $raw === '' ? $defaults['groups'][$key]['coefficients'][$name] : round((float) $raw, 6);
            }
            $severity = collect($given['severity'] ?? $defaults['groups'][$key]['severity'])
                ->map(fn ($row) => [
                    'max_atr' => ($row['max_atr'] ?? null) === null || $row['max_atr'] === '' ? null : (int) $row['max_atr'],
                    'sp' => round((float) $row['sp'], 4),
                ])
                ->sortBy(fn ($row) => $row['max_atr'] ?? PHP_INT_MAX)->values()->all();
            $severity[count($severity) - 1]['max_atr'] = null;
            $groups[$key] = ['coefficients' => $coefficients, 'severity' => $severity];
        }

        $productGroups = [];
        $payroll = [];
        foreach (\App\Models\LoanProduct::TYPES as $type) {
            $group = $value['product_groups'][$type] ?? $defaults['product_groups'][$type] ?? 'P';
            $productGroups[$type] = array_key_exists($group, self::CNBV_GROUPS) ? $group : 'P';
            $payroll[$type] = (bool) ($value['payroll_deduction'][$type] ?? false);
        }
        $bureau = [];
        foreach ($defaults['bureau_defaults'] as $name => $default) {
            $raw = $value['bureau_defaults'][$name] ?? null;
            $bureau[$name] = $raw === null || $raw === '' ? $default : (float) $raw;
        }

        return [
            'product_groups' => $productGroups,
            'payroll_deduction' => $payroll,
            'pi_full_atr' => (int) ($value['pi_full_atr'] ?? $defaults['pi_full_atr']),
            'pi_full_days' => (int) ($value['pi_full_days'] ?? $defaults['pi_full_days']),
            'payment_window' => (int) ($value['payment_window'] ?? $defaults['payment_window']),
            'bureau_defaults' => $bureau,
            'groups' => $groups,
        ];
    }

    /** Huella de los parámetros con que se calculó una foto, para saber si cambiaron después. */
    public function hash(): string
    {
        return hash('sha256', json_encode($this->all()));
    }
}
