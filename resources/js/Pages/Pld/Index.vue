<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import Swal from 'sweetalert2';
import { reactive, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    matches: { type: Array, required: true },
    alerts: { type: Array, required: true },
    highRisk: { type: Array, required: true },
    lists: { type: Array, required: true },
    alertTypes: { type: Object, required: true },
    config: { type: Object, required: true },
    kycDue: { type: Array, default: () => [] },
    committeePending: { type: Number, default: 0 },
    riskLevels: { type: Object, default: () => ({}) },
    settingsValidated: { type: Boolean, default: false },
    toReport: { type: Array, default: () => [] },
    sessions: { type: Array, default: () => [] },
    suspended: { type: Array, default: () => [] },
    quarters: { type: Array, default: () => [] },
});

async function fileQuarter(q) {
    const result = await Swal.fire({
        titleText: `Reporte trimestral ${q.period}`,
        html: `<p class="text-sm">${q.operations} operación(es) relevante(s). Si no hubo, se presenta igual el reporte en ceros.</p>`
            + `<label class="block text-left text-sm">Fecha de presentación</label><input id="sw-date" type="date" class="swal2-input" value="${today}" max="${today}">`
            + '<label class="block text-left text-sm">Folio del acuse</label><input id="sw-folio" type="text" class="swal2-input" maxlength="120">'
            + '<label class="block text-left text-sm">Acuse (opcional)</label><input id="sw-file" type="file" class="swal2-file" accept=".pdf,.jpg,.jpeg,.png,.xml,.txt">',
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Registrar presentación',
        preConfirm: () => {
            const folio = document.getElementById('sw-folio').value.trim();
            if (!folio) {
                Swal.showValidationMessage('Captura el folio del acuse.');
                return false;
            }
            return { filed_at: document.getElementById('sw-date').value, folio, file: document.getElementById('sw-file').files[0] ?? null };
        },
    });
    if (!result.isConfirmed) return;
    const form = new FormData();
    form.append('filed_at', result.value.filed_at);
    form.append('folio', result.value.folio);
    if (result.value.file) form.append('receipt', result.value.file);
    try {
        const { data } = await axios.post(route('pld.quarters.filed', q.period), form);
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        showError(error, 'No se pudo registrar la presentación.');
    }
}

const today = new Date().toISOString().slice(0, 10);
const showError = (error, fallback) => {
    const list = error.response?.data?.errors;
    toast.error(list ? Object.values(list)[0][0] : error.response?.data?.message || fallback);
};
const escapeHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// Dictamen de una alerta: las inusuales e internas llevan la sesión del comité en que se dictaminaron
async function dictaminate(alert, status) {
    const title = status === 'reportar' ? 'Dictamen: se reporta a la autoridad' : 'Dictamen: no se reporta';
    let html = '';
    if (alert.needs_committee) {
        if (!props.sessions.length) {
            toast.error('Primero registra la sesión del comité en que se dictaminó (Comité de cumplimiento → Sesiones).', { timeout: 10000 });
            return;
        }
        const options = props.sessions.map((s) => `<option value="${s.id}">${escapeHtml(s.label)}</option>`).join('');
        html = `<label class="block text-left text-sm">Sesión del comité</label><select id="sw-session" class="swal2-select" style="width:100%;margin:0.5em 0">${options}</select>`;
    }
    const result = await Swal.fire({
        titleText: title,
        html: html + '<textarea id="sw-note" class="swal2-textarea" placeholder="Fundamento del dictamen (mínimo 10 caracteres)"></textarea>',
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Guardar dictamen',
        preConfirm: () => {
            const note = document.getElementById('sw-note').value.trim();
            if (note.length < 10) {
                Swal.showValidationMessage('Escribe el fundamento (mínimo 10 caracteres).');
                return false;
            }
            return { note, committee_session_id: document.getElementById('sw-session')?.value || null };
        },
    });
    if (!result.isConfirmed) return;
    try {
        const { data } = await axios.post(route('pld.alerts.resolve', alert.id), { status, ...result.value });
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        showError(error, 'No se pudo guardar el dictamen.');
    }
}

