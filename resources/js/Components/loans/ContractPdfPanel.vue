<script setup>
import axios from 'axios';
import { FileText, FileDown, Loader2, RefreshCw, CheckCircle2, AlertTriangle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    loanId: { type: Number, required: true },
    contracts: { type: Array, default: () => [] },
});
const emit = defineEmits(['updated']);

const toast = useToast();
const rows = ref([...props.contracts]);
const selected = ref([]);
const busy = ref([]); // ids en conversión
const busyAll = ref(false);

const status = (row) => {
    if (!row.pdf) return { key: 'none', label: 'Sin PDF', cls: 'bg-gray-100 text-gray-700' };
    if (row.pdf.outdated) return { key: 'outdated', label: 'PDF desactualizado', cls: 'bg-amber-100 text-amber-900' };
    return { key: 'ok', label: 'PDF al día', cls: 'bg-emerald-100 text-emerald-800' };
};

const pending = computed(() => rows.value.filter((r) => status(r).key !== 'ok').length);
const allSelected = computed({
    get: () => rows.value.length > 0 && selected.value.length === rows.value.length,
    set: (v) => (selected.value = v ? rows.value.map((r) => r.id) : []),
});
const when = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' }) : '');

async function convert(ids) {
    const targets = ids ?? rows.value.map((r) => r.id);
    if (!targets.length) return;
    busy.value = [...new Set([...busy.value, ...targets])];
    busyAll.value = ids === null;
    try {
        const { data } = await axios.post(route('loans.documents.pdf', props.loanId), ids === null ? {} : { ids });
        rows.value = data.contracts;
        selected.value = [];
        emit('updated', data.documentations);
        data.failed?.length ? toast.warning(data.message, { timeout: 10000 }) : toast.success(data.message);
    } catch (error) {
        toast.error(error.response?.data?.message || 'No se pudo generar el PDF.');
    } finally {
        busy.value = busy.value.filter((id) => !targets.includes(id));
        busyAll.value = false;
    }
}
</script>

<template>
    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <header class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 bg-gray-50/70 px-4 py-3">
            <div>
                <h6 class="flex items-center gap-2 text-base font-semibold text-gray-900">
                    <FileText class="h-5 w-5 text-vermilion-600" aria-hidden="true" />
                    Contratos y anexos en PDF
                </h6>
                <p class="mt-0.5 text-sm text-gray-600">
                    El cliente debe recibir el contrato en PDF no editable. Convierte los Word del expediente; si un Word cambia, su PDF se marca como desactualizado.
                </p>
            </div>
            <div v-if="rows.length" class="flex flex-wrap gap-2">
                <button
                    type="button"
                    :disabled="!selected.length || busy.length > 0"
                    class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="convert(selected)"
                >
                    <FileDown class="h-4 w-4" aria-hidden="true" />
                    Convertir seleccionados{{ selected.length ? ` (${selected.length})` : '' }}
                </button>
                <button
                    type="button"
                    :disabled="busy.length > 0"
                    class="inline-flex items-center gap-2 rounded-lg bg-vermilion-600 px-3 py-2 text-sm font-semibold text-white hover:bg-vermilion-700 disabled:cursor-not-allowed disabled:opacity-60"
                    @click="convert(null)"
                >
                    <Loader2 v-if="busyAll" class="h-4 w-4 animate-spin" aria-hidden="true" />
                    <RefreshCw v-else class="h-4 w-4" aria-hidden="true" />
                    {{ busyAll ? 'Convirtiendo…' : 'Convertir todos' }}
                </button>
            </div>
        </header>

        <p v-if="!rows.length" class="px-4 py-6 text-center text-sm text-gray-600">
            El contrato y sus anexos se generan al aprobar la solicitud; entonces podrás convertirlos a PDF aquí.
        </p>

        <template v-else>
            <p v-if="pending" class="flex items-center gap-2 border-b border-amber-100 bg-amber-50 px-4 py-2 text-sm text-amber-900">
                <AlertTriangle class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ pending === 1 ? 'Falta 1 documento' : `Faltan ${pending} documentos` }} por convertir o actualizar.
            </p>
            <table class="w-full text-left text-sm">
                <thead class="text-xs uppercase tracking-wide text-gray-500">
                    <tr class="border-b border-gray-100">
                        <th class="w-10 px-4 py-2"><input v-model="allSelected" type="checkbox" aria-label="Seleccionar todos los documentos" class="rounded border-gray-300" /></th>
                        <th class="px-2 py-2">Documento</th>
                        <th class="hidden px-2 py-2 sm:table-cell">Word</th>
                        <th class="px-2 py-2">PDF</th>
                        <th class="px-4 py-2 text-right"><span class="sr-only">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.id" :class="['border-b border-gray-50 last:border-0', selected.includes(row.id) ? 'bg-vermilion-50/40' : 'hover:bg-gray-50']">
                        <td class="px-4 py-3"><input v-model="selected" :value="row.id" type="checkbox" :aria-label="`Seleccionar ${row.name}`" class="rounded border-gray-300" /></td>
                        <td class="px-2 py-3">
                            <p class="font-medium text-gray-900">{{ row.name }}</p>
                            <p class="text-xs text-gray-500">Word actualizado el {{ when(row.updated_at) }}</p>
                        </td>
                        <td class="hidden px-2 py-3 sm:table-cell">
                            <a :href="route('loans.documents.show', [loanId, row.id])" target="_blank" class="text-blue-600 underline">Descargar .docx</a>
                        </td>
                        <td class="px-2 py-3">
                            <span :class="['inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold', status(row).cls]">
                                <CheckCircle2 v-if="status(row).key === 'ok'" class="h-3.5 w-3.5" aria-hidden="true" />
                                <AlertTriangle v-else-if="status(row).key === 'outdated'" class="h-3.5 w-3.5" aria-hidden="true" />
                                {{ status(row).label }}
                            </span>
                            <a v-if="row.pdf" :href="route('loans.documents.show', [loanId, row.pdf.id])" target="_blank" class="ml-2 text-sm font-medium text-blue-600 underline">Ver PDF</a>
                            <p v-if="row.pdf" class="mt-0.5 text-xs text-gray-500">Generado el {{ when(row.pdf.created_at) }}</p>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <button
                                type="button"
                                :disabled="busy.includes(row.id)"
                                class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1.5 text-sm font-medium text-vermilion-700 hover:bg-vermilion-50 disabled:opacity-60"
                                @click="convert([row.id])"
                            >
                                <Loader2 v-if="busy.includes(row.id)" class="h-4 w-4 animate-spin" aria-hidden="true" />
                                {{ busy.includes(row.id) ? 'Convirtiendo…' : row.pdf ? 'Volver a convertir' : 'Convertir' }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>
    </section>
</template>
