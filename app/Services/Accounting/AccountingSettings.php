<?php

namespace App\Services\Accounting;

use App\Services\ReportSettings;
use Illuminate\Validation\Rule;

/**
 * Catálogo de cuentas, cuentas que usa cada movimiento de la operación y opciones de la exportación a CONTPAQi.
 * Lo define contabilidad; mientras no lo valide, la contabilidad y los estados financieros se marcan como provisionales.
 *
 * - accounts: [{code, name, type, sat_code, line}]. type: activo, pasivo, capital, ingreso o gasto. line: renglón del
 *   estado financiero en el que se suma. sat_code: código agrupador del SAT (contabilidad electrónica).
 * - map: cuenta de cada concepto de la operación ({@see self::MAP}).
 * - contpaq: tipo de póliza en CONTPAQi para ingreso, egreso y diario.
 *
 * Los códigos iniciales son de ejemplo: lo normal es reemplazarlos por los del catálogo que ya tienen en CONTPAQi,
 * para que las pólizas exportadas entren directo.
 */
class AccountingSettings
{
    public const KEY = 'accounting';

    public const TYPES = ['activo' => 'Activo', 'pasivo' => 'Pasivo', 'capital' => 'Capital', 'ingreso' => 'Ingreso', 'gasto' => 'Gasto'];

    /** Conceptos de la operación que necesitan cuenta. */
    public const MAP = [
        'cash' => 'Caja (cobros en efectivo)',
        'bank' => 'Bancos (desembolsos, transferencias y depósitos)',
        'card_clearing' => 'Cobros con tarjeta por liquidar (Stripe)',
        'loans_stage1' => 'Cartera de crédito etapa 1',
        'loans_stage2' => 'Cartera de crédito etapa 2',
        'loans_stage3' => 'Cartera de crédito etapa 3',
        'interest_receivable' => 'Intereses devengados por cobrar',
        'reserve' => 'Estimación preventiva para riesgos crediticios',
        'iva_collected' => 'IVA trasladado cobrado',
        'deferred_fees' => 'Comisiones por apertura por devengar (crédito diferido)',
        'suspense' => 'Partidas por aplicar (diferencias)',
        'interest_income' => 'Ingresos por intereses',
        'moratory_income' => 'Ingresos por intereses moratorios',
        'fee_income' => 'Comisiones por apertura cobradas',
        'penalty_income' => 'Penalización por pago anticipado',
        'reserve_expense' => 'Estimación preventiva (resultados)',
        'bank_fees' => 'Comisiones bancarias y de cobro',
    ];

    private ?array $current = null;

    public function __construct(private ReportSettings $settings) {}

    public static function defaults(): array
    {
        $a = fn ($code, $name, $type, $line, $sat = '') => compact('code', 'name', 'type', 'line') + ['sat_code' => $sat];

        return [
            'accounts' => [
                $a('1101', 'Caja', 'activo', 'Disponibilidades', '101.01'),
                $a('1102', 'Bancos', 'activo', 'Disponibilidades', '102.01'),
                $a('1103', 'Cobros con tarjeta por liquidar', 'activo', 'Otras cuentas por cobrar'),
                $a('1301', 'Cartera de crédito etapa 1', 'activo', 'Cartera de crédito etapa 1'),
                $a('1302', 'Cartera de crédito etapa 2', 'activo', 'Cartera de crédito etapa 2'),
                $a('1303', 'Cartera de crédito etapa 3', 'activo', 'Cartera de crédito etapa 3'),
                $a('1304', 'Intereses devengados por cobrar', 'activo', 'Cartera de crédito etapa 1'),
                $a('1309', 'Estimación preventiva para riesgos crediticios', 'activo', 'Estimación preventiva para riesgos crediticios'),
                $a('2101', 'IVA trasladado cobrado', 'pasivo', 'Impuestos por pagar', '208.01'),
                $a('2301', 'Comisiones por apertura por devengar', 'pasivo', 'Créditos diferidos'),
                $a('2901', 'Partidas por aplicar', 'pasivo', 'Otras cuentas por pagar'),
                $a('3101', 'Capital social', 'capital', 'Capital social', '301.01'),
                $a('4101', 'Ingresos por intereses', 'ingreso', 'Ingresos por intereses'),
                $a('4102', 'Intereses moratorios', 'ingreso', 'Ingresos por intereses'),
                $a('4201', 'Comisiones por apertura', 'ingreso', 'Comisiones y tarifas cobradas'),
                $a('4301', 'Penalización por pago anticipado', 'ingreso', 'Otros ingresos de la operación'),
                $a('5101', 'Estimación preventiva para riesgos crediticios', 'gasto', 'Estimación preventiva para riesgos crediticios'),
                $a('5201', 'Comisiones bancarias y de cobro', 'gasto', 'Comisiones y tarifas pagadas'),
                $a('5301', 'Gastos de administración', 'gasto', 'Gastos de administración y promoción'),
            ],
            'map' => [
                'cash' => '1101', 'bank' => '1102', 'card_clearing' => '1103',
                'loans_stage1' => '1301', 'loans_stage2' => '1302', 'loans_stage3' => '1303',
                'interest_receivable' => '1304', 'reserve' => '1309', 'iva_collected' => '2101', 'deferred_fees' => '2301',
                'suspense' => '2901', 'interest_income' => '4101', 'moratory_income' => '4102', 'fee_income' => '4201',
                'penalty_income' => '4301', 'reserve_expense' => '5101', 'bank_fees' => '5201',
            ],
            'contpaq' => ['ingreso' => 1, 'egreso' => 2, 'diario' => 3],
        ];
    }

