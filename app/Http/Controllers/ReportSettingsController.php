<?php

namespace App\Http\Controllers;

use App\Models\LoanProduct;
use App\Services\ReportSettings;
use App\Services\Reserves\ReserveSettings;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Parámetros de reportes que define contabilidad: hoy, clasificación de cartera y reservas. Cada cambio queda en la
 * bitácora y deja los parámetros como provisionales hasta que alguien de dirección los marque como validados.
 */
class ReportSettingsController extends Controller
{
    public function index(ReserveSettings $reserves)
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
}