async function markReported(alert) {
    const result = await Swal.fire({
        titleText: 'Registrar reporte presentado',
        html: `<label class="block text-left text-sm">Fecha de presentación</label><input id="sw-date" type="date" class="swal2-input" value="${today}" max="${today}">`
            + '<label class="block text-left text-sm">Folio del acuse</label><input id="sw-folio" type="text" class="swal2-input" maxlength="120">'
            + '<label class="block text-left text-sm">Acuse (PDF, imagen o XML, opcional)</label><input id="sw-file" type="file" class="swal2-file" accept=".pdf,.jpg,.jpeg,.png,.xml,.txt">',
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Registrar',
        preConfirm: () => {
            const folio = document.getElementById('sw-folio').value.trim();
            if (!folio) {
                Swal.showValidationMessage('Captura el folio del acuse.');
                return false;
            }
            return { reported_at: document.getElementById('sw-date').value, folio, file: document.getElementById('sw-file').files[0] ?? null };
        },
    });
    if (!result.isConfirmed) return;
    const form = new FormData();
    form.append('reported_at', result.value.reported_at);
    form.append('folio', result.value.folio);
    if (result.value.file) form.append('receipt', result.value.file);
    try {
        const { data } = await axios.post(route('pld.alerts.reported', alert.id), form);
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        showError(error, 'No se pudo registrar el reporte.');
    }
}

async function liftSuspension(customer) {
    const result = await Swal.fire({
        titleText: `Levantar la suspensión de ${customer.name}`,
        text: 'Solo procede si la persona salió de la lista o la autoridad lo ordenó. Anota el oficio o la resolución.',
        input: 'textarea',
        inputPlaceholder: 'Fundamento (mínimo 20 caracteres)',
        inputValidator: (v) => (!v || v.trim().length < 20 ? 'Escribe el fundamento (mínimo 20 caracteres).' : undefined),
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Levantar suspensión',
    });
    if (!result.isConfirmed) return;
    try {
        const { data } = await axios.post(route('pld.customers.lift', customer.id), { note: result.value.trim() });
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        showError(error, 'No se pudo levantar la suspensión.');
    }
}

const shortDate = (v) => (v ? new Date(`${v}T12:00:00`).toLocaleDateString('es-MX', { dateStyle: 'medium' }) : '—');

async function reviewKyc(customer) {
    const result = await Swal.fire({
        titleText: `Expediente de ${customer.name}`,
        text: 'Confirma que revisaste y actualizaste su identificación, domicilio, ingresos y perfil transaccional.',
        input: 'textarea',
        inputPlaceholder: 'Qué revisaste o actualizaste (mínimo 10 caracteres)',
        inputValidator: (v) => (!v || v.trim().length < 10 ? 'Describe lo que revisaste (mínimo 10 caracteres).' : undefined),
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Marcar como revisado',
    });
    if (!result.isConfirmed) return;
    try {
        const { data } = await axios.post(route('pld.kyc.review', customer.id), { note: result.value.trim() });
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        const list = error.response?.data?.errors;
        toast.error(list ? Object.values(list)[0][0] : error.response?.data?.message || 'No se pudo guardar.');
    }
}

