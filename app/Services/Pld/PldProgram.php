<?php

namespace App\Services\Pld;

use App\Models\PldDocument;
use App\Models\PldTraining;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Programa de cumplimiento de PLD: capacitación anual del personal y documentos vigentes (manual, metodología de
 * riesgo, auditoría e informes), con lo que falta o ya toca revisar.
 */
class PldProgram
{
    /** Personal activo del equipo que este año no ha aprobado ninguna capacitación de PLD. */
    public function staffWithoutTraining(?int $year = null): Collection
    {
        $year ??= now()->year;
        $trained = PldTraining::whereYear('held_at', $year)->with(['users' => fn ($q) => $q->wherePivot('passed', true)])->get()
            ->flatMap(fn ($t) => $t->users->pluck('id'))->unique()->all();

        return User::whereHas('roles', fn ($q) => $q->whereIn('name', User::STAFF_ROLES))
            ->whereNull('deactivated_at')->whereNotIn('id', $trained)->orderBy('name')->get(['id', 'name', 'email']);
    }

    /**
     * Versión vigente de cada tipo de documento y si falta o ya pasó su plazo de revisión.
     *
     * @return list<array{type: string, label: string, current: ?PldDocument, status: string, review_at: ?string}>
     */
    public function documentsStatus(): array
    {
        $status = [];
        foreach (PldDocument::REVIEW_MONTHS as $type => $months) {
            $current = PldDocument::where('type', $type)->latest('approved_at')->latest('id')->first();
            $reviewAt = $current?->approved_at->copy()->addMonthsNoOverflow($months);
            $status[] = [
                'type' => $type,
                'label' => PldDocument::TYPES[$type],
                'current' => $current,
                'status' => ! $current ? 'falta' : ($reviewAt->isPast() ? 'revisar' : 'vigente'),
                'review_at' => $reviewAt?->toDateString(),
            ];
        }

        return $status;
    }
}
