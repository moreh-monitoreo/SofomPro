<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { Loader2, Receipt } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    invoices: { type: Array, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Object, required: true },
    counts: { type: Object, default: () => ({}) },
    ready: { type: Boolean, default: false },
    missing: { type: Array, default: () => [] },
    pac: { type: String, default: 'FacturaCenter' },
    testMode: { type: Boolean, default: false },
});

const toast = useToast();
const money = (v) => Number(v || 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });
const day = (v) => new Date(v).toLocaleDateString('es-MX', { dateStyle: 'medium' });
const statusStyle = {
    por_timbrar: 'bg-gray-100 text-gray-800',
    timbrada: 'bg-emerald-100 text-emerald-800',
    error: 'bg-red-100 text-red-800',
    cancelacion_pendiente: 'bg-amber-100 text-amber-900',
    cancelada: 'bg-gray-200 text-gray-600 line-through',
};
const kindLabel = { pago: 'Pago', apertura: 'Comisión por apertura', global: 'Global (público en general)' };
const setStatus = (status) => router.get(route('invoices.index'), { status }, { preserveScroll: true, replace: true });
const pendingCount = computed(() => Number(props.counts.por_timbrar?.n || 0) + Number(props.counts.error?.n || 0));

const processing = ref(false);
async function processAll() {
    processing.value = true;
    try {
        const { data } = await axios.post(route('invoices.process'));
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        toast.error(error.response?.data?.message || 'No se pudo timbrar.');
    } finally {
        processing.value = false;
    }
}

const retrying = ref(null);
async function retry(invoice) {
    retrying.value = invoice.id;
    try {
        const { data } = await axios.post(route('invoices.retry', invoice.id));
        toast.success(data.message);
        router.reload({ preserveScroll: true });
    } catch (error) {
        toast.error(error.response?.data?.message || 'No se pudo timbrar.', { timeout: 10000 });
    } finally {
        retrying.value = null;
    }
}
</script>

<template>
    <Head title="Facturación" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="flex items-center gap-2 text-2xl font-bold text-gray-900"><Receipt class="h-6 w-6 text-vermilion-600" aria-hidden="true" />Facturación (CFDI)<span class="ml-2 rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700">PAC: {{ pac }}</span></h1>
                    <p class="mt-1 text-sm text-gray-600">
                        Se factura lo que lleva IVA: intereses, moratorios, penalizaciones y comisión por apertura. El capital no se factura.
                        Cliente con datos fiscales: factura por pago. Los demás: factura global mensual a público en general.
                    </p>
                </div>
                <button
                    type="button"
                    :disabled="!ready || processing || !pendingCount"
                    class="inline-flex items-center gap-2 rounded-lg bg-vermilion-600 px-4 py-2 text-sm font-semibold text-white hover:bg-vermilion-700 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="processAll"
                >
                    <Loader2 v-if="processing" class="h-4 w-4 animate-spin" aria-hidden="true" />
                    Timbrar pendientes{{ pendingCount ? ` (${pendingCount})` : '' }}
                </button>
            </div>

            <div v-if="!ready" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                <p class="font-semibold">El timbrado aún no está configurado: las facturas se acumulan "por timbrar" y no se pierden.</p>
                <p class="mt-1">Para timbrar, agrega en Railway:</p>
                <ul class="mt-1 list-disc pl-5">
                    <li v-for="m in missing" :key="m">{{ m }}</li>
                </ul>
                <p v-if="pac === 'Facturapi'" class="mt-1">El certificado de sello digital (CSD) de la SOFOM se sube en el panel de Facturapi.</p>
                <p v-else class="mt-1">Los archivos .cer y .key del CSD se capturan en base64 (por ejemplo, <code>base64 -w0 archivo.cer</code>).</p>
            </div>
            <p v-else-if="testMode" class="rounded-lg border border-blue-300 bg-blue-50 p-3 text-sm text-blue-900">
                Timbrado de <strong>prueba</strong> con {{ pac }}: las facturas no tienen validez fiscal. Para timbrar en real, pon FACTURACENTER_TEST=false.
            </p>

            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <div v-for="key in ['por_timbrar', 'timbrada', 'error', 'cancelacion_pendiente']" :key="key" class="rounded-lg border border-gray-200 bg-white p-4">
                    <p class="text-sm text-gray-600">{{ statuses[key] }}</p>
                    <p class="text-2xl font-semibold text-gray-900">{{ counts[key]?.n ?? 0 }}</p>
                    <p class="text-xs text-gray-500">{{ money(counts[key]?.total) }}</p>
                </div>
            </div>

            <div class="flex flex-wrap gap-2 text-sm">
                <button v-for="(label, value) in { todas: 'Todas', ...statuses }" :key="value" type="button"
                    :class="['rounded-full px-3 py-1', filters.status === value ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']"
                    @click="setStatus(value)">{{ label }}</button>
            </div>

            <p v-if="!invoices.length" class="text-sm text-gray-600">No hay facturas en esta vista. Se generan al registrar pagos con intereses o comisiones.</p>
            <div v-else class="overflow-x-auto rounded-lg border border-gray-200 bg-white">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-4 py-2">Fecha</th>
                            <th class="px-4 py-2">Tipo</th>
                            <th class="px-4 py-2">Receptor</th>
                            <th class="px-4 py-2">Conceptos</th>
                            <th class="px-4 py-2 text-right">Total</th>
                            <th class="px-4 py-2">Estado</th>
                            <th class="px-4 py-2 text-right"><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="i in invoices" :key="i.id" class="border-t border-gray-100 align-top">
                            <td class="whitespace-nowrap px-4 py-3">{{ day(i.created_at) }}<span v-if="i.period" class="block text-xs text-gray-500">Mes {{ i.period }}</span></td>
                            <td class="px-4 py-3">
                                {{ kindLabel[i.kind] ?? i.kind }}
                                <a v-if="i.loan_id" :href="route('loans.payments.index', i.loan_id)" class="block text-xs text-blue-600 underline">{{ i.loan_folio }}</a>
                            </td>
                            <td class="px-4 py-3"><span class="font-medium">{{ i.receiver.name }}</span><span class="block text-xs text-gray-500">{{ i.receiver.rfc }}</span></td>
                            <td class="px-4 py-3 text-xs text-gray-700">
                                <span v-for="c in i.concepts" :key="c.key" class="block">{{ c.description }}: {{ money(c.amount) }} + IVA {{ money(c.iva) }}</span>
                            </td>
                            <td class="px-4 py-3 text-right font-semibold">{{ money(i.total) }}</td>
                            <td class="px-4 py-3">
                                <span :class="['rounded-full px-2.5 py-0.5 text-xs font-semibold', statusStyle[i.status]]">{{ statuses[i.status] }}</span>
                                <span v-if="i.uuid" class="mt-1 block font-mono text-[11px] text-gray-500">{{ i.uuid }}</span>
                                <span v-if="i.error" class="mt-1 block text-xs text-red-700">{{ i.error }}</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <a v-if="i.has_pdf" :href="route('invoices.download', [i.id, 'pdf'])" class="mr-2 text-blue-600 underline">PDF</a>
                                <a v-if="i.has_xml" :href="route('invoices.download', [i.id, 'xml'])" class="mr-2 text-blue-600 underline">XML</a>
                                <button v-if="ready && ['por_timbrar', 'error'].includes(i.status)" type="button" :disabled="retrying === i.id"
                                    class="text-vermilion-700 hover:underline disabled:opacity-50" @click="retry(i)">
                                    {{ retrying === i.id ? 'Timbrando…' : 'Timbrar' }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </DashboardLayout>
</template>
