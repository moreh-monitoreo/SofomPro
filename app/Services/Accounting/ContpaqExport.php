<?php

namespace App\Services\Accounting;

/**
 * Archivo de pólizas para "Cargar pólizas" de CONTPAQi Contabilidad: texto de ancho fijo en Windows-1252.
 *
 * - P: fecha AAAAMMDD, tipo de póliza (1 ingreso, 2 egreso, 3 diario o lo configurado), número y concepto.
 * - M1: cuenta (31), referencia (31), 0 cargo / 1 abono, importe con 2 decimales (21), diario, importe en moneda
 *   extranjera y concepto del movimiento.
 *
 * Las posiciones son las de una exportación real de CONTPAQi Contabilidad 18.5; antes de usarlo en firme conviene
 * cargar un mes de prueba en una empresa de pruebas, porque otras versiones pueden variar.
 */
class ContpaqExport
{
    public function __construct(private AccountingSettings $settings) {}

    /** @param  iterable<array>  $entries  pólizas de {@see JournalBuilder::forMonth()} */
    public function txt(iterable $entries): string
    {
        $types = $this->settings->all()['contpaq'];
        $out = '';
        foreach ($entries as $entry) {
            $date = str_replace('-', '', $entry['date']);
            $number = (string) $entry['number'];
            // El número ocupa dos posiciones; si tiene más dígitos se recorre a la izquierda para no mover lo demás
            $numberField = str_repeat(' ', max(9 - max(strlen($number) - 2, 0), 0)).str_pad($number, 2);
            $out .= 'P  '.$date.'    '.($types[$entry['type']] ?? 3).$numberField.'1 0          '
                .$this->pad($entry['concept'], 100).' 11 0 0 '."\r\n";

            foreach ($entry['lines'] as $line) {
                $debit = round($line['debit'], 2);
                $credit = round($line['credit'], 2);
                if ($debit == 0 && $credit == 0) {
                    continue;
                }
                $amount = number_format($debit > 0 ? $debit : $credit, 2, '.', '');
                $out .= 'M1 '.$this->pad($line['account'], 31).$this->pad($line['reference'] ?? '', 31).($debit > 0 ? '0' : '1').' '
                    .str_pad($amount, 21).'0          0.0                  '.$this->pad($line['concept'] ?? '', 106)."\r\n";
            }
        }

        return mb_convert_encoding($out, 'Windows-1252', 'UTF-8');
    }

    /** Texto a lo ancho indicado: sin saltos de línea y recortado si no cabe. */
    private function pad(string $text, int $width): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        $text = mb_substr($text, 0, $width);

        return $text.str_repeat(' ', $width - mb_strlen($text));
    }
}
