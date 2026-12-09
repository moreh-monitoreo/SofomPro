<?php

namespace App\Services\Cfdi;

use App\Models\Invoice;

/** Proveedor de timbrado (PAC). */
interface Pac
{
    /** ¿Tiene lo necesario para timbrar? */
    public function configured(): bool;

    /** @return list<string> lo que falta configurar, en palabras para el equipo */
    public function missing(): array;

    /**
     * Timbra la factura.
     *
     * @return array{uuid: ?string, pac_id: ?string, xml: ?string, pdf: ?string}
     */
    public function stamp(Invoice $invoice): array;

    /** Cancela ante el SAT una factura timbrada (motivo 02: comprobante con errores sin relación). */
    public function cancel(Invoice $invoice): void;
}
