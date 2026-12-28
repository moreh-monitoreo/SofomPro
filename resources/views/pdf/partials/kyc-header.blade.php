<table>
    <tr>
        <td style="width: 55%">
            <h1>{{ $company['name'] }}</h1>
            @if ($company['legal_name'])<div><strong>{{ $company['legal_name'] }}</strong></div>@endif
            @if ($company['rfc'])<div>RFC: {{ $company['rfc'] }}</div>@endif
            @if ($company['address'])<div>{{ $company['address'] }}</div>@endif
        </td>
        <td class="right">
            <div style="font-size: 11px; font-weight: bold;">{{ $formTitle }}</div>
            <div>Crédito: <strong>{{ $folio }}</strong></div>
            <div>Cliente: {{ $customer->full_name }}</div>
            <div class="muted">Emitido el {{ $issuedAt->format('d/m/Y H:i') }}</div>
        </td>
    </tr>
</table>
