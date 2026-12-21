<x-mail::message>
# Hola, {{ $complaint->name }}

La Unidad Especializada de Atención a Usuarios (UNE) de {{ config('promas.name') }} respondió tu {{ mb_strtolower($type) }} con folio **{{ $complaint->folio }}**.

**Sentido de la respuesta:** {{ $resolution }}
@if ($complaint->amount_refunded)
<br>**Monto abonado a tu favor:** ${{ number_format($complaint->amount_refunded, 2) }}
@endif

<x-mail::panel>
{{ $complaint->response }}
</x-mail::panel>

Si no estás de acuerdo con esta respuesta, puedes acudir a la Comisión Nacional para la Protección y Defensa de los Usuarios de Servicios Financieros (CONDUSEF): 55 5340 0999 · www.condusef.gob.mx

@if ($une['phone'] || $une['email'])
Para cualquier duda sobre esta respuesta: {{ collect([$une['phone'], $une['email']])->filter()->implode(' · ') }}
@endif

{{ config('promas.name') }}
</x-mail::message>
