<x-mail::message>
# Quejas por vencer

Estas consultas, reclamaciones o aclaraciones siguen abiertas y están cerca de su fecha límite de respuesta (o ya la pasaron).

<x-mail::table>
| Folio | Tipo | Cliente | Fecha límite | Días hábiles |
|:------|:-----|:--------|:-------------|-------------:|
@foreach ($complaints as $c)
| {{ $c->folio }} | {{ \App\Models\Complaint::TYPES[$c->type] ?? $c->type }} | {{ $c->name }} | {{ $c->due_at->format('d/m/Y') }} | {{ $c->businessDaysLeft() < 0 ? 'Vencida hace '.abs($c->businessDaysLeft()) : $c->businessDaysLeft() }} |
@endforeach
</x-mail::table>

<x-mail::button :url="$url">
Atender quejas
</x-mail::button>

{{ config('promas.name') }}
</x-mail::message>
