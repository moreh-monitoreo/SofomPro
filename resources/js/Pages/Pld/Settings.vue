<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    value: { type: Object, required: true },
    defaults: { type: Object, required: true },
    status: { type: Object, required: true },
    paymentMethods: { type: Object, required: true },
});

const toast = useToast();
const copy = (v) => JSON.parse(JSON.stringify(v));

// Las listas (estados y documentos) se editan como texto, uno por línea
const toForm = (v) => ({
    ...copy(v),
    high_risk_states: (v.high_risk_states || []).join('\n'),
    high_risk_documents: (v.high_risk_documents || []).join('\n'),
});
const lines = (text) => String(text || '').split('\n').map((l) => l.trim()).filter(Boolean);

const form = useForm(toForm(props.value));

const relevantMxn = computed(() => Number(form.relevant_usd || 0) * Number(form.usd_rate || 0));
const money = (v) => Number(v).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });

const save = () => {
    form.transform((data) => ({ ...data, high_risk_states: lines(data.high_risk_states), high_risk_documents: lines(data.high_risk_documents) }))
        .put(route('pld.settings.update'), {
            preserveScroll: true,
            onSuccess: () => toast.success('Parámetros guardados. Quedan como provisionales hasta validarlos.'),
            onError: () => toast.error('Revisa los campos marcados en rojo.'),
        });
};

const restoreDefaults = () => Object.assign(form, toForm(props.defaults));

const markValidated = () => {
    if (!confirm('¿El oficial de cumplimiento revisó estos parámetros contra el manual de PLD? Quedará registrado a tu nombre.')) return;
    router.post(route('pld.settings.validate'), {}, { preserveScroll: true, onSuccess: () => toast.success('Parámetros marcados como validados.') });
};

const levels = { alto: 'Riesgo alto', medio: 'Riesgo medio', bajo: 'Riesgo bajo' };

const fields = [
    {
        title: 'Operación relevante',
        help: 'Pagos o entregas del crédito en efectivo iguales o mayores a este monto.',
        items: [
            { key: 'relevant_usd', label: 'Umbral en dólares', step: '1' },
            { key: 'usd_rate', label: 'Tipo de cambio (pesos por dólar)', step: '0.01' },
        ],
    },
    {
        title: 'Operaciones inusuales',
        help: 'Reglas generales que se aplican a todos los clientes.',
        items: [
            { key: 'unusual_payment_multiple', label: 'Pago mayor a N veces la cuota', step: '0.1' },
            { key: 'early_payoff_days', label: 'Liquidación anticipada dentro de (días)', step: '1' },
            { key: 'cash_payments_count', label: 'Pagos en efectivo que alertan', step: '1' },
            { key: 'cash_payments_days', label: '…dentro de (días)', step: '1' },
            { key: 'income_percent', label: 'Pagos de 30 días mayores al % del ingreso declarado', step: '1' },
        ],
    },
    {
        title: 'Perfil transaccional',
        help: 'Comparan los pagos contra lo que el cliente declaró al solicitar (monto y número de pagos al mes, forma de pago). Un pago en efectivo cuando declaró otra forma de pago siempre alerta.',
        items: [
            { key: 'profile_amount_tolerance', label: 'Tolerancia sobre el monto mensual declarado (%)', step: '1' },
            { key: 'profile_extra_operations', label: 'Pagos de más al mes que se toleran', step: '1' },
        ],
    },
    {
        title: 'Plazos de reporte a la autoridad',
        help: 'Con estos plazos se calcula la fecha límite de cada reporte. Confírmalos contra las disposiciones vigentes.',
        items: [
            { key: 'unusual_report_business_days', label: 'Inusuales e internas: días hábiles desde la sesión del comité', step: '1' },
            { key: 'relevant_report_business_days', label: 'Relevantes: días hábiles después del cierre del trimestre', step: '1' },
            { key: 'blocked_report_hours', label: 'Persona bloqueada: horas desde la confirmación', step: '1' },
        ],
    },
    {
        title: 'Listas y matriz de riesgo',
        help: 'Cotejo por nombre contra listas y factores que suben el grado de riesgo.',
        items: [
            { key: 'match_threshold', label: 'Similitud mínima de nombre (0.5 a 1)', step: '0.01' },
            { key: 'high_amount', label: 'Monto del crédito que suma un punto de riesgo', step: '1' },
        ],
    },
];
</script>

