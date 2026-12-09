<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Factura {{ $comprobante['Serie'] ?? '' }}{{ $comprobante['Folio'] ?? '' }}</title>
    <style>
        @page { margin: 32px 38px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #2d3133; }
        h1 { font-size: 16px; margin: 0; color: #ff5a0a; }
        h2 { font-size: 10px; margin: 12px 0 4px; text-transform: uppercase; color: #555; border-bottom: 1px solid #ddd; padding-bottom: 2px; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 3px 4px; vertical-align: top; text-align: left; }
        th { font-size: 8.5px; color: #777; text-transform: uppercase; border-bottom: 1px solid #ddd; }
        .right { text-align: right; }
        .muted { color: #777; }
        .rows td { border-bottom: 1px solid #eee; }
        .total td { font-weight: bold; border-top: 2px solid #2d3133; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; font-size: 7px; word-break: break-all; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 60%">
                <h1>{{ $emisor['Nombre'] ?? '' }}</h1>
                <div>RFC: {{ $emisor['Rfc'] ?? '' }} · Régimen fiscal: {{ $emisor['RegimenFiscal'] ?? '' }}</div>
                <div>Lugar de expedición: C.P. {{ $comprobante['LugarExpedicion'] ?? '' }}</div>
            </td>
            <td class="right">
                <div class="muted">FACTURA (CFDI 4.0) · INGRESO</div>
                <div style="font-size: 14px; font-weight: bold;">{{ $comprobante['Serie'] ?? '' }} {{ $comprobante['Folio'] ?? '' }}</div>
                <div>Fecha: {{ str_replace('T', ' ', $comprobante['Fecha'] ?? '') }}</div>
                <div>Folio fiscal: <strong>{{ $timbre['UUID'] ?? '' }}</strong></div>
            </td>
        </tr>
    </table>

    <h2>Receptor</h2>
    <table>
        <tr>
            <td style="width: 60%"><strong>{{ $receptor['Nombre'] ?? '' }}</strong><br>RFC: {{ $receptor['Rfc'] ?? '' }}</td>
            <td>Régimen fiscal: {{ $receptor['RegimenFiscalReceptor'] ?? '' }}<br>C.P.: {{ $receptor['DomicilioFiscalReceptor'] ?? '' }} · Uso CFDI: {{ $receptor['UsoCFDI'] ?? '' }}</td>
        </tr>
    </table>

    <h2>Conceptos</h2>
    <table class="rows">
        <tr><th>Clave</th><th>Cant.</th><th>Unidad</th><th>Descripción</th><th class="right">Valor unitario</th><th class="right">Importe</th></tr>
        @foreach ($concepts as $c)
            <tr>
                <td>{{ $c['ClaveProdServ'] ?? '' }}</td><td>{{ $c['Cantidad'] ?? '' }}</td><td>{{ $c['ClaveUnidad'] ?? '' }}</td>
                <td>{{ $c['Descripcion'] ?? '' }}</td>
                <td class="right">${{ number_format((float) ($c['ValorUnitario'] ?? 0), 2) }}</td>
                <td class="right">${{ number_format((float) ($c['Importe'] ?? 0), 2) }}</td>
            </tr>
        @endforeach
        <tr><td colspan="5" class="right">Subtotal</td><td class="right">${{ number_format((float) ($comprobante['SubTotal'] ?? 0), 2) }}</td></tr>
        <tr><td colspan="5" class="right">IVA trasladado 16%</td><td class="right">${{ number_format((float) $iva, 2) }}</td></tr>
        <tr class="total"><td colspan="5" class="right">Total {{ $comprobante['Moneda'] ?? 'MXN' }}</td><td class="right">${{ number_format((float) ($comprobante['Total'] ?? 0), 2) }}</td></tr>
    </table>
    <p>Forma de pago: {{ $comprobante['FormaPago'] ?? '' }} · Método de pago: {{ $comprobante['MetodoPago'] ?? '' }} (pago en una sola exhibición)</p>

    <h2>Timbre fiscal</h2>
    <table>
        <tr>
            <td style="width: 140px"><img src="{{ $qr }}" style="width: 130px; height: 130px"></td>
            <td>
                <div>No. de certificado del emisor: {{ $comprobante['NoCertificado'] ?? '' }} · No. de certificado del SAT: {{ $timbre['NoCertificadoSAT'] ?? '' }}</div>
                <div>Fecha de certificación: {{ str_replace('T', ' ', $timbre['FechaTimbrado'] ?? '') }} · RFC del PAC: {{ $timbre['RfcProvCertif'] ?? '' }}</div>
                <div style="margin-top: 4px"><strong>Sello digital del CFDI:</strong></div>
                <div class="mono">{{ $comprobante['Sello'] ?? '' }}</div>
                <div style="margin-top: 4px"><strong>Sello digital del SAT:</strong></div>
                <div class="mono">{{ $timbre['SelloSAT'] ?? '' }}</div>
                <div style="margin-top: 4px"><strong>Cadena original del complemento de certificación digital del SAT:</strong></div>
                <div class="mono">{{ $cadenaTimbre }}</div>
            </td>
        </tr>
    </table>
    <p class="muted">Este documento es una representación impresa de un CFDI.</p>
</body>
</html>
