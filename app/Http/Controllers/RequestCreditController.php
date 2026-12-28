<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureRequestCreditOwner;
use App\Http\Responses\JsonResponse;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\PostalCode;
use App\Models\Status;
use App\Rules\Clabe;
use App\Rules\ClaveElector;
use App\Rules\Curp;
use App\Rules\Rfc;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class RequestCreditController extends Controller
{
    /** Documentos que el cliente debe subir en su solicitud: campo => tipo guardado en el expediente. */
    /** Formas de pago que el cliente puede declarar como habituales (perfil transaccional de PLD). */
    public const PROFILE_PAYMENT_METHODS = ['TRANSFERENCIA', 'DEPOSITO', 'EFECTIVO', 'STRIPE'];

    public const REQUIRED_DOCUMENTS = [
        'ine_front' => 'INE (frente)',
        'ine_back' => 'INE (reverso)',
        'proof_of_address' => 'Comprobante de domicilio',
        'bank_statement' => 'Estado de cuenta bancario',
    ];

    public function createcustomer(Request $request)
    {
        $request->merge([
            'curp' => strtoupper(trim((string) $request->curp)),
            'rfc' => strtoupper(trim((string) $request->rfc)),
            'ine_key' => strtoupper(preg_replace('/\s+/', '', (string) $request->ine_key)),
            'efirma_serial' => preg_replace('/\s+/', '', (string) $request->efirma_serial) ?: null,
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'gender' => 'required|string|in:Femenino,Masculino',
            'birthday' => 'required|date|before:-18 years',
            'curp' => ['required', 'string', new Curp],
            'rfc' => ['required', 'string', 'max:13', new Rfc],
            'ine_key' => ['bail', 'required', 'string', 'size:18', new ClaveElector($request->birthday)],
            'efirma_serial' => ['nullable', 'regex:/^\d{20}$/'],
            'email' => 'required|email|max:255',
            'phone' => ['required', 'regex:/^[0-9]{10}$/'],
            'accept_privacy' => 'accepted',
            'authorize_credit_check' => 'accepted',
        ], [
            'birthday.before' => 'Debes ser mayor de edad para solicitar un préstamo.',
            'ine_key.required' => 'Captura la clave de elector de tu INE.',
            'ine_key.size' => 'La clave de elector tiene 18 caracteres.',
            'efirma_serial.regex' => 'El número de serie de la e.firma tiene 20 dígitos (déjalo vacío si no tienes e.firma).',
            'accept_privacy.accepted' => 'Debes aceptar el Aviso de Privacidad para continuar.',
            'authorize_credit_check.accepted' => 'Debes autorizar la consulta en Sociedades de Información Crediticia para continuar.',
        ]);

        $existing = Customer::where('curp', $request->curp)->first();
        if ($existing && ($existing->user_id || $existing->loans()->whereNotNull('approved_at')->exists())) {
            return JsonResponse::error('Ya existe un registro con esa CURP. Inicia sesión en tu cuenta para solicitar otro préstamo o comunícate con nosotros.', 409);
        }

        $data = $request->only(['email', 'phone', 'name', 'second_name', 'last_name', 'maiden_name', 'gender', 'birthday', 'state', 'rfc', 'curp', 'ine_key', 'efirma_serial']);

        $status = Status::where('name', 'PROFILE REGISTERED')->firstOrFail();

        $data['country'] = 'Mexico';
        $data['status_id'] = $status->id;
        $data['privacy_accepted_at'] = now();
        $data['credit_check_authorized_at'] = now();
        $data['consent_version'] = config('promas.consent_version');
        $data['consent_ip'] = $request->ip();
        $data['consent_user_agent'] = mb_substr((string) $request->userAgent(), 0, 255);

        $customer = Customer::updateOrCreate(['curp' => $data['curp']], $data);
        $customer->status = $status;

        // Reutiliza la solicitud pendiente si el cliente regresa al primer paso
        $loan = Loan::where('customer_id', $customer->id)
            ->whereNull('approved_at')
            ->whereNull('reject_at')
            ->latest('id')
            ->first() ?? Loan::create(['customer_id' => $customer->id]);

        $customer->loan = $loan;

        $request->session()->put(EnsureRequestCreditOwner::SESSION_KEY, $customer->id);

        return JsonResponse::success($customer, $status->name, 201);
    }

    public function addaddress(Request $request, Customer $customer)
    {
        // Letras, dígitos, guiones, diagonal y espacios: 12-A, 4B, S/N, Depto 3
        $number = ['regex:/^[\pL\pN\s\-\/.#]+$/u', 'max:20'];
        // Con el catálogo de SEPOMEX cargado, municipio y estado salen del código postal y no de lo que se escriba
        $catalog = preg_match('/^\d{5}$/', (string) $request->postal_code) ? PostalCode::lookup($request->postal_code) : null;

        $request->validate([
            'street' => 'required|string|max:255',
            'outdoor_number' => ['required', ...$number],
            'interior_number' => ['nullable', ...$number],
            'suburb' => 'required|string|max:255',
            'postal_code' => 'required|digits:5',
            'municipality' => [$catalog ? 'nullable' : 'required', 'string', 'max:255'],
            'state' => [$catalog ? 'nullable' : 'required', 'string', 'max:255'],
            'years_living' => 'required|integer|min:0|max:99',
            'type' => 'required|string|max:50',
        ], [
            'outdoor_number.regex' => 'El número exterior solo admite letras, números, guiones y diagonal.',
            'interior_number.regex' => 'El número interior solo admite letras, números, guiones y diagonal.',
            'postal_code.digits' => 'El código postal debe tener 5 dígitos.',
            'municipality.required' => 'Escribe tu municipio o alcaldía.',
            'state.required' => 'Escribe tu estado.',
            '*.max' => 'Máximo :max caracteres.',
        ]);

        $status = Status::where('name', 'ADDRESS REGISTERED')->firstOrFail();
        $address = $customer->addresses()->updateOrCreate([],
            array_merge(
                $request->only(['street', 'interior_number', 'outdoor_number', 'suburb', 'postal_code', 'municipality', 'state', 'years_living', 'type']),
                $catalog ? ['municipality' => $catalog['municipality'], 'state' => $catalog['state']] : []
            )
        );

        $customer->status_id = $status->id;
        $customer->save();
        $customer->status = $status;

        return JsonResponse::success($customer, $status->name, 201);
    }

    public function updatecustomer(Request $request, Customer $customer)
    {
        $status = Status::where('name', $request->civil_status ? 'PROFILE COMPLETED' : 'PROFILE 2 REGISTERED')->firstOrFail();

        $customer->update(
            array_merge(
                ['status_id' => $status->id],
                $request->only([
                    'name', 'second_name', 'last_name', 'maiden_name', 'gender', 'birthday', 'state', 'civil_status', 'level_study', 'own_car', 'economic_dependents'
                ]),
                ['country' => 'Mexico']
            )
        );

        $customer->status = $status;

        return JsonResponse::success($customer, $status->name);
    }

    public function createemployment(Request $request, Customer $customer)
    {
        $request->validate([
            'type' => 'required|string|max:255',
            'area' => ['required', Rule::in(config('catalogs.work_areas'))],
            'main_activity' => ['required', Rule::in(config('catalogs.main_activities'))],
            'pld_activity' => ['required', Rule::in(config('catalogs.pld_activities'))],
            'seniority_working' => 'required|integer|min:0|max:80',
            'monthly_income' => 'required|numeric|min:0',
            'monthly_expenses' => 'required|numeric|min:0',
            'other_income' => 'nullable|numeric|min:0',
            'is_pep' => 'required|boolean',
            'pep_details' => 'nullable|required_if:is_pep,1,true|string|max:500',
            // Perfil transaccional (PLD)
            'funds_source' => ['required', Rule::in(config('catalogs.funds_sources'))],
            'owner_is_self' => 'required|boolean',
            'beneficial_owner' => 'nullable|required_if:owner_is_self,0,false|string|max:255',
            'expected_payment_method' => ['required', Rule::in(self::PROFILE_PAYMENT_METHODS)],
            'expected_monthly_operations' => 'required|integer|min:1|max:31',
            'expected_monthly_amount' => 'nullable|numeric|min:0',
        ], [
            'funds_source.required' => 'Indica de dónde saldrá el dinero para pagar el crédito.',
            'funds_source.in' => 'Selecciona una opción de la lista.',
            'owner_is_self.required' => 'Indica si los recursos con los que pagarás son tuyos.',
            'beneficial_owner.required_if' => 'Indica el nombre de la persona dueña de los recursos y su relación contigo.',
            'expected_payment_method.required' => 'Indica cómo pagarás normalmente.',
            'expected_payment_method.in' => 'Selecciona una forma de pago de la lista.',
            'expected_monthly_operations.required' => 'Indica cuántos pagos harás al mes.',
            'expected_monthly_operations.min' => 'Harás al menos un pago al mes.',
            'is_pep.required' => 'Indica si tú o un familiar cercano ocupa o ocupó un cargo público.',
            'pep_details.required_if' => 'Indica quién ocupa el cargo público y cuál es.',
            'type.required' => 'Selecciona tu situación laboral.',
            'area.required' => 'Selecciona tu área de trabajo.',
            'main_activity.required' => 'Selecciona tu actividad principal.',
            'pld_activity.required' => 'Indica si tu actividad se relaciona con alguno de los sectores de la lista.',
            'area.in' => 'Selecciona un área de la lista.',
            'main_activity.in' => 'Selecciona una actividad de la lista.',
            'pld_activity.in' => 'Selecciona una opción de la lista.',
            'seniority_working.required' => 'Captura tu antigüedad laboral en años.',
            'seniority_working.integer' => 'Los años de experiencia deben ser un número entero.',
            'seniority_working.max' => 'Los años de experiencia no pueden ser más de 80.',
            'monthly_income.required' => 'Captura tus ingresos mensuales.',
            'monthly_expenses.required' => 'Captura tus egresos mensuales.',
        ]);

        $status = Status::where('name', 'EMPLOYMENT REGISTERED')->firstOrFail();

        $customer->employment()->updateOrCreate([], [
            'type' => $request->type,
            'area' => $request->area,
            'main_activity' => $request->main_activity,
            'pld_activity' => $request->pld_activity,
            'company' => $request->company,
            'job' => $request->job,
            'seniority_working' => $request->seniority_working,
            'phone' => $request->phone,
            'imss' => $request->imss,
            'insurance_major_medical_expenses' => $request->insurance_major_medical_expenses,
            'monthly_income' => $request->monthly_income,
            'monthly_expenses' => $request->monthly_expenses,
            'other_income' => $request->other_income,
        ]);

        $customer->status_id = $status->id;
        // Declaración de persona políticamente expuesta (PLD)
        $customer->is_pep = $request->boolean('is_pep');
        $customer->pep_details = $customer->is_pep ? $request->pep_details : null;
        $customer->forceFill([
            'funds_source' => $request->funds_source,
            'owner_is_self' => $request->boolean('owner_is_self'),
            'beneficial_owner' => $request->boolean('owner_is_self') ? null : $request->beneficial_owner,
            'expected_payment_method' => $request->expected_payment_method,
            'expected_monthly_operations' => (int) $request->expected_monthly_operations,
            'expected_monthly_amount' => $request->filled('expected_monthly_amount') ? $request->expected_monthly_amount : null,
            'kyc_reviewed_at' => now(),
        ]);
        $customer->save();
        $customer->status = $status;

        return JsonResponse::success($customer, $status->name, 201);
    }

    public function updateemployment(Request $request, Customer $customer)
    {
        $request->validate([
            'monthly_income' => 'nullable|numeric|min:0',
            'monthly_expenses' => 'nullable|numeric|min:0',
            'other_income' => 'nullable|numeric|min:0',
        ]);

        $status = Status::where('name', 'EMPLOYMENT COMPLETED')->firstOrFail();

        $customer->employment()->update(
            $request->only(['company', 'job', 'seniority_working', 'phone', 'imss', 'insurance_major_medical_expenses', 'monthly_income', 'monthly_expenses', 'other_income'])
        );

        $customer->status_id = $status->id;
        $customer->save();
        $customer->status = $status;

        return JsonResponse::success($customer, $status->name);
    }

    public function storeloan(Request $request, Customer $customer)
    {
        // El producto se define igual que al guardar: con garantía solo si trae folio del plan funerario
        $type = $request->type === 'FUNERARIO' && $request->policy_folio ? 'FUNERARIO' : 'NORMAL';
        $product = LoanProduct::forType($type);

        if (! $product->active) {
            return JsonResponse::error('Este producto no está disponible por el momento.', 422);
        }

        // Mismos límites que el simulador público: monto entre mínimo y máximo, en múltiplos del incremento, y plazo dentro del rango
        $request->validate([
            'amount' => [
                'required', 'numeric', "min:{$product->min_amount}", "max:{$product->max_amount}",
                function ($attribute, $value, $fail) use ($product) {
                    if (fmod($value - $product->min_amount, max($product->amount_step, 1)) !== 0.0) {
                        $fail('El monto debe ser múltiplo de $'.number_format($product->amount_step).'.');
                    }
                },
            ],
            'term' => "required|integer|min:{$product->min_term}|max:{$product->max_term}",
            'purpose' => 'required|string',
            'purpose_description' => 'required|string',
            'policy_folio' => 'required_if:type,FUNERARIO|nullable|string|max:255',
        ], [
            'policy_folio.required_if' => 'El folio del plan funerario es requerido.',
            'amount.min' => 'El monto mínimo es de $'.number_format($product->min_amount).'.',
            'amount.max' => 'El monto máximo es de $'.number_format($product->max_amount).'.',
            'term.min' => "El plazo mínimo es de {$product->min_term} meses.",
            'term.max' => "El plazo máximo es de {$product->max_term} meses.",
        ]);

        $status = Status::where('name', 'LOAN CREATED')->firstOrFail();

        $loan = Loan::where('customer_id', $customer->id)->whereNull('approved_at')->whereNull('reject_at')->latest('id')->first();

        if(!$loan) {
            $loan = Loan::create([
                'customer_id' => $customer->id,
            ]);
        }

        $loan->update([
            'type' => $request->type === 'FUNERARIO' && $request->policy_folio ? 'FUNERARIO' : 'NORMAL',
            'policy_folio' => $request->policy_folio,
            'amount' => $request->amount,
            'purpose' => $request->purpose,
            'purpose_description' => $request->purpose_description,
            'term' => $request->term,
            // Lo que pide el cliente (viene del simulador o del formulario); el aprobador puede ajustarlo después
            'requested_amount' => $request->amount,
            'requested_term' => $request->term,
        ]);

        $customer->status_id = $status->id;
        $customer->save();


        return JsonResponse::success($loan, $status->name, 201);
    }

    /** Referencias personales y cuenta CLABE donde se deposita el crédito. */
    public function references(Request $request, Customer $customer)
    {
        $request->merge(['clabe' => preg_replace('/\s+/', '', (string) $request->clabe)]);

        $request->validate([
            'clabe' => ['required', new Clabe],
            'references' => 'required|array|min:2|max:3',
            'references.*.name' => 'required|string|max:255',
            'references.*.relationship' => 'required|string|max:60',
            'references.*.phone' => ['required', 'regex:/^[0-9]{10}$/'],
        ], [
            'clabe.required' => 'Captura la cuenta CLABE donde quieres recibir el dinero.',
            'references.required' => 'Agrega al menos dos referencias personales.',
            'references.min' => 'Agrega al menos dos referencias personales.',
            'references.*.name.required' => 'Escribe el nombre de la referencia #:position.',
            'references.*.relationship.required' => 'Indica la relación con la referencia #:position.',
            'references.*.phone.required' => 'Escribe el teléfono de la referencia #:position.',
            'references.*.phone.regex' => 'El teléfono de la referencia #:position debe tener 10 dígitos.',
        ]);

        $phones = collect($request->references)->pluck('phone');
        if ($phones->contains($customer->phone) || $phones->unique()->count() !== $phones->count()) {
            return JsonResponse::error('Cada referencia debe tener un teléfono distinto al tuyo y al de las demás referencias.', 422);
        }

        $customer->update(['clabe' => $request->clabe]);
        $customer->references()->delete();
        foreach ($request->references as $reference) {
            $customer->references()->create(collect($reference)->only(['name', 'relationship', 'phone'])->all());
        }

        return JsonResponse::success($customer->load('references'), 'REFERENCES REGISTERED', 201);
    }

    /** Documentos del solicitante (INE por ambos lados, comprobante de domicilio y estado de cuenta). */
    public function documents(Request $request, Customer $customer)
    {
        $rules = [];
        $messages = [];
        foreach (self::REQUIRED_DOCUMENTS as $field => $label) {
            $rules[$field] = 'required|file|mimes:pdf,jpg,jpeg,png|max:5120';
            $messages["{$field}.required"] = "Falta subir: {$label}.";
            $messages["{$field}.mimes"] = "{$label} debe ser PDF, JPG o PNG.";
            $messages["{$field}.max"] = "{$label} pesa más de 5 MB.";
            $messages["{$field}.uploaded"] = "{$label} no se pudo subir; revisa que no pese más de 5 MB.";
        }
        $request->validate($rules, $messages);

        $loan = Loan::where('customer_id', $customer->id)->whereNull('approved_at')->whereNull('reject_at')->latest('id')->first();
        if (! $loan || ! $loan->amount) {
            return JsonResponse::error('Primero captura los datos del préstamo.', 422);
        }
        if (! $customer->clabe || $customer->references()->count() < 2) {
            return JsonResponse::error('Primero captura tus referencias personales y tu cuenta CLABE.', 422);
        }

        $disk = Storage::disk(config('filesystems.documents'));
        $saved = [];

        foreach (self::REQUIRED_DOCUMENTS as $field => $label) {
            $file = $request->file($field);
            $previous = $loan->documentations()->where('type', $label)->first();
            if ($previous && $disk->exists($previous->path)) {
                $disk->delete($previous->path);
            }

            $path = $disk->putFileAs("loans/{$loan->id}/uploads", $file, "{$field}.{$file->extension()}");
            $saved[] = $loan->documentations()->updateOrCreate(['type' => $label], ['name' => $label, 'path' => $path]);
        }

        // Con los documentos la solicitud queda completa y pasa de "Incompleta" a "Recibida"
        if (! $loan->submitted_at) {
            $loan->forceFill(['submitted_at' => now()])->save();
            AuditLogger::record('loan.submitted', $loan, $loan->id);
        }

        // PLD: cotejo contra listas y grado de riesgo al recibir la solicitud completa (no debe frenar al cliente)
        try {
            app(\App\Services\Pld\PldScreening::class)->screen($customer, $loan);
            app(\App\Services\Pld\PldRisk::class)->evaluate($customer, $loan);
        } catch (\Throwable $e) {
            report($e);
        }

        return JsonResponse::success(['documents' => $saved], 'DOCUMENTS UPLOADED', 201);
    }
}
