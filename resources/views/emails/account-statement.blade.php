<x-mail::message>
# Hola, {{ $customer?->name }}

Te enviamos el estado de cuenta de tu crédito correspondiente a **{{ $label }}**.

- Pagos del periodo: **${{ number_format($totals['paid_total'], 2) }}**
- Saldo de capital al corte: **${{ number_format($totals['principal_end'], 2) }}**
@if ($totals['overdue'] > 0)
- Adeudo vencido: **${{ number_format($totals['overdue'], 2) }}**
@endif

El detalle está en el PDF adjunto y también lo puedes descargar desde tu cuenta.
Si no estás de acuerdo con algún movimiento, puedes presentar una aclaración desde tu cuenta dentro de los 90 días naturales siguientes a la fecha de corte.

<x-mail::button :url="$url">
Ir a mi cuenta
</x-mail::button>

{{ config('promas.name') }}
</x-mail::message>
