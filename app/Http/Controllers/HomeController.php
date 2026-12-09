<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Services\LoanPortfolio;
use Carbon\Carbon;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function index(LoanPortfolio $portfolio)
    {
        $user = auth()->user();

        $isStaff = $user->isStaff();

        // El personal ve solo el resumen del equipo; "Mis préstamos" es del portal del cliente
        $loans = $isStaff ? collect() : Loan::with('payment.details')
            ->whereHas('customer', fn ($query) => $query->where('user_id', $user->id))
            ->latest('id')
            ->get()
            ->map(fn (Loan $loan) => [
                'id' => $loan->id,
                'customer_id' => $loan->customer_id,
                'folio' => $loan->folio ?: sprintf('PRM-%06d', $loan->id),
                'type' => $loan->type,
                'amount' => $loan->amount,
                'term' => $loan->term,
                'purpose' => $loan->purpose,
                'approved_at' => $this->date($loan->approved_at),
                'start_at' => $this->date($loan->start_at),
                'paid_at' => $this->date($loan->paid_at),
                'summary' => $portfolio->summary($loan),
                'statements' => $loan->statements()->orderByDesc('period_start')->limit(12)->get()
                    ->map(fn ($s) => ['id' => $s->id, 'label' => $s->label()])->values(),
            ]);

        $customer = $isStaff ? null : \App\Models\Customer::where('user_id', $user->id)->first();

        return Inertia::render('Dashboard', [
            'loans' => $loans,
            'complaints' => $customer
                ? \App\Models\Complaint::where('customer_id', $customer->id)->latest('id')->limit(20)->get()
                    ->map(fn ($c) => ComplaintController::present($c))->values()
                : [],
            'complaintTypes' => $customer ? \App\Models\Complaint::TYPES : [],
            'fiscal' => $customer ? [
                'customer' => $customer->only(['id', 'rfc', 'wants_invoice', 'tax_name', 'tax_regime', 'tax_zip', 'cfdi_use']),
                'regimes' => \App\Models\Invoice::REGIMES,
                'uses' => \App\Models\Invoice::USES,
                'invoices' => \App\Models\Invoice::where('customer_id', $customer->id)->where('status', 'timbrada')->latest('id')->limit(24)->get()
                    ->map(fn ($i) => ['id' => $i->id, 'date' => $i->stamped_at?->format('d/m/Y'), 'total' => $i->total, 'has_pdf' => (bool) $i->pdf_path, 'has_xml' => (bool) $i->xml_path])->values(),
            ] : null,
            'une' => $customer ? collect(config('promas.une'))->only(['phone', 'email', 'schedule']) : null,
            'staff' => $isStaff ? $this->staffMetrics($portfolio) : null,
            'message' => session('message'),
        ]);
    }

    private function date($value): ?string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : null;
    }

    /** Resumen para el equipo: solicitudes por atender y cartera en mora. */
    private function staffMetrics(LoanPortfolio $portfolio): array
    {
        $overdue = Loan::with('payment.details')->overdue()->get()->map(fn (Loan $loan) => $portfolio->summary($loan));

        return [
            'received' => Loan::stage('received')->count(),
            'in_validation' => Loan::stage('in_validation')->count(),
            'validated' => Loan::stage('validated')->count(),
            'incomplete' => Loan::stage('incomplete')->count(),
            'approved' => Loan::stage('approved')->count(),
            'overdue_clients' => $overdue->count(),
            'overdue_amount' => round($overdue->sum('overdue_amount'), 2),
        ];
    }
}
