<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Services\AuditLogger;
use App\Services\Pld\KycForms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Formatos de conocimiento del cliente (normal y reforzado): descarga y captura de la debida diligencia reforzada. */
class KycFormController extends Controller
{
    /** Roles que pueden capturar la debida diligencia reforzada. */
    public const ENHANCED_ROLES = ['Administrator', 'Analista de crédito', 'Gerente', 'Oficial de cumplimiento'];

    public function download($id, string $kind, KycForms $forms)
    {
        abort_unless(array_key_exists($kind, KycForms::KINDS), 404);
        $loan = Loan::with('customer')->findOrFail($id);
        AuditLogger::record('pld.kyc_form_downloaded', $loan->customer, $loan->id, note: KycForms::KINDS[$kind]);

        return response($forms->pdf($loan, $kind), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$forms->filename($loan, $kind).'"',
        ]);
    }

    public function storeEnhanced(Request $request, $id, KycForms $forms)
    {
        $loan = Loan::with('customer')->findOrFail($id);
        $customer = $loan->customer;

        if ($loan->approved_at || $loan->reject_at) {
            return new JsonResponse(['message' => 'La solicitud ya fue procesada: la debida diligencia reforzada ya no se puede modificar.'], 409);
        }

        $data = $request->validate([
            'interview_date' => 'required|date|before_or_equal:today',
            'interview_mode' => ['required', Rule::in(array_keys(KycForms::INTERVIEW_MODES))],
            'interview_place' => 'nullable|string|max:255',
            'relationship_purpose' => 'required|string|min:10|max:1000',
            'funds_origin_detail' => 'required|string|min:10|max:1000',
            'income_verified' => 'required|boolean',
            'income_verification' => 'required|string|min:5|max:1000',
            'home_visit' => 'required|boolean',
            'home_visit_date' => 'nullable|required_if:home_visit,true,1|date|before_or_equal:today',
            'home_visit_notes' => 'nullable|required_if:home_visit,true,1|string|max:1000',
            'references_checked' => 'required|boolean',
            'references_notes' => 'nullable|required_if:references_checked,true,1|string|max:1000',
            'pep_detail' => [Rule::requiredIf((bool) $customer->is_pep), 'nullable', 'string', 'min:10', 'max:1000'],
            'beneficial_owner_detail' => [Rule::requiredIf($customer->owner_is_self === false), 'nullable', 'string', 'min:10', 'max:1000'],
            'conclusion' => 'required|string|min:20|max:1000',
            'recommendation' => ['required', Rule::in(array_keys(KycForms::RECOMMENDATIONS))],
        ], [
            'interview_date.required' => 'Indica la fecha de la entrevista.',
            'interview_date.before_or_equal' => 'La entrevista no puede tener fecha futura.',
            'interview_mode.required' => 'Indica cómo fue la entrevista.',
            'relationship_purpose.required' => 'Describe el propósito de la relación con el cliente.',
            'relationship_purpose.min' => 'Describe el propósito con al menos 10 caracteres.',
            'funds_origin_detail.required' => 'Describe el origen de los recursos y cómo se comprobó.',
            'funds_origin_detail.min' => 'Describe el origen de los recursos con al menos 10 caracteres.',
            'income_verification.required' => 'Indica con qué documentos o medio se verificaron los ingresos (o por qué no se pudo).',
            'home_visit_date.required_if' => 'Indica la fecha de la visita.',
            'home_visit_notes.required_if' => 'Describe el resultado de la visita.',
            'references_notes.required_if' => 'Describe el resultado de la confirmación de referencias.',
            'pep_detail.required' => 'El cliente es PEP: describe el cargo, periodo, relación y origen de su patrimonio.',
            'beneficial_owner_detail.required' => 'Los recursos son de otra persona: describe cómo se identificó al propietario real y su relación con el cliente.',
            'conclusion.required' => 'Escribe la conclusión de la debida diligencia.',
            'conclusion.min' => 'La conclusión debe tener al menos 20 caracteres.',
            'recommendation.required' => 'Indica la recomendación.',
        ]);

        foreach (['income_verified', 'home_visit', 'references_checked'] as $flag) {
            $data[$flag] = (bool) $data[$flag];
        }
        if (! $data['home_visit']) {
            $data['home_visit_date'] = null;
        }

        $before = $loan->pld_enhanced;
        $loan->forceFill([
            'pld_enhanced' => $data,
            'pld_enhanced_at' => now(),
            'pld_review_note' => $data['conclusion'],
            'pld_reviewed_by' => $request->user()->id,
        ])->save();

        $document = $forms->store($loan->fresh('customer'), 'reforzado', $request->user()->id);
        AuditLogger::record('pld.enhanced_review', $loan, $loan->id, before: $before ? ['recommendation' => $before['recommendation'] ?? null] : null,
            after: ['recommendation' => $data['recommendation'], 'documentation_id' => $document->id], note: $data['conclusion']);

        return new JsonResponse([
            'message' => $data['recommendation'] === 'favorable'
                ? 'Se registró la debida diligencia reforzada y el formato quedó en el expediente.'
                : 'Se registró la debida diligencia con recomendación desfavorable: la solicitud no se podrá aprobar.',
            'enhanced' => $data,
            'enhanced_at' => $loan->pld_enhanced_at,
            'enhanced_by' => $request->user()->name,
            'document_id' => $document->id,
            'documents' => $loan->documentations()->whereIn('type', KycForms::KINDS)->get(['id', 'type', 'created_at', 'updated_at']),
        ]);
    }
}
