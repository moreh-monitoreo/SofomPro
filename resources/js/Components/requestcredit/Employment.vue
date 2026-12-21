<template>
    <div class="space-y-6">
        <h2 class="text-lg font-medium text-gray-900">Situación Laboral</h2>

        <form class="space-y-4">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Situación Laboral
                        <span class="text-red-500">*</span>
                    </label>
                    <select
                        v-model="form.type"
                        @change="validateField('type')"
                        :class="selectClass(errors.type)"
                    >
                        <option value="">Seleccione una situación laboral</option>
                        <option value="Emprendedor">Emprendedor</option>
                        <option value="Dueño de Negocio">Dueño de Negocio</option>
                        <option value="Empleado formal">Empleado Formal</option>
                        <option value="Freelancer">Freelancer</option>
                        <option value="Empleado informal">Empleado Informal</option>
                        <option value="Jornalero">Jornalero</option>
                    </select>
                    <span v-if="errors.type" class="mt-1 text-sm text-red-600">{{ errors.type }}</span>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Área de Trabajo
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.area" @change="validateField('area')" :class="selectClass(errors.area)">
                        <option value="">Seleccione un área</option>
                        <option v-for="area in catalogs.workAreas" :key="area" :value="area">{{ area }}</option>
                    </select>
                    <span v-if="errors.area" class="mt-1 text-sm text-red-600">{{ errors.area }}</span>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Actividad Principal (giro)
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.main_activity" @change="validateField('main_activity')" :class="selectClass(errors.main_activity)">
                        <option value="">Seleccione una actividad</option>
                        <option v-for="activity in catalogs.mainActivities" :key="activity" :value="activity">{{ activity }}</option>
                    </select>
                    <span v-if="errors.main_activity" class="mt-1 text-sm text-red-600">{{ errors.main_activity }}</span>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        ¿Tu actividad se relaciona con alguno de estos sectores?
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.pld_activity" @change="validateField('pld_activity')" :class="selectClass(errors.pld_activity)">
                        <option value="">Seleccione una opción</option>
                        <option v-for="activity in catalogs.pldActivities" :key="activity" :value="activity">{{ activity }}</option>
                    </select>
                    <span v-if="errors.pld_activity" class="mt-1 text-sm text-red-600">{{ errors.pld_activity }}</span>
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700">
                        ¿Tú, tu cónyuge o algún familiar cercano ocupa o ocupó en el último año un cargo público importante
                        (por ejemplo: funcionario de gobierno, legislador, juez, mando militar o dirigente de partido)?
                        <span class="text-red-500">*</span>
                    </label>
                    <div class="mt-2 flex gap-6">
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.is_pep" type="radio" value="0" @change="validateField('is_pep')" /> No</label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.is_pep" type="radio" value="1" @change="validateField('is_pep')" /> Sí</label>
                    </div>
                    <span v-if="errors.is_pep" class="mt-1 text-sm text-red-600">{{ errors.is_pep }}</span>
                    <div v-if="form.is_pep === '1'" class="mt-3">
                        <FormInput v-model="form.pep_details" label="¿Quién y qué cargo?" required :error="errors.pep_details" />
                    </div>
                </div>
                <FormInput
                    v-model="form.company"
                    label="Empresa"
                    required
                    :error="errors.company"
                />
                <FormInput
                    v-model="form.job"
                    label="Puesto"
                    required
                    :error="errors.job"
                />
                <FormInput
                    v-model="form.seniority_working"
                    label="Años de experiencia"
                    type="number"
                    placeholder="Ej. 3"
                    required
                    :error="errors.seniority_working"
                />
                <FormInput
                    v-model="form.phone"
                    label="Teléfono"
                    required
                    :error="errors.phone"
                />
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        ¿Tienes seguro social?
                    </label>
                    <select v-model="form.imss" :class="selectClass()">
                        <option value="">Seleccione una opción</option>
                        <option value="Si">Si</option>
                        <option value="No">No</option>
                    </select>
                    <span v-if="errors.imss" class="mt-1 text-sm text-red-600">{{ errors.imss }}</span>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        ¿Tienes seguro de gastos médicos mayores?
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.insurance_major_medical_expenses" :class="selectClass()">
                        <option value="">Seleccione una opción</option>
                        <option value="Si">Si</option>
                        <option value="No">No</option>
                    </select>
                    <span v-if="errors.insurance_major_medical_expenses" class="mt-1 text-sm text-red-600">{{ errors.insurance_major_medical_expenses }}</span>
                </div>
                <FormInput
                    v-model="form.monthly_income"
                    label="Ingreso mensual"
                    required
                    :error="errors.monthly_income"
                    type="number"
                />
                <FormInput
                    v-model="form.monthly_expenses"
                    label="Egresos mensuales"
                    required
                    :error="errors.monthly_expenses"
                    type="number"
                />
                <FormInput
                    v-model="form.other_income"
                    label="Otros ingresos"
                    required
                    :error="errors.other_income"
                    type="number"
                />
            </div>

            <!-- Perfil transaccional (PLD): con esto se detectan operaciones fuera de lo declarado -->
            <h3 class="pt-2 text-base font-medium text-gray-900">¿Cómo pagarás tu crédito?</h3>
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        ¿De dónde saldrá el dinero para pagar?
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.funds_source" @change="validateField('funds_source')" :class="selectClass(errors.funds_source)">
                        <option value="">Seleccione una opción</option>
                        <option v-for="source in catalogs.fundsSources" :key="source" :value="source">{{ source }}</option>
                    </select>
                    <span v-if="errors.funds_source" class="mt-1 text-sm text-red-600">{{ errors.funds_source }}</span>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        ¿Cómo pagarás normalmente?
                        <span class="text-red-500">*</span>
                    </label>
                    <select v-model="form.expected_payment_method" @change="validateField('expected_payment_method')" :class="selectClass(errors.expected_payment_method)">
                        <option value="">Seleccione una forma de pago</option>
                        <option v-for="(label, value) in catalogs.paymentMethods" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <span v-if="errors.expected_payment_method" class="mt-1 text-sm text-red-600">{{ errors.expected_payment_method }}</span>
                </div>
                <FormInput
                    v-model="form.expected_monthly_operations"
                    label="¿Cuántos pagos harás al mes?"
                    type="number"
                    placeholder="Ej. 1"
                    required
                    :error="errors.expected_monthly_operations"
                />
                <FormInput
                    v-model="form.expected_monthly_amount"
                    label="Monto aproximado que pagarás al mes (opcional)"
                    type="number"
                    :error="errors.expected_monthly_amount"
                />
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700">
                        ¿El dinero con el que pagarás es tuyo?
                        <span class="text-red-500">*</span>
                    </label>
                    <div class="mt-2 flex gap-6">
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.owner_is_self" type="radio" value="1" @change="validateField('owner_is_self')" /> Sí, es mío</label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.owner_is_self" type="radio" value="0" @change="validateField('owner_is_self')" /> No, es de otra persona</label>
                    </div>
                    <span v-if="errors.owner_is_self" class="mt-1 text-sm text-red-600">{{ errors.owner_is_self }}</span>
                    <div v-if="form.owner_is_self === '0'" class="mt-3">
                        <FormInput v-model="form.beneficial_owner" label="Nombre de esa persona y su relación contigo" required :error="errors.beneficial_owner" />
                    </div>
                </div>
            </div>

            <div class="flex justify-between mt-4">
                <button
                    type="button"
                    class="rounded-md bg-gray-500 px-4 py-2 text-white hover:bg-gray-600 transition-colors duration-200"
                    @click="back"
                >
                    Anterior
                </button>
                <button
                    type="button"
                    class="rounded-md bg-vermilion-500 px-4 py-2 text-white hover:bg-vermilion-600 transition-colors duration-200"
                    @click="handleSubmit"
                >
                    Siguiente
                </button>
            </div>
        </form>
    </div>
