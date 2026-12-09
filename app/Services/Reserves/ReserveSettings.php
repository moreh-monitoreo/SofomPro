<?php

namespace App\Services\Reserves;

use App\Services\ReportSettings;
use Illuminate\Validation\Rule;

/**
 * Parámetros de clasificación de cartera y reservas preventivas. Los define contabilidad; hasta que los valide,
 * se usan los iniciales (los tramos de siempre y porcentajes de ejemplo) y los reportes los marcan como provisionales.
 *
 * Estructura:
 * - method: metodología ('porcentaje_por_tramo'; otras se agregan como clases {@see ReserveMethod}).
 * - base: 'capital' o 'capital_intereses' (capital insoluto más interés devengado no cobrado, sin IVA).
 * - stage3_interest_full: en etapa 3 el interés devengado se reserva al 100 %.
 * - buckets: tramos por días de atraso, en orden; cada uno con su tope (null en el último), etapa y porcentaje.
 * - product_rates: porcentajes distintos por producto (tipo de préstamo => clave de tramo => %), opcional.
 */
class ReserveSettings
{
    public const KEY = 'reserves';

    public const METHODS = ['porcentaje_por_tramo' => 'Porcentaje fijo por tramo de atraso'];

    public const BASES = [
        'capital' => 'Capital insoluto',
        'capital_intereses' => 'Capital insoluto más intereses devengados no cobrados',
    ];

    public const STAGES = [1 => 'Etapa 1', 2 => 'Etapa 2', 3 => 'Etapa 3 (vencida)'];

    private ?array $current = null;

    public function __construct(private ReportSettings $settings)
    {
    }

    public static function defaults(): array
    {
        return [
            'method' => 'porcentaje_por_tramo',
            'base' => 'capital',
            'stage3_interest_full' => true,
            'buckets' => [
                ['label' => 'Al corriente', 'max_days' => 0, 'stage' => 1, 'rate' => 1.0],
                ['label' => '1 a 30 días', 'max_days' => 30, 'stage' => 1, 'rate' => 5.0],
                ['label' => '31 a 60 días', 'max_days' => 60, 'stage' => 2, 'rate' => 20.0],
                ['label' => '61 a 90 días', 'max_days' => 90, 'stage' => 2, 'rate' => 50.0],
                ['label' => 'Más de 90 días', 'max_days' => null, 'stage' => 3, 'rate' => 100.0],
            ],
            'product_rates' => [],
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
                $max === null => ($min - 1).'_plus',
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
        ];
    }

    /** Huella de los parámetros con que se calculó una foto, para saber si cambiaron después. */
    public function hash(): string
    {
        return hash('sha256', json_encode($this->all()));
    }
}
