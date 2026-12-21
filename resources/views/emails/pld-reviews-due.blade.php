<x-mail::message>
# Pendientes de cumplimiento

@if ($due->count())
## Expedientes por actualizar

Estos clientes tienen crédito vigente y ya pasó el plazo para revisar y actualizar su expediente de identificación según su grado de riesgo.

<x-mail::table>
| Cliente | Riesgo | Última revisión | Tocaba el |
|:--------|:-------|:----------------|:----------|
@foreach ($due as $row)
| {{ $row['customer']->full_name }} | {{ \App\Services\Pld\PldRisk::LEVELS[$row['level']] ?? $row['level'] }} | {{ $row['last']->format('d/m/Y') }} | {{ $row['due_at']->format('d/m/Y') }} |
@endforeach
</x-mail::table>

<x-mail::button :url="$url">
Revisar expedientes
</x-mail::button>
@endif

@if ($notices)
## Cambios del comité sin avisar a la autoridad

<x-mail::table>
| Integrante | Cambio | Fecha | Avisar a más tardar |
|:-----------|:-------|:------|:--------------------|
@foreach ($notices as $n)
| {{ $n['member']->name }} ({{ \App\Models\ComplianceCommitteeMember::ROLES[$n['member']->role] ?? $n['member']->role }}) | {{ ucfirst($n['change']) }} | {{ $n['date']->format('d/m/Y') }} | {{ $n['due_at']->format('d/m/Y') }}{{ $n['due_at']->isPast() ? ' (vencido)' : '' }} |
@endforeach
</x-mail::table>

<x-mail::button :url="$committeeUrl">
Ver comité
</x-mail::button>
@endif

{{ config('promas.name') }}
</x-mail::message>
