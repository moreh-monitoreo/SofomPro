<x-mail::message>
# Expedientes con problemas de integridad

La verificación de expedientes encontró archivos que ya no coinciden con su huella original o que no están en el almacenamiento.
Los expedientes deben conservarse íntegros por el plazo legal: revisa qué pasó y recupera el archivo original del respaldo.

@if ($problems->isNotEmpty())
<x-mail::table>
| Préstamo | Documento | Problema |
|:---------|:----------|:---------|
@foreach ($problems->take(50) as $p)
| {{ $p['loan_id'] }} | {{ $p['name'] }} ({{ $p['kind'] }}) | {{ $p['status'] === 'missing' ? 'No se encuentra' : 'Fue modificado' }} |
@endforeach
</x-mail::table>
@endif

@if ($chains->isNotEmpty())
La cadena de sellos no coincide en los préstamos: {{ $chains->implode(', ') }}. Alguien modificó directamente los registros del expediente.
@endif

<x-mail::button :url="$auditUrl">
Ver la bitácora
</x-mail::button>

{{ config('promas.name') }}
</x-mail::message>
