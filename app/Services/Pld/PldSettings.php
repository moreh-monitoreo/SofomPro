<?php

namespace App\Services\Pld;

use App\Services\ReportSettings;

/**
 * Umbrales y plazos de PLD que define el oficial de cumplimiento. Mientras nadie los configure se usan los de
 * config/promas.php (variables de entorno), marcados como provisionales hasta que el oficial los valide.
 */
class PldSettings
{
    public const KEY = 'pld';

    public const RISK_LEVELS = ['alto', 'medio', 'bajo'];

    public function __construct(private ReportSettings $settings) {}

    public static function defaults(): array
    {
        $c = config('promas.pld');

        return [
            'relevant_usd' => (float) $c['relevant_usd'],
            'usd_rate' => (float) $c['usd_rate'],
            'unusual_payment_multiple' => (float) $c['unusual_payment_multiple'],
            'early_payoff_days' => (int) $c['early_payoff_days'],
            'cash_payments_count' => (int) $c['cash_payments_count'],
            'cash_payments_days' => (int) $c['cash_payments_days'],
            // Perfil transaccional: % por encima del monto mensual declarado y pagos de más al mes que se toleran
            'profile_amount_tolerance' => (float) ($c['profile_amount_tolerance'] ?? 50),
            'profile_extra_operations' => (int) ($c['profile_extra_operations'] ?? 2),
            // Pagos de 30 días por encima de este % del ingreso mensual declarado
            'income_percent' => (float) ($c['income_percent'] ?? 100),
            'match_threshold' => (float) $c['match_threshold'],
            'high_amount' => (float) $c['high_amount'],
            'high_risk_states' => array_values($c['high_risk_states'] ?? []),
            'high_risk_documents' => array_values($c['high_risk_documents'] ?? []),
            // Meses entre actualizaciones del expediente según el grado de riesgo
            'kyc_review_months' => ['alto' => 12, 'medio' => 24, 'bajo' => 36],
            // Días naturales para avisar a la autoridad un cambio en el comité de cumplimiento
            'committee_notice_days' => (int) ($c['committee_notice_days'] ?? 10),
            // Plazos de reporte a la autoridad: inusuales e internas, días hábiles desde el dictamen del comité;
            // relevantes, días hábiles después del cierre del trimestre; personas bloqueadas, horas desde la confirmación
            'unusual_report_business_days' => (int) ($c['unusual_report_business_days'] ?? 3),
            'relevant_report_business_days' => (int) ($c['relevant_report_business_days'] ?? 10),
            'blocked_report_hours' => (int) ($c['blocked_report_hours'] ?? 24),
        ];
    }

    public function all(): array
    {
        return array_replace(self::defaults(), $this->settings->value(self::KEY, []));
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** Umbral de operación relevante en pesos. */
    public function relevantMxn(): float
    {
        $all = $this->all();

        return (float) $all['relevant_usd'] * (float) $all['usd_rate'];
    }

    public function reviewMonths(?string $level): int
    {
        $months = $this->get('kyc_review_months');

        return (int) ($months[$level ?: 'bajo'] ?? $months['bajo']);
    }

    public function status(): array
    {
        return $this->settings->status(self::KEY);
    }

    public static function rules(): array
    {
        return [
            'relevant_usd' => 'required|numeric|min:1',
            'usd_rate' => 'required|numeric|min:1|max:100',
            'unusual_payment_multiple' => 'required|numeric|min:1|max:50',
            'early_payoff_days' => 'required|integer|min:0|max:3650',
            'cash_payments_count' => 'required|integer|min:2|max:100',
            'cash_payments_days' => 'required|integer|min:1|max:365',
            'profile_amount_tolerance' => 'required|numeric|min:0|max:1000',
            'profile_extra_operations' => 'required|integer|min:0|max:100',
            'income_percent' => 'required|numeric|min:10|max:1000',
            'match_threshold' => 'required|numeric|min:0.5|max:1',
            'high_amount' => 'required|numeric|min:0',
            'high_risk_states' => 'array',
            'high_risk_states.*' => 'nullable|string|max:60',
            'high_risk_documents' => 'array',
            'high_risk_documents.*' => 'nullable|string|max:120',
            'kyc_review_months' => 'required|array',
            'kyc_review_months.alto' => 'required|integer|min:1|max:120',
            'kyc_review_months.medio' => 'required|integer|min:1|max:120',
            'kyc_review_months.bajo' => 'required|integer|min:1|max:120',
            'committee_notice_days' => 'required|integer|min:1|max:120',
            'unusual_report_business_days' => 'required|integer|min:1|max:60',
            'relevant_report_business_days' => 'required|integer|min:1|max:60',
            'blocked_report_hours' => 'required|integer|min:1|max:240',
        ];
    }

    /** Deja los valores con el tipo correcto y las listas sin vacíos ni repetidos. */
    public static function normalize(array $data): array
    {
        $defaults = self::defaults();
        $out = [];
        foreach ($defaults as $key => $default) {
            $value = $data[$key] ?? $default;
            $out[$key] = match (true) {
                is_array($default) && array_is_list($default) => array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) $value)))),
                is_array($default) => array_map('intval', array_intersect_key(array_replace($default, (array) $value), $default)),
                is_int($default) => (int) $value,
                default => (float) $value,
            };
        }

        return $out;
    }
}
