<?php

namespace App\Http\Controllers;

use App\Models\LoanPayment;
use App\Services\Pld\PldSettings;
use App\Services\ReportSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Umbrales de PLD que define el oficial de cumplimiento (operación relevante, reglas de inusuales, perfil
 * transaccional, matriz de riesgo, revisión de expedientes y avisos del comité). Cada cambio queda en la bitácora
 * y deja los parámetros como provisionales hasta que se marquen como validados.
 */
class PldSettingsController extends Controller
{
    public function index(PldSettings $settings)
    {
        return Inertia::render('Pld/Settings', [
            'value' => $settings->all(),
            'defaults' => PldSettings::defaults(),
            'status' => $settings->status(),
            'paymentMethods' => LoanPayment::METHODS,
        ]);
    }

    public function update(Request $request, ReportSettings $settings)
    {
        $data = $request->validate(PldSettings::rules(), [
            'match_threshold.min' => 'La similitud mínima no puede ser menor a 0.5.',
            'kyc_review_months.*.required' => 'Indica cada cuántos meses se revisa el expediente.',
        ]);

        $settings->put(PldSettings::KEY, PldSettings::normalize($data), $request->user()->id);

        return back()->with('success', 'Parámetros de PLD guardados. Quedan como provisionales hasta validarlos.');
    }

    public function validateSettings(Request $request, ReportSettings $settings)
    {
        $settings->validate(PldSettings::KEY, PldSettings::normalize(PldSettings::defaults()), $request->user()->id);

        return back()->with('success', 'Parámetros de PLD marcados como validados.');
    }
}