</template>

<script>
import { onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import FormInput from '../FormInput.vue';
import { useRequestCreditStore } from '@/stores/requestCredit';

export default {
    props: {
        formData: {
            type: Object,
            required: true,
        },
    },

    components: { FormInput },

    emits: ['update-form', 'save-step'],

    setup(props, { emit }) {
        const requestCreditStore = useRequestCreditStore();
        // Los catálogos vienen del servidor (config/catalogs.php), que valida contra las mismas listas
        const catalogs = usePage().props.catalogs ?? { workAreas: [], mainActivities: [], pldActivities: [], fundsSources: [], paymentMethods: {} };
        const form = ref({ ...requestCreditStore.employmentInfo });
        const errors = ref({});

        // Cargar datos existentes si los hay
        onMounted(() => {
            if (requestCreditStore.employmentInfo) {
                form.value = { ...requestCreditStore.employmentInfo };
            }
        });

        // Actualizar datos del formulario principal cuando cambie el formulario local
        watch(
            form,
            (newValue) => {
                requestCreditStore.updateEmploymentInfo(newValue);
            },
            { deep: true },
        );

        const selectClass = (error) => [
            'mt-1 block w-full rounded-md shadow-sm focus:border-blue-500 focus:ring-blue-500',
            error ? 'border-red-300' : 'border-gray-300',
        ];

        const validateField = (field) => {
            errors.value[field] = '';

            switch (field) {
                case 'seniority_working':
                    if (form.value[field] === '' || form.value[field] === null) {
                        errors.value[field] = 'Este campo es requerido';
                    } else if (!/^\d{1,2}$/.test(String(form.value[field]))) {
                        errors.value[field] = 'Captura los años como número entero (0 a 80)';
                    }
                    break;
                case 'is_pep':
                    if (form.value.is_pep !== '0' && form.value.is_pep !== '1') {
                        errors.value[field] = 'Selecciona una opción';
                    }
                    break;
                case 'pep_details':
                    if (form.value.is_pep === '1' && !String(form.value.pep_details || '').trim()) {
                        errors.value[field] = 'Indica quién ocupa el cargo y cuál es';
                    }
                    break;
                case 'owner_is_self':
                    if (form.value.owner_is_self !== '0' && form.value.owner_is_self !== '1') {
                        errors.value[field] = 'Selecciona una opción';
                    }
                    break;
                case 'beneficial_owner':
                    if (form.value.owner_is_self === '0' && !String(form.value.beneficial_owner || '').trim()) {
                        errors.value[field] = 'Indica el nombre y la relación contigo';
                    }
                    break;
                case 'expected_monthly_operations':
                    if (!/^\d{1,2}$/.test(String(form.value[field] ?? '')) || Number(form.value[field]) < 1 || Number(form.value[field]) > 31) {
                        errors.value[field] = 'Captura un número de 1 a 31';
                    }
                    break;
                case 'monthly_expenses':
                    if (form.value[field] === '' || form.value[field] === null || Number(form.value[field]) < 0) {
                        errors.value[field] = 'Este campo es requerido';
                    }
                    break;
                default:
                    if (!form.value[field]) {
                        errors.value[field] = 'Este campo es requerido';
                    }
            }
        };

        const validateForm = () => {
            const requiredFields = ['type', 'area', 'main_activity', 'pld_activity', 'company', 'job', 'seniority_working', 'phone', 'imss', 'insurance_major_medical_expenses', 'monthly_income', 'monthly_expenses', 'other_income', 'is_pep', 'pep_details', 'funds_source', 'expected_payment_method', 'expected_monthly_operations', 'owner_is_self', 'beneficial_owner'];
            requiredFields.forEach(field => validateField(field));
            return !Object.values(errors.value).some(error => error !== '');
        };

        const handleSubmit = async () => {
            if (validateForm()) {
                await requestCreditStore.sendEmploymentInfo();
            } else {
                requestCreditStore.setErrors({ submit: 'Revisa los campos marcados en rojo antes de continuar.' });
            }
        };

        const back = () => {
            requestCreditStore.previousStep();
        };

        return {
            catalogs,
            form,
            errors,
            selectClass,
            validateField,
            handleSubmit,
            back,
        };
    },
};
</script>
