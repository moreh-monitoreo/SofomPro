<?php

namespace App\Http\Controllers;

use App\Http\Responses\JsonResponse;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\AuditLogger;
use App\Services\Cfdi\Invoicing;
use App\Services\Expediente;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Facturación (CFDI): bandeja de facturas, timbrado con el PAC (FacturaCenter o Facturapi) y datos fiscales de los clientes. */
class InvoiceController extends Controller
{
    public function index(Request $request, Invoicing $invoicing)
    {
        $status = $request->input('status', 'todas');
        $invoices = Invoice::with('loan:id,folio', 'customer:id,name,second_name,last_name,maiden_name')
            ->when($status !== 'todas', fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(300)->get()
            ->map(fn (Invoice $i) => [
                'id' => $i->id,
                'kind' => $i->kind,
                'created_at' => $i->created_at->toIso8601String(),
                'period' => $i->period?->format('Y-m'),
                'loan_id' => $i->loan_id,
                'loan_folio' => $i->loan_id ? ($i->loan?->folio ?: sprintf('PRM-%06d', $i->loan_id)) : null,
                'receiver' => $i->receiver,
                'concepts' => $i->concepts,
                'subtotal' => $i->subtotal,
                'iva' => $i->iva,
                'total' => $i->total,
                'status' => $i->status,
                'uuid' => $i->uuid,
                'error' => $i->error,
                'has_pdf' => (bool) $i->pdf_path,
                'has_xml' => (bool) $i->xml_path,
            ]);

        return Inertia::render('Invoices/Index', [
            'invoices' => $invoices,
            'filters' => ['status' => $status],
            'statuses' => Invoice::STATUSES,
            'counts' => Invoice::selectRaw('status, count(*) as n, sum(total) as total')->groupBy('status')->get()->keyBy('status'),
            'ready' => $invoicing->ready(),
            'missing' => $invoicing->missing(),
            'pac' => $invoicing->pacName(),
            'testMode' => $invoicing->pacName() === 'FacturaCenter' && (bool) config('promas.cfdi.facturacenter_test'),
        ]);
    }

    /** Botón "Timbrar pendientes". */
    public function process(Invoicing $invoicing)
    {
        if (! $invoicing->ready()) {
            return JsonResponse::error('El timbrado aún no está configurado: las facturas siguen por timbrar.', 422);
        }
        $r = $invoicing->process(200);

        return JsonResponse::success($r, "Timbradas: {$r['stamped']}. Con error: {$r['failed']}. Canceladas: {$r['cancelled']}.");
    }

    public function retry(Invoice $invoice, Invoicing $invoicing)
    {
        if (! in_array($invoice->status, ['por_timbrar', 'error'], true)) {
            return JsonResponse::error('Solo se timbran facturas pendientes o con error.', 409);
        }
        if (! $invoicing->ready()) {
            return JsonResponse::error('El timbrado aún no está configurado.', 422);
        }

        return $invoicing->stamp($invoice)
            ? JsonResponse::success(['uuid' => $invoice->fresh()->uuid], 'Factura timbrada.')
            : JsonResponse::error('No se pudo timbrar: '.$invoice->fresh()->error, 422);
    }

    public function download(Request $request, Invoice $invoice, string $format, Expediente $expediente)
    {
        abort_unless(in_array($format, ['pdf', 'xml'], true), 404);
        $user = $request->user();
        abort_unless($user->isStaff() || ($invoice->customer && $invoice->customer->user_id === $user->id), 403);
        $path = $invoice->{"{$format}_path"};
        abort_unless($path && $expediente->disk()->exists($path), 404, 'La factura no tiene ese archivo.');
        AuditLogger::record('invoice.downloaded', $invoice, $invoice->loan_id, note: strtoupper($format));

        return response($expediente->disk()->get($path), 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/xml',
            'Content-Disposition' => 'attachment; filename="factura-'.($invoice->uuid ?: $invoice->id).".{$format}\"",
        ]);
    }

    /** Datos fiscales del cliente: los captura el equipo o el propio cliente. */
    public function updateFiscal(Request $request, Customer $customer)
    {
        $user = $request->user();
        abort_unless($user->isStaff() || $customer->user_id === $user->id, 403);

        $data = $request->validate([
            'wants_invoice' => 'required|boolean',
            'tax_name' => 'nullable|required_if:wants_invoice,true,1|string|max:255',
            'tax_regime' => ['nullable', 'required_if:wants_invoice,true,1', Rule::in(array_keys(Invoice::REGIMES))],
            'tax_zip' => 'nullable|required_if:wants_invoice,true,1|digits:5',
            'cfdi_use' => ['nullable', 'required_if:wants_invoice,true,1', Rule::in(array_keys(Invoice::USES))],
        ], [
            'tax_name.required_if' => 'Escribe el nombre como aparece en la constancia de situación fiscal.',
            'tax_regime.required_if' => 'Selecciona el régimen fiscal.',
            'tax_zip.required_if' => 'Escribe el código postal del domicilio fiscal.',
            'tax_zip.digits' => 'El código postal debe tener 5 dígitos.',
            'cfdi_use.required_if' => 'Selecciona el uso del CFDI.',
        ]);
        if ($data['wants_invoice'] && blank($customer->rfc)) {
            return JsonResponse::error('El cliente no tiene RFC registrado.', 422);
        }

        $before = $customer->only(array_keys($data));
        $customer->forceFill($data)->save();
        AuditLogger::record('customer.fiscal_updated', $customer, null, before: $before, after: $customer->only(array_keys($data)));

        return JsonResponse::success($customer->only(array_keys($data)), $data['wants_invoice']
            ? 'Datos fiscales guardados: los próximos pagos se facturarán a este RFC.'
            : 'Listo: los pagos no se facturarán a nombre del cliente.');
    }
}