const toast = useToast();
const money = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' }));
const dateTime = (v) => (v ? new Date(v).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' }) : 'Nunca');
const sourceLabel = Object.fromEntries(props.lists.map((l) => [l.source, l.label]));
const onLabel = { nombre: 'nombre', rfc: 'RFC', curp: 'CURP' };

async function decide(url, status, title, confirmText) {
    const result = await Swal.fire({
        title,
        input: 'textarea',
        inputPlaceholder: 'Fundamento (mínimo 10 caracteres)',
        inputValidator: (v) => (!v || v.trim().length < 10 ? 'Escribe el fundamento (mínimo 10 caracteres).' : undefined),
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: confirmText,
    });
    if (!result.isConfirmed) return;
    try {
        const { data } = await axios.post(url, { status, note: result.value.trim() });
        toast.success(data.message, { timeout: 8000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        const list = error.response?.data?.errors;
        toast.error(list ? Object.values(list)[0][0] : error.response?.data?.message || 'No se pudo guardar.');
    }
}

const refreshing = ref(false);
async function refreshLists() {
    refreshing.value = true;
    try {
        const { data } = await axios.post(route('pld.lists.refresh'));
        toast.success(data.message, { timeout: 10000 });
        router.reload({ preserveScroll: true });
    } catch (error) {
        toast.error(error.response?.data?.message || 'No se pudieron actualizar las listas.');
    } finally {
        refreshing.value = false;
    }
}

const uifFile = ref(null);
const uploading = ref(false);
async function uploadUif() {
    if (!uifFile.value) return;
    uploading.value = true;
    try {
        const form = new FormData();
        form.append('file', uifFile.value);
        const { data } = await axios.post(route('pld.lists.uif'), form);
        toast.success(data.message, { timeout: 10000 });
        uifFile.value = null;
        router.reload({ preserveScroll: true });
    } catch (error) {
        const list = error.response?.data?.errors;
        toast.error(list ? Object.values(list)[0][0] : error.response?.data?.message || 'No se pudo cargar la lista.');
    } finally {
        uploading.value = false;
    }
}

const exportForm = reactive({ from: '', to: '', type: '' });
</script>

<template>
    <Head title="Cumplimiento PLD" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">Prevención de lavado de dinero</h1>
                    <p class="mt-1 text-sm text-gray-600">
                        Coincidencias en listas, alertas por dictaminar y clientes de riesgo alto. La información de esta pantalla es confidencial:
                        no se comenta con el cliente.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('pld.program.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50">Programa y capacitación</Link>
                    <Link :href="route('pld.committee.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50">
                        Comité de cumplimiento
                        <span v-if="committeePending" class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-800">{{ committeePending }} sin avisar</span>
                    </Link>
                    <Link :href="route('pld.settings.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50">
                        Parámetros
                        <span v-if="!settingsValidated" class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-800">provisionales</span>
                    </Link>
                </div>
            </div>

            <!-- Listas -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-lg font-semibold text-gray-900">Listas</h2>
                    <button type="button" :disabled="refreshing" class="rounded-lg bg-gray-700 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800 disabled:opacity-60" @click="refreshLists">
                        {{ refreshing ? 'Actualizando…' : 'Actualizar listas públicas ahora' }}
                    </button>
                </div>
                <table class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Lista</th><th class="py-2 pr-4 text-right">Personas</th><th class="py-2 pr-4">Última carga</th><th class="py-2">Estado</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="l in lists" :key="l.source" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium">{{ l.label }}</td>
                            <td class="py-2 pr-4 text-right">{{ l.entries.toLocaleString('es-MX') }}</td>
                            <td class="py-2 pr-4">{{ dateTime(l.last_ok) }}</td>
                            <td class="py-2">
                                <span v-if="l.last_error" class="text-red-700">Error en la última carga: {{ l.last_error }}</span>
                                <span v-else-if="!l.entries" class="text-orange-700">Sin cargar</span>
                                <span v-else class="text-green-700">Al día</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="uploadUif">
                    <div>
                        <label for="uif-file" class="mb-1 block text-sm font-medium text-gray-700">Cargar Lista de Personas Bloqueadas (CSV)</label>
                        <input id="uif-file" type="file" accept=".csv,.txt" class="text-sm" @change="uifFile = $event.target.files[0] ?? null" />
                    </div>
                    <button type="submit" :disabled="!uifFile || uploading" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50">Cargar</button>
                    <p class="w-full text-xs text-gray-500">Columnas: nombre (obligatoria), rfc, curp, fecha_nacimiento, alias (separados por «|»), id. Reemplaza la lista anterior.</p>
                </form>
                <p class="mt-2 text-xs text-gray-500">
                    OFAC, ONU y la 69-B del SAT se actualizan solas una vez al día con las tareas diarias (la 69-B solo con presuntos y definitivos, y se coteja por RFC). Tras cada carga se vuelve a cotejar a los clientes con solicitud o crédito vigente.
                    Similitud mínima de nombre: {{ Math.round(config.threshold * 100) }}%.
                </p>
            </section>

            <!-- Clientes suspendidos -->
            <section v-if="suspended.length" class="rounded-lg border border-red-300 bg-red-50 p-5">
                <h2 class="text-lg font-semibold text-gray-900">Clientes con operaciones suspendidas ({{ suspended.length }})</h2>
                <p class="text-sm text-gray-700">No se les desembolsa ni se registran sus pagos (tampoco pueden pagar en línea). Si entra un pago, se genera una alerta.</p>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="c in suspended" :key="c.id" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-3">
                        <span><span class="font-semibold">{{ c.name }}</span> · desde {{ dateTime(c.since) }}<span class="block text-gray-600">{{ c.reason }}</span></span>
                        <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50" @click="liftSuspension(c)">Levantar suspensión</button>
                    </li>
                </ul>
            </section>

            <!-- Por reportar -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Reportes por presentar a la autoridad ({{ toReport.length }})</h2>
                <p class="text-sm text-gray-600">Alertas dictaminadas para reportar. Al presentarlas, registra la fecha y el folio del acuse; los plazos se configuran en Parámetros.</p>
                <p v-if="!toReport.length" class="mt-3 text-sm text-green-700">No hay reportes pendientes.</p>
                <table v-else class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Alerta</th><th class="py-2 pr-4">Cliente</th><th class="py-2 pr-4">Fecha límite</th><th class="py-2"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in toReport" :key="a.id" class="border-t border-gray-100 align-top">
                            <td class="py-2 pr-4">
                                <span class="font-medium">{{ alertTypes[a.type] }}{{ a.rule === 'persona_bloqueada' ? ' · persona bloqueada' : '' }}</span>
                                <span class="block text-gray-600">{{ a.description }}</span>
                            </td>
                            <td class="py-2 pr-4">{{ a.customer ?? '—' }}</td>
                            <td class="py-2 pr-4" :class="a.overdue ? 'font-semibold text-red-700' : ''">{{ dateTime(a.due_at) }}{{ a.overdue ? ' (vencido)' : '' }}</td>
                            <td class="py-2 text-right">
                                <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50" @click="markReported(a)">Registrar reporte</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- Reporte trimestral de relevantes -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Reporte trimestral de operaciones relevantes</h2>
                <p class="text-sm text-gray-600">Operaciones en efectivo desde el umbral, por trimestre. Descarga el archivo para capturarlo en el SITI y registra el acuse al presentarlo.</p>
                <table class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Trimestre</th><th class="py-2 pr-4 text-right">Operaciones</th><th class="py-2 pr-4 text-right">Monto</th><th class="py-2 pr-4">Vence</th><th class="py-2 pr-4">Estado</th><th class="py-2"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="q in quarters" :key="q.period" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium">{{ q.period }}<span v-if="!q.closed" class="ml-1 text-xs text-gray-500">(en curso)</span></td>
                            <td class="py-2 pr-4 text-right">{{ q.operations }}</td>
                            <td class="py-2 pr-4 text-right">{{ money(q.total) }}</td>
                            <td class="py-2 pr-4">{{ dateTime(q.due_at) }}</td>
                            <td class="py-2 pr-4">
                                <span v-if="q.filing" :class="q.filing.on_time ? 'text-green-700' : 'text-orange-700'">
                                    Presentado el {{ shortDate(q.filing.filed_at) }} · folio {{ q.filing.folio }}{{ q.filing.on_time ? '' : ' (fuera de plazo)' }}
                                </span>
                                <span v-else-if="!q.closed" class="text-gray-500">Trimestre en curso</span>
                                <span v-else :class="q.overdue ? 'font-semibold text-red-700' : 'text-orange-700'">{{ q.overdue ? 'Vencido sin presentar' : 'Por presentar' }}</span>
                            </td>
                            <td class="py-2 text-right whitespace-nowrap">
                                <a :href="route('pld.quarters.export', q.period)" class="mr-3 text-blue-600 underline">CSV</a>
                                <button v-if="q.closed && !q.filing" type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50" @click="fileQuarter(q)">Registrar presentación</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- Coincidencias -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Coincidencias por revisar ({{ matches.length }})</h2>
                <p class="text-sm text-gray-600">Mientras haya una coincidencia sin resolver, el crédito del cliente no se puede aprobar.</p>
                <p v-if="!matches.length" class="mt-3 text-sm text-green-700">No hay coincidencias pendientes.</p>
                <ul v-else class="mt-3 space-y-3">
                    <li v-for="m in matches" :key="m.id" class="rounded-lg border border-red-200 bg-red-50/50 p-3 text-sm">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p><span class="font-semibold">Cliente:</span> {{ m.customer?.full_name }} · RFC {{ m.customer?.rfc || '—' }} · CURP {{ m.customer?.curp || '—' }} · nac. {{ m.customer?.birthday || '—' }}</p>
                                <p v-if="m.subject === 'propietario_real'" class="font-medium text-orange-800">
                                    Coincide el propietario real de los recursos que declaró el cliente: {{ m.subject_name }}
                                </p>
                                <p><span class="font-semibold">En lista:</span> {{ m.listed_name }} ({{ sourceLabel[m.source] ?? m.source }}{{ m.program ? ` · ${m.program}` : '' }})
                                    <template v-if="m.listed_rfc"> · RFC {{ m.listed_rfc }}</template>
                                    <template v-if="m.listed_curp"> · CURP {{ m.listed_curp }}</template>
                                    <template v-if="m.listed_years?.length"> · nac. {{ m.listed_years.join(', ') }}</template>
                                </p>
                                <p class="text-gray-600">Coincide por {{ onLabel[m.matched_on] }} · similitud {{ Math.round(m.score * 100) }}%
                                    <template v-if="m.loan_id"> · <a :href="route('loans.show', m.loan_id)" class="text-blue-600 underline">ver solicitud</a></template>
                                </p>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm hover:bg-gray-50"
                                    @click="decide(route('pld.matches.resolve', m.id), 'descartada', '¿Descartar la coincidencia?', 'Descartar: no es la misma persona')">Descartar</button>
                                <button type="button" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700"
                                    @click="decide(route('pld.matches.resolve', m.id), 'confirmada', '¿Confirmar la coincidencia? Se suspenden las operaciones con el cliente', 'Confirmar y suspender')">Confirmar</button>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Alertas -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-900">Alertas por dictaminar ({{ alerts.length }})</h2>
                        <p class="text-sm text-gray-600">Operación relevante: efectivo desde {{ Number(config.relevant_usd).toLocaleString('es-MX') }} USD (tipo de cambio {{ config.usd_rate }}).</p>
                    </div>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent>
                        <input v-model="exportForm.from" type="date" aria-label="Desde" class="rounded-lg border border-gray-300 p-2 text-sm" />
                        <input v-model="exportForm.to" type="date" aria-label="Hasta" class="rounded-lg border border-gray-300 p-2 text-sm" />
                        <select v-model="exportForm.type" aria-label="Tipo de alerta" class="rounded-lg border border-gray-300 p-2 text-sm">
                            <option value="">Todas</option>
                            <option v-for="(label, value) in alertTypes" :key="value" :value="value">{{ label }}</option>
                        </select>
                        <a :href="route('pld.alerts.export', Object.fromEntries(Object.entries(exportForm).filter(([, v]) => v)))" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50">Exportar CSV</a>
                    </form>
                </div>
                <p v-if="!alerts.length" class="mt-3 text-sm text-green-700">No hay alertas pendientes.</p>
                <ul v-else class="mt-3 space-y-3">
                    <li v-for="a in alerts" :key="a.id" class="rounded-lg border border-gray-200 p-3 text-sm">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="font-semibold text-gray-900">{{ alertTypes[a.type] }} · {{ a.customer ?? '—' }}<template v-if="a.amount"> · {{ money(a.amount) }}</template></p>
                                <p class="text-gray-700">{{ a.description }}</p>
                                <p class="text-gray-500">{{ dateTime(a.created_at) }}<template v-if="a.loan_id"> · <a :href="route('loans.payments.index', a.loan_id)" class="text-blue-600 underline">ver crédito</a></template>
                                    <template v-if="a.needs_committee"> · se dictamina en sesión del comité</template>
                                </p>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50"
                                    @click="dictaminate(a, 'no_reportar')">No reportar</button>
                                <button type="button" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700"
                                    @click="dictaminate(a, 'reportar')">Reportar</button>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Expedientes por actualizar -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Expedientes por actualizar ({{ kycDue.length }})</h2>
                <p class="text-sm text-gray-600">Clientes con crédito vigente cuyo plazo de revisión ya venció según su grado de riesgo (se configura en Parámetros).</p>
                <p v-if="!kycDue.length" class="mt-3 text-sm text-green-700">Todos los expedientes están al día.</p>
                <table v-else class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Cliente</th><th class="py-2 pr-4">Riesgo</th><th class="py-2 pr-4">Última revisión</th><th class="py-2 pr-4">Tocaba el</th><th class="py-2"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in kycDue" :key="c.id" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium">
                                {{ c.name }}
                                <a v-if="c.loan_id" :href="route('loans.show', c.loan_id)" class="ml-1 text-xs font-normal text-blue-600 underline">ver solicitud</a>
                            </td>
                            <td class="py-2 pr-4">{{ riskLevels[c.level] ?? c.level }}</td>
                            <td class="py-2 pr-4">{{ shortDate(c.last) }}</td>
                            <td class="py-2 pr-4">{{ shortDate(c.due_at) }}</td>
                            <td class="py-2 text-right">
                                <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50" @click="reviewKyc(c)">Marcar como revisado</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- Riesgo alto -->
            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Clientes de riesgo alto ({{ highRisk.length }})</h2>
                <p class="text-sm text-gray-600">Para aprobarles un crédito se pide debida diligencia reforzada (documentos adicionales y justificación).</p>
                <p v-if="!highRisk.length" class="mt-3 text-sm text-gray-600">No hay clientes de riesgo alto.</p>
                <ul v-else class="mt-3 space-y-2 text-sm">
                    <li v-for="c in highRisk" :key="c.id" class="rounded-lg border border-orange-200 bg-orange-50/50 p-3">
                        <p class="font-semibold">{{ c.name }}<template v-if="c.loan_id"> · <a :href="route('loans.show', c.loan_id)" class="text-blue-600 underline">último crédito</a></template></p>
                        <p class="text-gray-700">{{ (c.factors || []).join(' · ') }}</p>
                    </li>
                </ul>
            </section>
        </div>
    </DashboardLayout>
</template>
