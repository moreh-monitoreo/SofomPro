<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Estado de cuenta {{ $folio }} {{ $periodLabel }}</title>
    <style>
        @page { margin: 34px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #2d3133; }
        h1 { font-size: 19px; margin: 0; color: #ff5a0a; }
        h2 { font-size: 11px; margin: 16px 0 6px; text-transform: uppercase; letter-spacing: .5px; color: #555; border-bottom: 1px solid #ddd; padding-bottom: 3px; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 4px 4px; vertical-align: top; text-align: left; }
        th { font-size: 9px; color: #777; text-transform: uppercase; border-bottom: 1px solid #ddd; }
        .muted { color: #777; }
        .right { text-align: right; }
        .rows td { border-bottom: 1px solid #eee; }
        .total td { font-weight: bold; border-top: 2px solid #2d3133; border-bottom: none; }
        .kpi td { border: 1px solid #ddd; padding: 6px 8px; width: 25%; }
        .kpi .value { font-size: 13px; font-weight: bold; }
        .alert { border: 1px solid #e5a3a3; background: #fdf0f0; padding: 6px 8px; color: #8a1f1f; margin-top: 8px; }
        .legal { margin-top: 18px; font-size: 8.5px; color: #555; line-height: 1.45; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 58%">
                <h1>{{ $company['name'] }}</h1>
                @if ($company['legal_name'])<div><strong>{{ $company['legal_name'] }}</strong></div>@endif
                @if ($company['rfc'])<div>RFC: {{ $company['rfc'] }}</div>@endif
                @if ($company['address'])<div>{{ $company['address'] }}</div>@endif
            </td>
            <td class="right">
                <div class="muted">ESTADO DE CUENTA</div>
                <div style="font-size: 15px; font-weight: bold;">{{ $periodLabel }}</div>
                <div>Periodo: {{ $periodStart->format('d/m/Y') }} al {{ $periodEnd->format('d/m/Y') }}</div>
                <div class="muted">Fecha de corte: {{ $periodEnd->format('d/m/Y') }} · Emitido el {{ $issuedAt->format('d/m/Y') }}</div>
            </td>
        </tr>
    </table>

    <h2>Datos del cliente y del crédito</h2>
    <table>
        <tr>
            <td style="width: 50%">
                <span class="muted">Cliente</span><br><strong>{{ $customer->full_name }}</strong><br>
                RFC: {{ $customer->rfc ?: '—' }}
                @if ($address)
                    <br>{{ trim("{$address->street} {$address->outdoor_number}".($address->interior_number ? " int. {$address->interior_number}" : '')) }},
                    {{ collect([$address->suburb, $address->municipality, $address->state])->filter()->implode(', ') }}, C.P. {{ $address->postal_code }}
                @endif
            </td>
            <td>
                <span class="muted">Crédito</span><br><strong>{{ $folio }}</strong> · {{ $loan->type === 'FUNERARIO' ? 'Crédito simple con garantía' : 'Crédito simple personal' }}<br>
                Monto otorgado: ${{ number_format($loan->amount, 2) }} · Plazo: {{ $totalInstallments }} meses<br>
                Cuotas pagadas: {{ $paidInstallments }} de {{ $totalInstallments }} · Por pagar: {{ $pendingInstallments }}<br>
                @if ($lastDue)Fecha de la última cuota: {{ $lastDue->format('d/m/Y') }}@endif
            </td>
        </tr>
    </table>

    <table class="kpi" style="margin-top: 10px">
        <tr>
            <td><div class="muted">Saldo de capital al inicio</div><div class="value">${{ number_format($totals['principal_start'], 2) }}</div></td>
            <td><div class="muted">Pagos del periodo</div><div class="value">${{ number_format($totals['paid_total'], 2) }}</div></td>
            <td><div class="muted">Saldo de capital al corte</div><div class="value">${{ number_format($totals['principal_end'], 2) }}</div></td>
            <td>
                <div class="muted">Próximo pago</div>
                @if ($next)
                    <div class="value">${{ number_format($next['amount'], 2) }}</div><div>Cuota {{ $next['number'] }} · {{ $next['due']->format('d/m/Y') }}</div>
                @else
                    <div class="value">—</div><div>Sin pagos pendientes</div>
                @endif
            </td>
        </tr>
    </table>

    @if ($totals['overdue'] > 0)
        <div class="alert"><strong>Adeudo vencido a la fecha de emisión: ${{ number_format($totals['overdue'], 2) }}</strong>, incluidos intereses moratorios e IVA. Págalo cuanto antes para evitar más moratorios.</div>
    @endif

    <h2>Cargos y pagos del periodo</h2>
    <table class="rows">
        <tr><th>Concepto</th><th class="right">Cargado en el periodo</th><th class="right">Pagado en el periodo</th></tr>
        <tr><td>Capital</td><td class="right">${{ number_format($totals['charged_principal'], 2) }}</td><td class="right">${{ number_format($totals['paid_principal'], 2) }}</td></tr>
        <tr><td>Intereses ordinarios</td><td class="right">${{ number_format($totals['charged_interest'], 2) }}</td><td class="right">${{ number_format($totals['paid_interest'], 2) }}</td></tr>
        <tr><td>IVA de intereses ordinarios</td><td class="right">${{ number_format($totals['charged_iva'], 2) }}</td><td class="right">${{ number_format($totals['paid_iva'], 2) }}</td></tr>
        <tr><td>Intereses moratorios con IVA</td><td class="right">—</td><td class="right">${{ number_format($totals['paid_moratory'], 2) }}</td></tr>
        <tr><td colspan="3" class="muted" style="padding-top: 8px">Comisiones</td></tr>
        <tr><td>Comisión por apertura ({{ rtrim(rtrim(number_format($openingFeeRate, 2), '0'), '.') }} % del monto, descontada al entregar el crédito)</td><td class="right">${{ number_format($totals['opening_fee'], 2) }}</td><td class="right">${{ number_format($totals['opening_fee'], 2) }}</td></tr>
        <tr><td>IVA de la comisión por apertura</td><td class="right">${{ number_format($totals['opening_fee_iva'], 2) }}</td><td class="right">${{ number_format($totals['opening_fee_iva'], 2) }}</td></tr>
        <tr><td>Penalización por pago anticipado con IVA</td><td class="right">—</td><td class="right">${{ number_format($totals['paid_penalty'], 2) }}</td></tr>
        <tr class="total"><td>Total pagado en el periodo</td><td></td><td class="right">${{ number_format($totals['paid_total'], 2) }}</td></tr>
    </table>
    <p class="muted" style="margin: 4px 0 0">Los moratorios y la penalización se cargan solo si hay atraso o liquidación anticipada; se muestran al momento de pagarlos.</p>

    <h2>Pagos aplicados</h2>
    @if (count($movements))
        <table class="rows">
            <tr><th>Fecha</th><th>Forma</th><th>Tipo</th><th class="right">Capital</th><th class="right">Interés + IVA</th><th class="right">Moratorios + IVA</th><th class="right">Importe</th></tr>
            @foreach ($movements as $m)
                <tr>
                    <td>{{ $m['date']->format('d/m/Y') }}</td>
                    <td>{{ $m['method'] }}</td>
                    <td>{{ $m['kind'] }}</td>
                    <td class="right">${{ number_format($m['breakdown']['principal'], 2) }}</td>
                    <td class="right">${{ number_format($m['breakdown']['interest'] + $m['breakdown']['iva'], 2) }}</td>
                    <td class="right">${{ number_format($m['breakdown']['moratory'] + $m['breakdown']['moratory_iva'], 2) }}</td>
                    <td class="right">${{ number_format($m['amount'], 2) }}</td>
                </tr>
            @endforeach
        </table>
    @else
        <p class="muted">No se registraron pagos en este periodo.</p>
    @endif

    @if (count($installments))
        <h2>Cuotas con vencimiento en el periodo</h2>
        <table class="rows">
            <tr><th>Cuota</th><th>Fecha límite de pago</th><th class="right">Capital</th><th class="right">Interés</th><th class="right">IVA</th><th class="right">Importe</th><th>Estado</th></tr>
            @foreach ($installments as $i)
                <tr>
                    <td>{{ $i['number'] }}</td><td>{{ $i['due']->format('d/m/Y') }}</td>
                    <td class="right">${{ number_format($i['principal'], 2) }}</td><td class="right">${{ number_format($i['interest'], 2) }}</td>
                    <td class="right">${{ number_format($i['iva'], 2) }}</td><td class="right">${{ number_format($i['amount'], 2) }}</td><td>{{ $i['status'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Condiciones del crédito</h2>
    <table>
        <tr>
            <td style="width: 33%"><span class="muted">Tasa de interés ordinaria anual fija</span><br><strong>{{ number_format($annualRate, 2) }}%</strong> sin IVA</td>
            <td style="width: 33%"><span class="muted">Tasa de interés moratoria anual</span><br><strong>{{ number_format($moratoryRate, 2) }}%</strong> sin IVA</td>
            <td><span class="muted">CAT (Costo Anual Total)</span><br><strong>{{ number_format($cat, 1) }}%</strong> {{ $catWithoutVat ? 'sin IVA' : 'con IVA' }}, para fines informativos y de comparación</td>
        </tr>
        <tr>
            <td><span class="muted">Comisión por apertura</span><br><strong>{{ rtrim(rtrim(number_format($openingFeeRate, 2), '0'), '.') }} %</strong> del monto, más IVA</td>
            <td><span class="muted">Penalización por liquidación anticipada</span><br>
                @if ($earlyPayoffPenalty > 0)
                    <strong>{{ rtrim(rtrim(number_format($earlyPayoffPenalty, 2), '0'), '.') }} %</strong> del capital si se liquida antes de {{ $minForcedMonths }} meses
                @else
                    <strong>No aplica</strong>
                @endif
            </td>
            <td>
                <span class="muted">Saldo para liquidar a la fecha de emisión</span><br>
                @if ($payoff)
                    <strong>${{ number_format($payoff['total'], 2) }}</strong> (capital, interés devengado e IVA)
                @else
                    <strong>$0.00</strong> (crédito liquidado)
                @endif
            </td>
        </tr>
    </table>

    <div class="legal">
        <strong>Unidad Especializada de Atención a Usuarios (UNE).</strong>
        @if ($une['titular']) Titular: {{ $une['titular'] }}. @endif
        @if ($une['address']) Domicilio: {{ $une['address'] }}. @endif
        @if ($une['phone']) Teléfono: {{ $une['phone'] }}. @endif
        @if ($une['email']) Correo: {{ $une['email'] }}. @endif
        Horario: {{ $une['schedule'] }}.
        Si no estás de acuerdo con algún movimiento de este estado de cuenta, puedes presentar una aclaración en la UNE
        dentro de los 90 días naturales siguientes a la fecha de corte, o desde tu cuenta en el portal.
        <br><br>
        <strong>Comisión Nacional para la Protección y Defensa de los Usuarios de Servicios Financieros (CONDUSEF).</strong>
        Teléfono 55 5340 0999 · www.condusef.gob.mx · asesoria@condusef.gob.mx
        <br><br>
        Incumplir tus obligaciones te puede generar intereses moratorios y afectar tu historial crediticio.
        Este documento se generó electrónicamente y forma parte de tu expediente de crédito.
        Registro de Contratos de Adhesión (RECA): {{ $reca }}.
    </div>
</body>
</html>
