<?php

namespace App\Services\Pld;

use App\Models\Customer;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Actualización periódica del expediente de identificación: cada cliente con crédito vigente se revisa cada N meses
 * según su grado de riesgo (PldSettings::kyc_review_months). La fecha base es la última revisión o, si nunca se
 * ha revisado, el alta del cliente.
 */
class KycReviews
{
    public function __construct(private PldSettings $settings) {}

    public function lastReview(Customer $customer): Carbon
    {
        return Carbon::parse($customer->kyc_reviewed_at ?? $customer->created_at);
    }

    public function dueAt(Customer $customer): Carbon
    {
        return $this->lastReview($customer)->addMonthsNoOverflow($this->settings->reviewMonths($customer->risk_level));
    }

    /** @return Collection<int, array{customer: Customer, level: string, last: Carbon, due_at: Carbon}> */
    public function due(?Carbon $on = null): Collection
    {
        $on ??= now();
        $shortest = min(array_map('intval', $this->settings->get('kyc_review_months')));

        return Customer::query()
            ->whereHas('loans', fn ($q) => $q->whereNotNull('approved_at')->whereNull('reject_at')->whereNull('paid_at'))
            ->where(fn ($q) => $q->where('kyc_reviewed_at', '<=', $on->copy()->subMonthsNoOverflow($shortest))
                ->orWhere(fn ($q) => $q->whereNull('kyc_reviewed_at')->where('created_at', '<=', $on->copy()->subMonthsNoOverflow($shortest))))
            ->get()
            ->map(fn (Customer $c) => ['customer' => $c, 'level' => $c->risk_level ?: 'bajo', 'last' => $this->lastReview($c), 'due_at' => $this->dueAt($c)])
            ->filter(fn ($row) => $row['due_at']->lte($on))
            ->sortBy('due_at')
            ->values();
    }

    public function markReviewed(Customer $customer, int $userId, string $note): void
    {
        $before = $customer->kyc_reviewed_at?->toDateTimeString();
        $customer->forceFill(['kyc_reviewed_at' => now(), 'kyc_reviewed_by' => $userId])->saveQuietly();
        AuditLogger::record('pld.kyc_reviewed', $customer, $customer->loans()->latest('id')->value('id'),
            before: ['kyc_reviewed_at' => $before], after: ['kyc_reviewed_at' => now()->toDateTimeString()], note: $note);

        // Con los datos al día se recalcula el grado de riesgo
        app(PldRisk::class)->evaluate($customer);
    }
}
