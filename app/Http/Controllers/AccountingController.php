<?php

namespace App\Http\Controllers;

use App\Models\JournalEntry;
use App\Services\Accounting\AccountingSettings;
use App\Services\Accounting\ContpaqExport;
use App\Services\Accounting\FinancialStatements;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contabilidad: pólizas del mes (automáticas de la operación más las manuales), balanza, estados financieros y
 * exportación a CONTPAQi. Por defecto muestra el último mes cerrado.
 */
class AccountingController extends Controller
{
    public function index(Request $request, FinancialStatements $statements, AccountingSettings $settings)
    {
        $month = $this->month($request);

        return Inertia::render('Reports/Accounting', [
            'month' => $month->format('Y-m'),
            'monthLabel' => $month->locale('es')->translatedFormat('F Y'),
            'closed' => $month->copy()->endOfMonth()->lt(today()),
            'entries' => $statements->entries($month),
            'trialBalance' => $statements->trialBalance($month, $month),
            'statements' => $statements->build($month),
            'accounts' => array_values($settings->accounts()),
            'types' => JournalEntry::TYPES,
            'status' => $settings->status(),
        ]);
    }

    public function exportContpaq(Request $request, FinancialStatements $statements, ContpaqExport $export)
    {
        $month = $this->month($request);
        $content = $export->txt($statements->entries($month));

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=windows-1252',
            'Content-Disposition' => 'attachment; filename="polizas-contpaqi-'.$month->format('Y-m').'.txt"',
        ]);
    }

    public function exportEntries(Request $request, FinancialStatements $statements, AccountingSettings $settings): StreamedResponse
    {
        $month = $this->month($request);
        $entries = $statements->entries($month);
        $accounts = $settings->accounts();
        $provisional = ! $settings->isValidated();

        return $this->csv('polizas-'.$month->format('Y-m').'.csv', function ($out) use ($entries, $accounts, $provisional) {
            if ($provisional) {
                fputcsv($out, ['CATÁLOGO DE CUENTAS PROVISIONAL, SIN VALIDAR POR CONTABILIDAD']);
            }
            fputcsv($out, ['Fecha', 'Tipo', 'Número', 'Concepto de la póliza', 'Cuenta', 'Nombre de la cuenta', 'Referencia', 'Cargo', 'Abono', 'Concepto del movimiento']);
            foreach ($entries as $e) {
                foreach ($e['lines'] as $l) {
                    fputcsv($out, [$e['date'], JournalEntry::TYPES[$e['type']] ?? $e['type'], $e['number'], $e['concept'], $l['account'],
                        $accounts[$l['account']]['name'] ?? '', $l['reference'], $this->money($l['debit']), $this->money($l['credit']), $l['concept']]);
                }
            }
        });
    }

    public function exportTrialBalance(Request $request, FinancialStatements $statements): StreamedResponse
    {
        $month = $this->month($request);
        $balance = $statements->trialBalance($month, $month);

        return $this->csv('balanza-'.$month->format('Y-m').'.csv', function ($out) use ($balance) {
            fputcsv($out, ['Cuenta', 'Nombre', 'Código agrupador SAT', 'Naturaleza', 'Saldo inicial', 'Cargos', 'Abonos', 'Saldo final']);
            foreach ($balance['rows'] as $r) {
                $sign = $r['nature'] === 'A' ? -1 : 1;
                fputcsv($out, [$r['code'], $r['name'], $r['sat_code'], $r['nature'] === 'A' ? 'Acreedora' : 'Deudora',
                    $this->money($sign * $r['opening']), $this->money($r['debit']), $this->money($r['credit']), $this->money($r['closing_by_nature'])]);
            }
            $t = $balance['totals'];
            fputcsv($out, ['', 'Totales', '', '', '', $this->money($t['debit']), $this->money($t['credit']), '']);
        });
    }

    public function exportStatements(Request $request, FinancialStatements $statements): StreamedResponse
    {
        $month = $this->month($request);
        $s = $statements->build($month);

        return $this->csv('estados-financieros-'.$month->format('Y-m').'.csv', function ($out) use ($s) {
            $bs = $s['balance_sheet'];
            fputcsv($out, ['Estado de situación financiera al cierre de '.$s['label']]);
            foreach (['assets' => 'Activo', 'liabilities' => 'Pasivo', 'equity' => 'Capital contable'] as $key => $title) {
                fputcsv($out, [$title]);
                foreach ($bs[$key] as $line) {
                    fputcsv($out, ['  '.$line['line'], $this->money($line['amount'])]);
                }
            }
            fputcsv($out, ['Total activo', $this->money($bs['total_assets'])]);
            fputcsv($out, ['Total pasivo y capital', $this->money($bs['total_liabilities'] + $bs['total_equity'])]);
            fputcsv($out, []);
            fputcsv($out, ['Estado de resultados', 'Mes', 'Ejercicio']);
            foreach (['income' => 'Ingresos', 'expenses' => 'Gastos'] as $key => $title) {
                fputcsv($out, [$title]);
                $month = collect($s['income_statement']['month'][$key])->keyBy('line');
                foreach ($s['income_statement']['year'][$key] as $line) {
                    fputcsv($out, ['  '.$line['line'], $this->money($month[$line['line']]['amount'] ?? 0), $this->money($line['amount'])]);
                }
            }
            fputcsv($out, ['Resultado neto', $this->money($s['income_statement']['month']['net']), $this->money($s['income_statement']['year']['net'])]);
        });
    }

    public function storeEntry(Request $request, AccountingSettings $settings)
    {
        $codes = array_keys($settings->accounts());
        $data = $request->validate([
            'date' => ['required', 'date'],
            'type' => ['required', Rule::in(array_keys(JournalEntry::TYPES))],
            'concept' => ['required', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.account' => ['required', Rule::in(array_map('strval', $codes))],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.reference' => ['nullable', 'string', 'max:30'],
            'lines.*.concept' => ['nullable', 'string', 'max:100'],
        ], [
            'lines.min' => 'La póliza necesita al menos dos movimientos.',
            'lines.*.account.in' => 'Elige una cuenta del catálogo.',
        ]);

        $errors = [];
        foreach ($data['lines'] as $i => $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);
            if (($debit > 0) === ($credit > 0)) {
                $errors["lines.{$i}.debit"] = 'Cada movimiento lleva cargo o abono, no los dos.';
            }
        }
        $difference = round(collect($data['lines'])->sum(fn ($l) => (float) ($l['debit'] ?? 0) - (float) ($l['credit'] ?? 0)), 2);
        if ($difference != 0) {
            $errors['lines'] = 'Los cargos y los abonos no cuadran (diferencia de $'.number_format(abs($difference), 2).').';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $entry = DB::transaction(function () use ($data, $request) {
            $entry = JournalEntry::create(['date' => $data['date'], 'type' => $data['type'], 'concept' => $data['concept'], 'created_by' => $request->user()->id]);
            foreach ($data['lines'] as $line) {
                $entry->lines()->create([
                    'account' => $line['account'],
                    'debit' => round((float) ($line['debit'] ?? 0), 2),
                    'credit' => round((float) ($line['credit'] ?? 0), 2),
                    'reference' => $line['reference'] ?? null,
                    'concept' => $line['concept'] ?? null,
                ]);
            }

            return $entry;
        });
        AuditLogger::record('journal_entry.created', $entry, null, null, $entry->load('lines')->toArray(), $entry->concept);

        return back()->with('success', 'Póliza registrada.');
    }

    public function destroyEntry(JournalEntry $entry)
    {
        $before = $entry->load('lines')->toArray();
        $entry->delete();
        AuditLogger::record('journal_entry.deleted', $entry, null, $before, null, $entry->concept);

        return back()->with('success', 'Póliza eliminada.');
    }

    /** Mes pedido (AAAA-MM) o, por defecto, el último mes cerrado. */
    private function month(Request $request): Carbon
    {
        $data = $request->validate(['month' => 'nullable|date_format:Y-m']);

        return isset($data['month'])
            ? Carbon::createFromFormat('!Y-m', $data['month'])
            : today()->subMonthNoOverflow()->startOfMonth();
    }

    private function csv(string $name, callable $write): StreamedResponse
    {
        return response()->streamDownload(function () use ($write) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $write($out);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
