<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Formato de conocimiento del cliente reforzado {{ $folio }}</title>
    @include('pdf.partials.kyc-styles')
</head>
<body>
    @include('pdf.partials.kyc-header', ['formTitle' => 'FORMATO DE CONOCIMIENTO DEL CLIENTE REFORZADO (DEBIDA DILIGENCIA REFORZADA)'])

    @php
        $e = $enhanced;
        $val = fn ($v) => $v === null || $v === '' ? '—' : $v;
        $yesNo = fn ($v) => $v === null ? '—' : ($v ? 'Sí' : 'No');
        $date = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—';
        $answer = fn ($key) => isset($e[$key]) && $e[$key] !== '' ? $e[$key] : null;
    @endphp

    @if (! $e)
        <p class="alert">La debida diligencia reforzada aún no se registra en el sistema. Este formato puede llenarse a mano y después capturarse en el detalle del crédito.</p>
    @endif

    <h2>1. Datos del cliente</h2>
    <table class="grid">
        <tr><td class="label">Nombre</td><td>{{ $customer->full_name }}</td><td class="label">Fecha de nacimiento</td><td>{{ $date($customer->birthday) }}</td></tr>
        <tr><td class="label">RFC</td><td>{{ $val($customer->rfc) }}</td><td class="label">CURP</td><td>{{ $val($customer->curp) }}</td></tr>
        <tr><td class="label">Crédito</td><td>${{ number_format((float) $loan->amount, 2) }} a {{ $loan->term }} meses</td><td class="label">Actividad</td><td>{{ $val($employment?->main_activity) }}{{ $employment?->company ? ' · '.$employment->company : '' }}</td></tr>
        <tr><td class="label">Ingreso declarado</td><td>{{ $employment?->monthly_income !== null ? '$'.number_format((float) $employment->monthly_income, 2).' al mes' : '—' }}</td><td class="label">Origen declarado de los recursos</td><td>{{ $val($customer->funds_source) }}</td></tr>
    </table>

    <h2>2. Motivo del riesgo alto</h2>
    <table class="grid">
        <tr><td class="label">Grado de riesgo</td><td><strong>{{ $riskLevel ?? 'Sin evaluar' }}</strong> · evaluado el {{ $date($customer->risk_evaluated_at) }}</td></tr>
        <tr><td class="label">Factores</td><td>{{ $riskFactors ? implode('; ', $riskFactors) : '—' }}</td></tr>
    </table>

    <h2>3. Entrevista</h2>
    <table class="grid">
        <tr><td class="label">Fecha</td><td>{{ $date($answer('interview_date')) }}</td><td class="label">Forma</td><td>{{ $answer('interview_mode') ? ($interviewModes[$e['interview_mode']] ?? $e['interview_mode']) : '—' }}</td></tr>
        <tr><td class="label">Lugar</td><td colspan="3">{{ $val($answer('interview_place')) }}</td></tr>
    </table>

    <h2>4. Propósito y naturaleza de la relación de negocios</h2>
    <div class="answer">{{ $val($answer('relationship_purpose')) }}</div>

    <h2>5. Origen de los recursos y cómo se comprobó</h2>
    <div class="answer">{{ $val($answer('funds_origin_detail')) }}</div>

    <h2>6. Verificación de ingresos</h2>
    <table class="grid">
        <tr><td class="label">¿Se verificaron los ingresos?</td><td>{{ $yesNo($e['income_verified'] ?? null) }}</td></tr>
        <tr><td class="label">Documentos o medio de verificación</td><td>{{ $val($answer('income_verification')) }}</td></tr>
        <tr><td class="label">Documentos adicionales exigidos</td><td>{{ $extraDocuments ? implode(', ', $extraDocuments) : '—' }}</td></tr>
    </table>

    <h2>7. Visita al domicilio y referencias</h2>
    <table class="grid">
        <tr><td class="label">¿Se visitó el domicilio?</td><td>{{ $yesNo($e['home_visit'] ?? null) }}{{ ! empty($e['home_visit_date']) ? ' · '.$date($e['home_visit_date']) : '' }}</td></tr>
        <tr><td class="label">Resultado de la visita</td><td>{{ $val($answer('home_visit_notes')) }}</td></tr>
        <tr><td class="label">¿Se confirmaron las referencias?</td><td>{{ $yesNo($e['references_checked'] ?? null) }}</td></tr>
        <tr><td class="label">Resultado</td><td>{{ $val($answer('references_notes')) }}</td></tr>
    </table>

    @if ($customer->is_pep || $answer('pep_detail'))
        <h2>8. Persona políticamente expuesta</h2>
        <table class="grid">
            <tr><td class="label">Declarado por el cliente</td><td>{{ $val($customer->pep_details) }}</td></tr>
            <tr><td class="label">Cargo, periodo, relación y origen del patrimonio</td><td>{{ $val($answer('pep_detail')) }}</td></tr>
        </table>
    @endif

    @if ($customer->owner_is_self === false || $answer('beneficial_owner_detail'))
        <h2>9. Propietario real</h2>
        <table class="grid">
            <tr><td class="label">Declarado por el cliente</td><td>{{ $val($customer->beneficial_owner) }}</td></tr>
            <tr><td class="label">Identificación y relación con el cliente</td><td>{{ $val($answer('beneficial_owner_detail')) }}</td></tr>
        </table>
    @endif

    <h2>Conclusión</h2>
    <div class="answer">{{ $val($answer('conclusion')) }}</div>
    <table class="grid" style="margin-top: 4px;">
        <tr><td class="label">Recomendación</td><td><strong>{{ $answer('recommendation') ? ($recommendations[$e['recommendation']] ?? $e['recommendation']) : '—' }}</strong></td></tr>
        <tr><td class="label">Realizó</td><td>{{ $val($enhancedBy) }}{{ $enhancedAt ? ' · '.$enhancedAt->format('d/m/Y H:i') : '' }}</td></tr>
    </table>

    <div class="legal">
        Este formato es confidencial y forma parte del expediente de identificación del cliente. No debe comentarse con el cliente
        el grado de riesgo asignado ni la existencia de reportes a la autoridad.
    </div>

    @include('pdf.partials.kyc-signatures', ['signers' => [
        ['title' => 'Realizó la debida diligencia', 'name' => $enhancedBy],
        ['title' => 'Vo. Bo. Oficial de cumplimiento', 'name' => null],
    ]])
</body>
</html>
