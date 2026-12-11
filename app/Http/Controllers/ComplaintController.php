<?php

namespace App\Http\Controllers;

use App\Http\Responses\JsonResponse;
use App\Mail\ComplaintAnswered;
use App\Mail\ComplaintReceived;
use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Loan;
use App\Services\AuditLogger;
use App\Support\BusinessDays;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unidad Especializada de Atención a Usuarios: consultas, reclamaciones y aclaraciones con folio y fecha límite
 * de respuesta en días hábiles. Una aclaración abierta suspende la cobranza del crédito.
 */
class ComplaintController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->input('status', 'abierta');
        $complaints = Complaint::with('loan:id,folio')
            ->when($status !== 'todas', fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'abierta' ? 'due_at' : 'received_at', $status === 'abierta' ? 'asc' : 'desc')
            ->limit(300)->get()
            ->map(fn (Complaint $c) => $this->present($c));

        $user = $request->user();

        return Inertia::render('Complaints/Index', [
            'complaints' => $complaints,
            'filters' => ['status' => $status],
            'counts' => [
                'open' => Complaint::where('status', 'abierta')->count(),
                'overdue' => Complaint::where('status', 'abierta')->whereDate('due_at', '<', today())->count(),
            ],
            'types' => Complaint::TYPES,
            'channels' => Complaint::CHANNELS,
            'resolutions' => Complaint::RESOLUTIONS,
            'canRespond' => $user->hasAnyRole(['Administrator', 'Gerente', 'Oficial de cumplimiento']),
            'responseDays' => (int) config('promas.une.response_business_days'),
        ]);
    }

    /** Alta por el equipo (teléfono, correo, oficina o turnada por CONDUSEF). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'loan_id' => 'nullable|integer|exists:loans,id',
            'name' => [Rule::requiredIf(! $request->filled('loan_id')), 'nullable', 'string', 'max:255'],
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'type' => ['required', Rule::in(array_keys(Complaint::TYPES))],
            'channel' => ['required', Rule::in(array_keys(Complaint::CHANNELS))],
            'description' => 'required|string|max:5000',
            'amount_claimed' => 'nullable|numeric|min:0',
            'received_at' => 'nullable|date|before_or_equal:today',
        ], [
            'name.required' => 'Captura el nombre de quien presenta la queja o indica el préstamo.',
            'description.required' => 'Describe la consulta, reclamación o aclaración.',
            'received_at.before_or_equal' => 'La fecha de recepción no puede ser futura.',
        ]);

        $loan = isset($data['loan_id']) ? Loan::with('customer')->find($data['loan_id']) : null;
        $complaint = $this->create($data + [
            'customer_id' => $loan?->customer_id,
            'name' => $data['name'] ?? $loan?->customer?->full_name,
            'email' => $data['email'] ?? $loan?->customer?->email,
            'phone' => $data['phone'] ?? $loan?->customer?->phone,
        ], $request->user()->id);

        return JsonResponse::success($this->present($complaint), "Se registró con el folio {$complaint->folio}. Fecha límite de respuesta: {$complaint->due_at->format('d/m/Y')}.");
    }

    /** Alta por el propio cliente desde su cuenta. */
    public function storeOwn(Request $request)
    {
        $customer = Customer::where('user_id', $request->user()->id)->first();
        abort_unless($customer, 403);

        $data = $request->validate([
            'loan_id' => ['nullable', 'integer', Rule::exists('loans', 'id')->where('customer_id', $customer->id)],
            'type' => ['required', Rule::in(array_keys(Complaint::TYPES))],
            'description' => 'required|string|min:10|max:5000',
            'amount_claimed' => 'nullable|numeric|min:0',
        ], [
            'loan_id.exists' => 'Ese crédito no es tuyo.',
            'description.required' => 'Cuéntanos qué pasó.',
            'description.min' => 'Cuéntanos con un poco más de detalle qué pasó.',
        ]);

        $complaint = $this->create($data + [
            'channel' => 'portal',
            'customer_id' => $customer->id,
            'name' => $customer->full_name,
            'email' => $customer->email,
            'phone' => $customer->phone,
        ], $request->user()->id);

        return JsonResponse::success($this->present($complaint), "Recibimos tu solicitud con el folio {$complaint->folio}. Te responderemos a más tardar el {$complaint->due_at->format('d/m/Y')}.");
    }

    public function respond(Request $request, Complaint $complaint)
    {
        if (! $complaint->isOpen()) {
            return JsonResponse::error('Esta queja ya fue respondida.', 409);
        }

        $data = $request->validate([
            'resolution' => ['required', Rule::in(array_keys(Complaint::RESOLUTIONS))],
            'response' => 'required|string|max:5000',
            'amount_refunded' => 'nullable|numeric|min:0',
        ], [
            'resolution.required' => 'Indica el sentido de la respuesta.',
            'response.required' => 'Escribe la respuesta que se le da al cliente.',
        ]);

        $complaint->forceFill($data + [
            'status' => 'respondida',
            'responded_at' => now(),
            'responded_by' => $request->user()->id,
        ])->save();

        AuditLogger::record('complaint.responded', $complaint, $complaint->loan_id, after: [
            'folio' => $complaint->folio,
            'resolution' => $complaint->resolution,
            'amount_refunded' => $complaint->amount_refunded,
            'on_time' => $complaint->responded_at->copy()->startOfDay()->lte($complaint->due_at),
        ]);

        // La respuesta se le hace llegar al cliente por escrito (correo); si no hay correo, el equipo la entrega por otro medio
        $notified = $this->notify($complaint, new ComplaintAnswered($complaint));
        if (! $notified) {
            return JsonResponse::success($this->present($complaint), "Se registró la respuesta del folio {$complaint->folio}. El cliente no tiene correo o no se pudo enviar: entrégale la respuesta por escrito.");
        }

        return JsonResponse::success($this->present($complaint), "Se registró la respuesta del folio {$complaint->folio}.");
    }

    /** Reporte trimestral (insumo para REUNE): todas las quejas recibidas en el trimestre. */
    public function export(Request $request): StreamedResponse
    {
        $request->validate(['year' => 'nullable|integer|min:2020|max:2100', 'quarter' => 'nullable|integer|min:1|max:4']);
        $year = (int) $request->input('year', now()->year);
        $quarter = (int) $request->input('quarter', now()->quarter);
        $from = Carbon::create($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
        $to = $from->copy()->addMonths(3)->subDay()->endOfDay();

        $rows = Complaint::with('loan:id,folio')->whereBetween('received_at', [$from, $to])->orderBy('received_at')->get();

        \App\Services\AuditLogger::record('data.exported', after: ['rows' => count($rows)], note: 'Quejas de la UNE (trimestral)');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Folio', 'Fecha de recepción', 'Tipo', 'Medio', 'Cliente', 'Crédito', 'Monto reclamado', 'Fecha límite', 'Estado', 'Fecha de respuesta', 'En plazo', 'Sentido', 'Monto abonado', 'Descripción']);
            foreach ($rows as $c) {
                fputcsv($out, [
                    $c->folio,
                    $c->received_at->format('Y-m-d'),
                    Complaint::TYPES[$c->type] ?? $c->type,
                    Complaint::CHANNELS[$c->channel] ?? $c->channel,
                    $c->name,
                    $c->loan ? ($c->loan->folio ?: sprintf('PRM-%06d', $c->loan->id)) : '',
                    $c->amount_claimed !== null ? number_format($c->amount_claimed, 2, '.', '') : '',
                    $c->due_at->format('Y-m-d'),
                    $c->status === 'abierta' ? 'Abierta' : 'Respondida',
                    $c->responded_at?->format('Y-m-d') ?? '',
                    $c->responded_at ? ($c->responded_at->startOfDay()->lte($c->due_at) ? 'Sí' : 'No') : '',
                    $c->resolution ? (Complaint::RESOLUTIONS[$c->resolution] ?? $c->resolution) : '',
                    $c->amount_refunded !== null ? number_format($c->amount_refunded, 2, '.', '') : '',
                    $c->description,
                ]);
            }
            fclose($out);
        }, "une-{$year}-T{$quarter}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function create(array $data, ?int $userId): Complaint
    {
        $received = isset($data['received_at']) ? Carbon::parse($data['received_at'])->setTimeFrom(now()) : now();

        $complaint = DB::transaction(fn () => Complaint::create([
            'folio' => Complaint::nextFolio(),
            'customer_id' => $data['customer_id'] ?? null,
            'loan_id' => $data['loan_id'] ?? null,
            'name' => $data['name'],
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'type' => $data['type'],
            'channel' => $data['channel'],
            'description' => $data['description'],
            'amount_claimed' => $data['amount_claimed'] ?? null,
            'received_at' => $received,
            'due_at' => BusinessDays::add($received, (int) config('promas.une.response_business_days'))->toDateString(),
            'status' => 'abierta',
            'created_by' => $userId,
        ]));

        AuditLogger::record('complaint.created', $complaint, $complaint->loan_id, after: [
            'folio' => $complaint->folio,
            'type' => $complaint->type,
            'channel' => $complaint->channel,
            'due_at' => $complaint->due_at->toDateString(),
        ]);

        // Acuse de recibo con folio y fecha límite (cláusula de aclaraciones del contrato)
        $this->notify($complaint, new ComplaintReceived($complaint));

        return $complaint;
    }

    /** Envía un correo al cliente de la queja; un fallo de correo no impide registrarla. */
    private function notify(Complaint $complaint, \Illuminate\Mail\Mailable $mail): bool
    {
        if (blank($complaint->email)) {
            return false;
        }

        try {
            Mail::to($complaint->email)->send($mail);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public static function present(Complaint $c): array
    {
        return [
            'id' => $c->id,
            'folio' => $c->folio,
            'loan_id' => $c->loan_id,
            'loan_folio' => $c->loan_id ? ($c->loan?->folio ?: sprintf('PRM-%06d', $c->loan_id)) : null,
            'name' => $c->name,
            'email' => $c->email,
            'phone' => $c->phone,
            'type' => $c->type,
            'channel' => $c->channel,
            'description' => $c->description,
            'amount_claimed' => $c->amount_claimed,
            'received_at' => $c->received_at->toIso8601String(),
            'due_at' => $c->due_at->toDateString(),
            'business_days_left' => $c->isOpen() ? $c->businessDaysLeft() : null,
            'status' => $c->status,
            'resolution' => $c->resolution,
            'response' => $c->response,
            'amount_refunded' => $c->amount_refunded,
            'responded_at' => $c->responded_at?->toIso8601String(),
        ];
    }
}
