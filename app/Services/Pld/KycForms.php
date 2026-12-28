<?php

namespace App\Services\Pld;

use App\Models\Documentation;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PldMatch;
use App\Models\User;
use App\Models\WatchlistEntry;
use App\Services\Expediente;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Formatos de conocimiento del cliente (KYC) en PDF, con los datos del expediente:
 * - normal: identificación, domicilio, actividad e ingresos, perfil transaccional, PEP, propietario real, referencias,
 *   evaluación de riesgo y cotejo en listas, consentimientos y documentos del expediente; con declaración y firmas.
 * - reforzado: para clientes de riesgo alto; agrega las respuestas de la debida diligencia reforzada (Loan::pld_enhanced).
 *
 * Se pueden descargar en cualquier momento (para imprimir y firmar) y se guardan en el expediente al aprobar
 * (normal) y al registrar la debida diligencia reforzada (reforzado).
 */
class KycForms
{
    public const KINDS = [
        'normal' => 'Formato KYC',
        'reforzado' => 'Formato KYC reforzado',
    ];

    public const INTERVIEW_MODES = [
        'presencial' => 'Presencial',
        'videollamada' => 'Videollamada',
        'telefono' => 'Telefónica',
    ];

    public const RECOMMENDATIONS = [
        'favorable' => 'Favorable: se puede operar con el cliente',
        'desfavorable' => 'Desfavorable: no se recomienda operar con el cliente',
    ];

    public function pdf(Loan $loan, string $kind): string
    {
        $view = $kind === 'reforzado' ? 'pdf.kyc-enhanced' : 'pdf.kyc';

        return Pdf::loadView($view, $this->data($loan))->setPaper('letter')->output();
    }

    public function filename(Loan $loan, string $kind): string
    {
        return ($kind === 'reforzado' ? 'formato-kyc-reforzado-' : 'formato-kyc-').$this->folio($loan).'.pdf';
    }

    /** Genera el formato y lo guarda en el expediente; si ya había uno del mismo tipo lo reemplaza (con versión si está sellado). */
    public function store(Loan $loan, string $kind, ?int $userId = null): Documentation
    {
        $pdf = $this->pdf($loan, $kind);
        $path = "loans/{$loan->id}/kyc/".pathinfo($this->filename($loan, $kind), PATHINFO_FILENAME).'-'.now()->format('YmdHis').'.pdf';
        app(Expediente::class)->disk()->put($path, $pdf);

        $type = self::KINDS[$kind];
        $document = $loan->documentations()->where('type', $type)->latest('id')->first();
        if ($document) {
            $document->update(['path' => $path, 'name' => $type.' '.now()->format('d/m/Y')]);

            return $document;
        }

        return $loan->documentations()->create([
            'name' => $type.' '.now()->format('d/m/Y'),
            'type' => $type,
            'path' => $path,
            'uploaded_by' => $userId,
        ]);
    }

    public function data(Loan $loan): array
    {
        $loan->loadMissing(['customer.addresses', 'customer.employment', 'customer.references', 'documentations']);
        $customer = $loan->customer;
        $enhanced = (array) ($loan->pld_enhanced ?? []);

        $matches = PldMatch::where('customer_id', $customer->id)->latest('id')->get()->map(fn (PldMatch $m) => [
            'source' => WatchlistEntry::SOURCES[$m->source] ?? $m->source,
            'listed_name' => $m->listed_name,
            'subject' => $m->subject === 'propietario_real' ? 'Propietario real' : 'Cliente',
            'score' => $m->score,
            'status' => PldMatch::STATUSES[$m->status] ?? $m->status,
            'resolved_at' => $m->resolved_at,
        ]);

        return [
            'company' => config('promas'),
            'loan' => $loan,
            'customer' => $customer,
            'folio' => $this->folio($loan),
            'issuedAt' => now(),
            'address' => $customer->addresses->sortByDesc('id')->first(),
            'employment' => $customer->employment,
            'references' => $customer->references,
            'birth' => $this->birthFromCurp($customer->curp),
            'idDocument' => $loan->documentations->contains(fn ($d) => str_starts_with(mb_strtolower((string) $d->type), 'ine'))
                ? 'Credencial para votar (INE)' : null,
            'paymentMethod' => LoanPayment::METHODS[$customer->expected_payment_method] ?? $customer->expected_payment_method,
            'riskLevel' => PldRisk::LEVELS[$customer->risk_level] ?? null,
            'riskFactors' => (array) ($customer->risk_factors ?? []),
            'pldResult' => Loan::PLD_RESULTS[$loan->pld_result] ?? null,
            'matches' => $matches,
            'documents' => $loan->documentations->reject(fn ($d) => in_array($d->type, self::KINDS, true))->sortBy('id')->values(),
            'validator' => $loan->validated_by ? User::find($loan->validated_by)?->name : null,
            'enhanced' => $enhanced,
            'enhancedBy' => $loan->pld_reviewed_by ? User::find($loan->pld_reviewed_by)?->name : null,
            'enhancedAt' => $loan->pld_enhanced_at,
            'interviewModes' => self::INTERVIEW_MODES,
            'recommendations' => self::RECOMMENDATIONS,
            'extraDocuments' => app(PldRisk::class)->extraDocuments('alto'),
        ];
    }

    /** Claves de entidad federativa en la CURP (posiciones 12 y 13); NE = nacido en el extranjero. */
    public const CURP_ENTITIES = [
        'AS' => 'Aguascalientes', 'BC' => 'Baja California', 'BS' => 'Baja California Sur', 'CC' => 'Campeche',
        'CL' => 'Coahuila', 'CM' => 'Colima', 'CS' => 'Chiapas', 'CH' => 'Chihuahua', 'DF' => 'Ciudad de México',
        'DG' => 'Durango', 'GT' => 'Guanajuato', 'GR' => 'Guerrero', 'HG' => 'Hidalgo', 'JC' => 'Jalisco',
        'MC' => 'Estado de México', 'MN' => 'Michoacán', 'MS' => 'Morelos', 'NT' => 'Nayarit', 'NL' => 'Nuevo León',
        'OC' => 'Oaxaca', 'PL' => 'Puebla', 'QT' => 'Querétaro', 'QR' => 'Quintana Roo', 'SP' => 'San Luis Potosí',
        'SL' => 'Sinaloa', 'SR' => 'Sonora', 'TC' => 'Tabasco', 'TS' => 'Tamaulipas', 'TL' => 'Tlaxcala',
        'VZ' => 'Veracruz', 'YN' => 'Yucatán', 'ZS' => 'Zacatecas',
    ];

    /** Entidad, país de nacimiento y nacionalidad a partir de la CURP. */
    public function birthFromCurp(?string $curp): array
    {
        $code = strlen((string) $curp) === 18 ? strtoupper(substr($curp, 11, 2)) : null;
        if ($code === 'NE') {
            return ['entity' => 'Nacido en el extranjero', 'country' => 'Extranjero (confirmar)', 'nationality' => 'Confirmar con la identificación'];
        }
        if ($code && isset(self::CURP_ENTITIES[$code])) {
            return ['entity' => self::CURP_ENTITIES[$code], 'country' => 'México', 'nationality' => 'Mexicana'];
        }

        return ['entity' => null, 'country' => null, 'nationality' => null];
    }

    private function folio(Loan $loan): string
    {
        return $loan->folio ?: sprintf('PRM-%06d', $loan->id);
    }
}