    public function all(): array
    {
        return $this->current ??= self::normalize($this->settings->value(self::KEY, self::defaults()));
    }

    public function account(string $concept): string
    {
        return $this->all()['map'][$concept];
    }

    /** @return array<string, array> código => cuenta */
    public function accounts(): array
    {
        return collect($this->all()['accounts'])->keyBy('code')->all();
    }

    public function isValidated(): bool
    {
        return $this->settings->isValidated(self::KEY);
    }

    public function status(): array
    {
        return $this->settings->status(self::KEY);
    }

    public static function rules(): array
    {
        return [
            'accounts' => ['required', 'array', 'min:1', 'max:500'],
            'accounts.*.code' => ['required', 'string', 'max:30', 'distinct', 'regex:/^[0-9A-Za-z.\-]+$/'],
            'accounts.*.name' => ['required', 'string', 'max:100'],
            'accounts.*.type' => ['required', Rule::in(array_keys(self::TYPES))],
            'accounts.*.line' => ['required', 'string', 'max:80'],
            'accounts.*.sat_code' => ['nullable', 'string', 'max:10', 'regex:/^[0-9.]*$/'],
            'map' => ['required', 'array'],
            'map.*' => ['required', 'string'],
            'contpaq' => ['required', 'array'],
            'contpaq.*' => ['required', 'integer', 'min:1', 'max:99'],
        ];
    }

    /** Cada concepto debe apuntar a una cuenta del catálogo. */
    public static function shapeErrors(array $data): array
    {
        $codes = array_column($data['accounts'] ?? [], 'code');
        $errors = [];
        foreach (array_keys(self::MAP) as $concept) {
            if (! in_array($data['map'][$concept] ?? null, $codes, true)) {
                $errors["map.{$concept}"] = 'Elige una cuenta del catálogo.';
            }
        }

        return $errors;
    }

    public static function normalize(array $value): array
    {
        $defaults = self::defaults();
        $accounts = array_values(array_map(fn ($a) => [
            'code' => trim((string) $a['code']),
            'name' => trim((string) $a['name']),
            'type' => (string) $a['type'],
            'line' => trim((string) ($a['line'] ?? '')) ?: trim((string) $a['name']),
            'sat_code' => trim((string) ($a['sat_code'] ?? '')),
        ], $value['accounts'] ?? $defaults['accounts']));

        return [
            'accounts' => $accounts,
            'map' => array_map('strval', array_intersect_key(($value['map'] ?? []) + $defaults['map'], self::MAP)),
            'contpaq' => array_map('intval', array_intersect_key(($value['contpaq'] ?? []) + $defaults['contpaq'], $defaults['contpaq'])),
        ];
    }
}
