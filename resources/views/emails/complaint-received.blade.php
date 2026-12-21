<x-mail::message>
# Hola, {{ $complaint->name }}

Recibimos tu **{{ mb_strtolower($type) }}** en la Unidad Especializada de Atención a Usuarios (UNE) de {{ config('promas.name') }}.

<x-mail::panel>
**Folio:** {{ $complaint->folio }}<br>
**Fecha de recepción:** {{ $complaint->received_at->format('d/m/Y H:i') }}<br>
**Fecha límite de respuesta:** {{ $complaint->due_at->format('d/m/Y') }}
</x-mail::panel>

Conserva este folio para dar seguimiento. Te responderemos por escrito a más tardar en la fecha indicada.
@if ($complaint->type === 'aclaracion')
Mientras tu aclaración esté en trámite no haremos gestiones de cobranza sobre ese crédito ni reportaremos como vencidas las cantidades en aclaración a las sociedades de información crediticia.
@endif

**Unidad Especializada (UNE)**
@if ($une['titular'])<br>Titular: {{ $une['titular'] }}@endif
@if ($une['phone'])<br>Teléfono: {{ $une['phone'] }}@endif
@if ($une['email'])<br>Correo: {{ $une['email'] }}@endif
@if ($une['address'])<br>Domicilio: {{ $une['address'] }}@endif
<br>Horario: {{ $une['schedule'] }}

Si no quedas conforme, puedes acudir a la CONDUSEF: 55 5340 0999 · www.condusef.gob.mx

{{ config('promas.name') }}
</x-mail::message>
