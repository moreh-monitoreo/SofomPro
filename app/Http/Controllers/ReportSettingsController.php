<?php

namespace App\Http\Controllers;

use App\Models\LoanProduct;
use App\Services\Accounting\AccountingSettings;
use App\Services\ReportSettings;
use App\Services\Reserves\ReserveSettings;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Parámetros de reportes que define contabilidad: clasificación de cartera y reservas, y catálogo de cuentas. Cada cambio queda en la
 * bitácora y deja los parámetros como provisionales hasta que alguien de dirección los marque como validados.
 */
class ReportSettingsController extends Controller
{
    public function index(ReserveSettings $reserves, AccountingSettings $accounting)
    {
        return Inertia::render('Reports/Settings', [
            'reserves' => [
                'value' => $reserves->all(),
                'defaults' => ReserveSettings::normalize(ReserveSettings::defaults()),
                'status' => $reserves->status(),
                'methods' => ReserveSettings::METHODS,
                'bases' => ReserveSettings::BASES,
                'stages' => ReserveSettings::STAGES,
                'products' => LoanProduct::TYPES,
                'cnbv_groups' => ReserveSettings::CNBV_GROUPS,
                'cnbv_variables' => ReserveSettings::CNBV_VARIABLES,
                'cnbv_labels' => ReserveSettings::CNBV_VARIABLE_LABELS,
            ],
            'accounting' => [
                'value' => $accounting->all(),
                'defaults' => AccountingSettings::normalize(AccountingSettings::defaults()),
                'status' => $accounting->status(),
                'types' => AccountingSettings::TYPES,
                'map' => AccountingSettings::MAP,
            ],
        ]);
    }

    public function updateReserves(Request $request, ReportSettings $settings)
    {
        $data = $request->validate(ReserveSettings::rules(LoanProduct::TYPES), [
            'buckets.min' => 'Define al menos dos tramos.',
            'buckets.max' => 'Define como máximo diez tramos.',
            'buckets.*.label.required' => 'Escribe el nombre del tramo.',
            'buckets.*.rate.required' => 'Escribe el porcentaje de reserva del tramo.',
            'buckets.*.rate.max' => 'El porcentaje no puede pasar de 100.',
            'product_rates.*.*.max' => 'El porcentaje no puede pasar de 100.',
            'cnbv.groups.*.severity.*.sp.max' => 'La severidad no puede pasar de 100.',
        ]);

        if ($errors = ReserveSettings::shapeErrors($data)) {
            throw ValidationException::withMessages($errors);
        }
        $data['product_rates'] = array_intersect_key($data['product_rates'] ?? [], array_flip(LoanProduct::TYPES));

        $settings->put(ReserveSettings::KEY, ReserveSettings::normalize($data), $request->user()->id);

        return back()->with('success', 'Parámetros de reservas guardados. Quedan como provisionales hasta validarlos.');
    }

    public function validateReserves(Request $request, ReportSettings $settings)
    {
        $settings->validate(ReserveSettings::KEY, ReserveSettings::normalize(ReserveSettings::defaults()), $request->user()->id);

        return back()->with('success', 'Parámetros de reservas marcados como validados.');
    }

    public function updateAccounting(Request $request, ReportSettings $settings)
    {
        $data = $request->validate(AccountingSettings::rules(), [
            'accounts.*.code.distinct' => 'Hay dos cuentas con el mismo número.',
            'accounts.*.code.regex' => 'Usa solo números, letras, puntos o guiones.',
            'accounts.*.sat_code.regex' => 'El código agrupador lleva solo números y puntos (por ejemplo 102.01).',
            'accounts.*.name.required' => 'Escribe el nombre de la cuenta.',
            'accounts.*.line.required' => 'Indica en qué renglón del estado financiero se suma.',
        ]);
        if ($errors = AccountingSettings::shapeErrors($data)) {
            throw ValidationException::withMessages($errors);
        }

        $settings->put(AccountingSettings::KEY, AccountingSettings::normalize($data), $request->user()->id);

        return back()->with('success', 'Catálogo de cuentas guardado. Queda como provisional hasta validarlo.');
    }

    public function validateAccounting(Request $request, ReportSettings $settings)
    {
        $settings->validate(AccountingSettings::KEY, AccountingSettings::normalize(AccountingSettings::defaults()), $request->user()->id);

        return back()->with('success', 'Catálogo de cuentas marcado como validado.');
    }
}
