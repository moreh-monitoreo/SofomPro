<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Formato de conocimiento del cliente {{ $folio }}</title>
    @include('pdf.partials.kyc-styles')
</head>
<body>
    @include('pdf.partials.kyc-header', ['formTitle' => 'FORMATO DE IDENTIFICACIÓN Y CONOCIMIENTO DEL CLIENTE (KYC)'])

    @php
        $money = fn ($v) => $v === null || $v === '' ? '—' : '$'.number_format((float) $v, 2);
        $val = fn ($v) => $v === null || $v === '' ? '—' : $v;
        $yesNo = fn ($v) => $v === null ? '—' : ($v ? 'Sí' : 'No');
        $date = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—';
    @endphp

    <h2>1. Datos de identificación</h2>
    <table class="grid">
        <tr><td class="label">Apellido paterno</td><td>{{ $val($customer->last_name) }}</td><td class="label">Apellido materno</td><td>{{ $val($customer->maiden_name) }}</td></tr>
        <tr><td class="label">Nombre(s)</td><td>{{ $val(trim($customer->name.' '.$customer->second_name)) }}</td><td class="label">Género</td><td>{{ $val($customer->gender) }}</td></tr>
        <tr><td class="label">Fecha de nacimiento</td><td>{{ $date($customer->birthday) }}</td><td class="label">Entidad de nacimiento</td><td>{{ $val($birth['entity']) }}</td></tr>
        <tr><td class="label">País de nacimiento</td><td>{{ $val($birth['country']) }}</td><td class="label">Nacionalidad</td><td>{{ $val($birth['nationality']) }}</td></tr>
        <tr><td class="label">CURP</td><td>{{ $val($customer->curp) }}</td><td class="label">RFC con homoclave</td><td>{{ $val($customer->rfc) }}</td></tr>
        <tr><td class="label">Identificación oficial</td><td>{{ $idDocument ?: ($customer->ine_key ? 'Credencial para votar (INE)' : '—') }}</td><td class="label">Clave de elector</td><td>{{ $customer->ine_key ?: '____________________' }}</td></tr>
        <tr><td class="label">Serie de la e.firma</td><td colspan="3">{{ $customer->efirma_serial ?: ($customer->ine_key ? 'No tiene o no la proporcionó' : '____________________') }}</td></tr>
        <tr><td class="label">Estado civil</td><td>{{ $val($customer->civil_status) }}</td><td class="label">Escolaridad</td><td>{{ $val($customer->level_study) }}</td></tr>
        <tr><td class="label">Dependientes económicos</td><td>{{ $val($customer->economic_dependents) }}</td><td class="label">Automóvil propio</td><td>{{ $val($customer->own_car) }}</td></tr>
        <tr><td class="label">Teléfono</td><td>{{ $val($customer->phone) }}</td><td class="label">Correo electrónico</td><td>{{ $val($customer->email) }}</td></tr>
    </table>

    <h2>2. Domicilio</h2>
    @if ($address)
        <table class="grid">
            <tr><td class="label">Calle y número</td><td colspan="3">{{ trim("{$address->street} {$address->outdoor_number}".($address->interior_number ? " int. {$address->interior_number}" : '')) }}</td></tr>
            <tr><td class="label">Colonia</td><td>{{ $val($address->suburb) }}</td><td class="label">Código postal</td><td>{{ $val($address->postal_code) }}</td></tr>
            <tr><td class="label">Municipio o alcaldía</td><td>{{ $val($address->municipality) }}</td><td class="label">Estado</td><td>{{ $val($address->state) }}</td></tr>
            <tr><td class="label">Tipo de vivienda</td><td>{{ $val($address->type) }}</td><td class="label">Años en el domicilio</td><td>{{ $val($address->years_living) }}</td></tr>
        </table>
    @else
        <p class="muted">Sin domicilio capturado.</p>
    @endif

    <h2>3. Actividad económica e ingresos</h2>
    @if ($employment)
        <table class="grid">
            <tr><td class="label">Tipo de empleo</td><td>{{ $val($employment->type) }}</td><td class="label">Giro o área</td><td>{{ $val($employment->area) }}</td></tr>
            <tr><td class="label">Actividad principal</td><td>{{ $val($employment->main_activity) }}</td><td class="label">Actividad vulnerable</td><td>{{ $val($employment->pld_activity) }}</td></tr>
            <tr><td class="label">Empresa o negocio</td><td>{{ $val($employment->company) }}</td><td class="label">Puesto</td><td>{{ $val($employment->job) }}</td></tr>
            <tr><td class="label">Antigüedad (años)</td><td>{{ $val($employment->seniority_working) }}</td><td class="label">Teléfono del trabajo</td><td>{{ $val($employment->phone) }}</td></tr>
            <tr><td class="label">Ingreso mensual</td><td>{{ $money($employment->monthly_income) }}</td><td class="label">Gasto mensual</td><td>{{ $money($employment->monthly_expenses) }}</td></tr>
            <tr><td class="label">Otros ingresos</td><td>{{ $money($employment->other_income) }}</td><td class="label">IMSS / gastos médicos</td><td>{{ $val($employment->imss) }} / {{ $val($employment->insurance_major_medical_expenses) }}</td></tr>
        </table>
    @else
        <p class="muted">Sin actividad económica capturada.</p>
    @endif

    <h2>4. Perfil transaccional y propósito de la relación</h2>
    <table class="grid">
        <tr><td class="label">Producto</td><td>{{ $loan->type === 'FUNERARIO' ? 'Crédito simple con garantía' : 'Crédito simple personal' }}</td><td class="label">Monto y plazo</td><td>{{ $money($loan->amount) }} a {{ $loan->term }} meses</td></tr>
        <tr><td class="label">Destino del crédito</td><td colspan="3">{{ $val(trim(($loan->purpose ?? '').($loan->purpose_description ? ': '.$loan->purpose_description : ''))) }}</td></tr>
        <tr><td class="label">Origen de los recursos para pagar</td><td colspan="3">{{ $val($customer->funds_source) }}</td></tr>
        <tr><td class="label">Pagos esperados al mes</td><td>{{ $val($customer->expected_monthly_operations) }}</td><td class="label">Monto esperado al mes</td><td>{{ $money($customer->expected_monthly_amount) }}</td></tr>
        <tr><td class="label">Forma de pago habitual</td><td colspan="3">{{ $val($paymentMethod) }}</td></tr>
    </table>
    @if (! $customer->funds_source)
        <p class="alert">El cliente no declaró perfil transaccional (solicitud anterior a este requisito): debe completarse al actualizar el expediente.</p>
    @endif

    <h2>5. Propietario real y persona políticamente expuesta</h2>
    <table class="grid">
        <tr><td class="label">¿Actúa por cuenta propia?</td><td>{{ $yesNo($customer->owner_is_self) }}</td><td class="label">Propietario real</td><td>{{ $customer->owner_is_self === false ? $val($customer->beneficial_owner) : 'El propio cliente' }}</td></tr>
        <tr><td class="label">¿Es PEP o familiar de una PEP?</td><td>{{ $yesNo($customer->is_pep) }}</td><td class="label">Cargo o relación</td><td>{{ $customer->is_pep ? $val($customer->pep_details) : 'No aplica' }}</td></tr>
    </table>

    <h2>6. Referencias personales</h2>
    @if ($references->isNotEmpty())
        <table class="rows">
            <tr><th>Nombre</th><th>Relación</th><th>Teléfono</th></tr>
            @foreach ($references as $reference)
                <tr><td>{{ $reference->name }}</td><td>{{ $val($reference->relationship) }}</td><td>{{ $val($reference->phone) }}</td></tr>
            @endforeach
        </table>
    @else
        <p class="muted">Sin referencias capturadas.</p>
    @endif

    <h2>7. Consentimientos</h2>
    <table class="grid">
        <tr><td class="label">Aviso de privacidad aceptado</td><td>{{ $customer->privacy_accepted_at ? $customer->privacy_accepted_at->format('d/m/Y H:i') : '—' }}</td><td class="label">Autorización de consulta a Buró</td><td>{{ $customer->credit_check_authorized_at ? $customer->credit_check_authorized_at->format('d/m/Y H:i') : '—' }}</td></tr>
    </table>

    <h2>8. Documentos del expediente</h2>
    @if ($documents->isNotEmpty())
        <table class="rows">
            <tr><th>Tipo</th><th>Documento</th><th>Fecha</th></tr>
            @foreach ($documents as $document)
                <tr><td>{{ $document->type }}</td><td>{{ $document->name }}</td><td>{{ $document->created_at?->format('d/m/Y') }}</td></tr>
            @endforeach
        </table>
    @else
        <p class="muted">Sin documentos.</p>
    @endif

    <div class="legal">
        Declaro bajo protesta de decir verdad que los datos y documentos que proporcioné son correctos y verdaderos, que los
        recursos con los que pagaré el crédito tienen un origen lícito y que, salvo lo señalado en este formato, actúo por cuenta propia.
        Me obligo a informar a {{ $company['legal_name'] ?: $company['name'] }} cualquier cambio en esta información.
    </div>

    @include('pdf.partials.kyc-signatures', ['signers' => [
        ['title' => 'El cliente', 'name' => $customer->full_name],
        ['title' => 'Integró el expediente', 'name' => $validator],
    ]])
    <div style="page-break-before: always;"></div>
    <h2>Uso interno: evaluación de riesgo y cotejo en listas</h2>
    <p class="muted">Esta hoja no se entrega ni se comenta con el cliente.</p>
    <table class="grid">
        <tr><td class="label">Grado de riesgo</td><td><strong>{{ $riskLevel ?? 'Sin evaluar' }}</strong></td><td class="label">Fecha de evaluación</td><td>{{ $date($customer->risk_evaluated_at) }}</td></tr>
        <tr><td class="label">Factores</td><td colspan="3">{{ $riskFactors ? implode('; ', $riskFactors) : 'Sin factores de riesgo' }}</td></tr>
        <tr><td class="label">Cotejo en listas</td><td>{{ $val($pldResult) }}</td><td class="label">Validó</td><td>{{ $val($validator) }}{{ $loan->validated_at ? ' · '.$date($loan->validated_at) : '' }}</td></tr>
    </table>
    @if ($matches->isNotEmpty())
        <table class="rows" style="margin-top: 4px;">
            <tr><th>Lista</th><th>Nombre en la lista</th><th>Persona</th><th>Similitud</th><th>Resultado</th></tr>
            @foreach ($matches as $match)
                <tr><td>{{ $match['source'] }}</td><td>{{ $match['listed_name'] }}</td><td>{{ $match['subject'] }}</td><td>{{ $match['score'] !== null ? round($match['score'] * 100).'%' : '—' }}</td><td>{{ $match['status'] }}</td></tr>
            @endforeach
        </table>
    @endif
    @if ($customer->risk_level === 'alto')
        <p class="alert">Cliente de riesgo alto: requiere el formato de conocimiento del cliente reforzado.</p>
    @endif

</body>
</html>
