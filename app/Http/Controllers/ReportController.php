<?php

namespace App\Http\Controllers;

use App\Services\PortfolioReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reportes para Gerencia y Administración; el periodo por defecto son los últimos 12 meses. */
class ReportController extends Controller
{
    public function index(Request $request, PortfolioReport $report)
    {
        $filters = $request->validate([
            'from' => 'nullable|date_format:Y-m',
            'to' => 'nullable|date_format:Y-m|after_or_equal:from',
        ], [
            'to.after_or_equal' => 'El mes final no puede ser anterior al inicial.',
        ]);

        $to = isset($filters['to']) ? Carbon::createFromFormat('!Y-m', $filters['to'])->endOfMonth() : today()->endOfMonth();
        $from = isset($filters['from']) ? Carbon::createFromFormat('!Y-m', $filters['from']) : $to->copy()->subMonths(11)->startOfMonth();

        // Más de 36 meses vuelve ilegible la gráfica; se recorta desde el inicio
        if ($from->diffInMonths($to) > 36) {
            $from = $to->copy()->subMonths(35)->startOfMonth();
        }

        return Inertia::render('Reports/Index', [
            'report' => $report->build($from, $to),
            'filters' => ['from' => $from->format('Y-m'), 'to' => $to->format('Y-m')],
            'buckets' => PortfolioReport::BUCKETS,
        ]);
    }

    /** Detalle por préstamo de la cartera por antigüedad, en CSV para Excel. */
    /**
     * Foto de cartera de un mes, base del reporte a Buró o Círculo de Crédito. Si el mes ya cerró y aún no tiene
     * foto, la toma en ese momento; el formato oficial de la sociedad se genera a partir de estos datos al afiliarse.
     */
    public function exportCreditReport(Request $request, \App\Services\CreditReportSnapshots $snapshots): StreamedResponse
    {
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        $period = Carbon::createFromFormat('!Y-m', $data['period']);
        if ($period->copy()->endOfMonth()->isPast()) {
            $snapshots->capture($period);
        }

        $rows = \App\Models\CreditReportSnapshot::with('loan:id,folio')->whereDate('period', $period)->orderBy('loan_id')->get();

        \App\Services\AuditLogger::record('data.exported', after: ['rows' => count($rows)], note: 'Base mensual para Buró o Círculo de Crédito');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Periodo', 'Crédito', 'Nombre', 'Segundo nombre', 'Apellido paterno', 'Apellido materno', 'RFC', 'CURP', 'Nacimiento',
                'Domicilio', 'Colonia', 'Municipio', 'Estado', 'C.P.', 'Estatus', 'Fecha de apertura', 'Monto del crédito', 'Pago mensual', 'Número de pagos',
                'Saldo actual', 'Saldo vencido', 'Pagos vencidos', 'Días de atraso', 'MOP', 'Último pago', 'Fecha de cierre', 'En aclaración']);
            foreach ($rows as $r) {
                $b = $r->borrower;
                $a = $b['address'] ?? [];
                fputcsv($out, [
                    $r->period->format('Y-m'), $r->loan?->folio ?: sprintf('PRM-%06d', $r->loan_id),
                    $b['name'] ?? '', $b['second_name'] ?? '', $b['last_name'] ?? '', $b['maiden_name'] ?? '', $b['rfc'] ?? '', $b['curp'] ?? '', $b['birthday'] ?? '',
                    $a['street'] ?? '', $a['suburb'] ?? '', $a['municipality'] ?? '', $a['state'] ?? '', $a['postal_code'] ?? '',
                    $r->account_status, $r->opened_at->toDateString(), number_format($r->credit_amount, 2, '.', ''), number_format($r->installment_amount, 2, '.', ''),
                    $r->installments_total, number_format($r->current_balance, 2, '.', ''), number_format($r->past_due_amount, 2, '.', ''),
                    $r->past_due_installments, $r->days_past_due, $r->mop, $r->last_payment_at?->toDateString(), $r->closed_at?->toDateString(),
                    $r->in_clarification ? 'Sí' : 'No',
                ]);
            }
            fclose($out);
        }, 'cartera-sic-'.$period->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportAging(PortfolioReport $report): StreamedResponse
    {
        $rows = $report->aging()['rows'];

        \App\Services\AuditLogger::record('data.exported', after: ['rows' => count($rows)], note: 'Antigüedad de saldos de la cartera');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Préstamo', 'Cliente', 'Producto', 'Monto otorgado', 'Saldo de capital', 'Monto vencido', 'Moratorios con IVA', 'Días de atraso', 'Tramo']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['loan_id'], $row['customer'], $row['type'],
                    number_format($row['amount'], 2, '.', ''), number_format($row['principal_balance'], 2, '.', ''),
                    number_format($row['overdue_amount'], 2, '.', ''), number_format($row['moratory_amount'], 2, '.', ''),
                    $row['days_overdue'], PortfolioReport::BUCKETS[$row['bucket']],
                ]);
            }
            fclose($out);
        }, 'cartera-por-antiguedad-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