<template>
    <Head title="Parámetros de PLD" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <Link :href="route('pld.index')" class="text-sm text-blue-600 hover:underline">← Cumplimiento PLD</Link>
                    <h1 class="text-2xl font-bold text-gray-900">Parámetros de PLD</h1>
                    <p class="mt-1 text-sm text-gray-600">Umbrales de alertas, matriz de riesgo y plazos. Los define el oficial de cumplimiento según el manual de PLD de la empresa.</p>
                </div>
                <span v-if="status.validated" class="rounded-full bg-green-100 px-3 py-1 text-sm font-medium text-green-800">
                    Validados por {{ status.validated_by }} el {{ status.validated_at }}
                </span>
                <span v-else class="rounded-full bg-amber-100 px-3 py-1 text-sm font-medium text-amber-800">Provisionales, sin validar</span>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="save">
                <section v-for="group in fields" :key="group.title" class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-lg font-semibold text-gray-900">{{ group.title }}</h2>
                    <p class="text-sm text-gray-600">{{ group.help }}</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div v-for="item in group.items" :key="item.key">
                            <label :for="item.key" class="mb-1 block text-sm font-medium text-gray-700">{{ item.label }}</label>
                            <input :id="item.key" v-model="form[item.key]" type="number" :step="item.step" min="0" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                            <p v-if="form.errors[item.key]" class="mt-1 text-sm text-red-600">{{ form.errors[item.key] }}</p>
                        </div>
                    </div>
                    <p v-if="group.title === 'Operación relevante'" class="mt-3 text-sm text-gray-700">Equivale a {{ money(relevantMxn) }}.</p>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-lg font-semibold text-gray-900">Zonas y documentos de riesgo alto</h2>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="states" class="mb-1 block text-sm font-medium text-gray-700">Estados de mayor riesgo (uno por línea)</label>
                            <textarea id="states" v-model="form.high_risk_states" rows="5" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        </div>
                        <div>
                            <label for="docs" class="mb-1 block text-sm font-medium text-gray-700">Documentos adicionales para riesgo alto (uno por línea)</label>
                            <textarea id="docs" v-model="form.high_risk_documents" rows="5" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        </div>
                    </div>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-lg font-semibold text-gray-900">Plazos</h2>
                    <p class="text-sm text-gray-600">Cada cuántos meses se revisa el expediente de un cliente con crédito vigente, y días para avisar a la autoridad un cambio en el comité.</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div v-for="(label, level) in levels" :key="level">
                            <label :for="`months-${level}`" class="mb-1 block text-sm font-medium text-gray-700">{{ label }} (meses)</label>
                            <input :id="`months-${level}`" v-model="form.kyc_review_months[level]" type="number" min="1" max="120" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                            <p v-if="form.errors[`kyc_review_months.${level}`]" class="mt-1 text-sm text-red-600">{{ form.errors[`kyc_review_months.${level}`] }}</p>
                        </div>
                        <div>
                            <label for="notice-days" class="mb-1 block text-sm font-medium text-gray-700">Aviso de cambios del comité (días)</label>
                            <input id="notice-days" v-model="form.committee_notice_days" type="number" min="1" max="120" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                            <p v-if="form.errors.committee_notice_days" class="mt-1 text-sm text-red-600">{{ form.errors.committee_notice_days }}</p>
                        </div>
                    </div>
                </section>

                <div class="flex flex-wrap gap-3">
                    <button type="submit" :disabled="form.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Guardar</button>
                    <button type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50" @click="restoreDefaults">Restaurar valores iniciales</button>
                    <button type="button" :disabled="form.isDirty || status.validated" class="rounded-lg border border-green-600 px-4 py-2 text-sm font-medium text-green-700 hover:bg-green-50 disabled:opacity-50"
                        :title="form.isDirty ? 'Guarda los cambios antes de validarlos' : ''" @click="markValidated">Marcar como validados</button>
                </div>
            </form>
        </div>
    </DashboardLayout>
</template>
