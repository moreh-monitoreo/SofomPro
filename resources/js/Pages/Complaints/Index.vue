<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { reactive, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    complaints: { type: Array, required: true },
    filters: { type: Object, required: true },
    counts: { type: Object, required: true },
    types: { type: Object, required: true },
    channels: { type: Object, required: true },
    resolutions: { type: Object, required: true },
    canRespond: { type: Boolean, default: false },
    responseDays: { type: Number, default: 30 },
});

const toast = useToast();
const money = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' }));
const day = (v) => new Date(v.length === 10 ? `${v}T12:00:00` : v).toLocaleDateString('es-MX', { dateStyle: 'medium' });
const setStatus = (status) => router.get(route('complaints.index'), { status }, { preserveScroll: true, replace: true });

const deadline = (c) => {
    if (c.status !== 'abierta') return { text: `Respondida el ${day(c.responded_at)}`, cls: 'bg-green-100 text-green-800' };
    if (c.business_days_left < 0) return { text: `Vencida hace ${Math.abs(c.business_days_left)} día(s) hábil(es)`, cls: 'bg-red-600 text-white' };
    if (c.business_days_left <= 5) return { text: `Faltan ${c.business_days_left} día(s) hábil(es)`, cls: 'bg-orange-100 text-orange-800' };
    return { text: `Faltan ${c.business_days_left} días hábiles`, cls: 'bg-gray-100 text-gray-800' };
};

// ---- Alta ----------------------------------------------------------------------------------
const showForm = ref(false);
const blank = () => ({ loan_id: '', name: '', email: '', phone: '', type: 'aclaracion', channel: 'telefono', description: '', amount_claimed: '', received_at: '' });
const form = reactive(blank());
const errors = ref({});
async function create() {
    errors.value = {};
    try {
        const payload = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]));
        const { data } = await axios.post(route('complaints.store'), payload);
        toast.success(data.message, { timeout: 10000 });
        Object.assign(form, blank());
        showForm.value = false;
        router.reload({ preserveScroll: true });
    } catch (error) {
        const list = error.response?.data?.errors;
        if (list) errors.value = Object.fromEntries(Object.entries(list).map(([k, v]) => [k, v[0]]));
        else toast.error(error.response?.data?.message || 'No se pudo registrar.');
    }
}

// ---- Respuesta -----------------------------------------------------------------------------
const answering = ref(null);
const answer = reactive({ resolution: 'favorable', response: '', amount_refunded: '' });
async function respond(c) {
    try {
        const { data } = await axios.post(route('complaints.respond', c.id), { ...answer, amount_refunded: answer.amount_refunded || null });
        toast.success(data.message);
        answering.value = null;
        Object.assign(answer, { resolution: 'favorable', response: '', amount_refunded: '' });
        router.reload({ preserveScroll: true });
    } catch (error) {
        const list = error.response?.data?.errors;
        toast.error(list ? Object.values(list)[0][0] : error.response?.data?.message || 'No se pudo responder.');
    }
}

const now = new Date();
const exportForm = reactive({ year: now.getFullYear(), quarter: Math.floor(now.getMonth() / 3) + 1 });
</script>

<template>
    <Head title="Quejas UNE" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">Unidad Especializada (UNE)</h1>
                    <p class="mt-1 text-sm text-gray-600">
                        Consultas, reclamaciones y aclaraciones con folio. Plazo de respuesta: {{ responseDays }} días hábiles.
                        Mientras una aclaración siga abierta, el crédito no recibe gestiones de cobranza ni recordatorios.
                    </p>
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <button type="button" class="rounded-lg bg-gray-700 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800" @click="showForm = !showForm">
                        {{ showForm ? 'Cancelar' : 'Registrar queja' }}
                    </button>
                    <form v-if="canRespond" class="flex items-end gap-2" @submit.prevent>
                        <select v-model="exportForm.quarter" aria-label="Trimestre" class="rounded-lg border border-gray-300 p-2 text-sm">
                            <option v-for="q in 4" :key="q" :value="q">T{{ q }}</option>
                        </select>
                        <input v-model="exportForm.year" type="number" aria-label="Año" class="w-24 rounded-lg border border-gray-300 p-2 text-sm" />
                        <a :href="route('complaints.export', exportForm)" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Reporte trimestral (CSV)</a>
                    </form>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div class="rounded-lg border border-gray-200 bg-white p-4"><p class="text-sm text-gray-600">Abiertas</p><p class="text-2xl font-semibold">{{ counts.open }}</p></div>
                <div :class="['rounded-lg border p-4', counts.overdue ? 'border-red-300 bg-red-50' : 'border-gray-200 bg-white']">
                    <p class="text-sm text-gray-600">Vencidas</p><p :class="['text-2xl font-semibold', counts.overdue ? 'text-red-700' : '']">{{ counts.overdue }}</p>
                </div>
            </div>

            <form v-if="showForm" class="grid gap-4 rounded-lg border border-gray-200 bg-white p-5 md:grid-cols-3" @submit.prevent="create">
                <div>
                    <label for="f-loan" class="mb-1 block text-sm font-medium">Número de préstamo (opcional)</label>
                    <input id="f-loan" v-model="form.loan_id" type="number" min="1" class="w-full rounded-lg border border-gray-300 p-2 text-sm" placeholder="Ej. 4" />
                    <p v-if="errors.loan_id" class="mt-1 text-sm text-red-600">{{ errors.loan_id }}</p>
                </div>
                <div>
                    <label for="f-name" class="mb-1 block text-sm font-medium">Nombre (si no hay préstamo)</label>
                    <input id="f-name" v-model="form.name" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
                </div>
                <div>
                    <label for="f-contact" class="mb-1 block text-sm font-medium">Correo o teléfono</label>
                    <div class="flex gap-2">
                        <input id="f-contact" v-model="form.email" type="email" placeholder="Correo" class="w-1/2 rounded-lg border border-gray-300 p-2 text-sm" />
                        <input v-model="form.phone" type="tel" placeholder="Teléfono" aria-label="Teléfono" class="w-1/2 rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                </div>
                <div>
                    <label for="f-type" class="mb-1 block text-sm font-medium">Tipo</label>
                    <select id="f-type" v-model="form.type" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                        <option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div>
                    <label for="f-channel" class="mb-1 block text-sm font-medium">Medio</label>
                    <select id="f-channel" v-model="form.channel" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                        <option v-for="(label, value) in channels" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div>
                    <label for="f-received" class="mb-1 block text-sm font-medium">Fecha de recepción</label>
                    <input id="f-received" v-model="form.received_at" type="date" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                </div>
                <div class="md:col-span-2">
                    <label for="f-desc" class="mb-1 block text-sm font-medium">Descripción</label>
                    <textarea id="f-desc" v-model="form.description" rows="3" class="w-full rounded-lg border border-gray-300 p-2 text-sm"></textarea>
                    <p v-if="errors.description" class="mt-1 text-sm text-red-600">{{ errors.description }}</p>
                </div>
                <div>
                    <label for="f-amount" class="mb-1 block text-sm font-medium">Monto reclamado</label>
                    <input id="f-amount" v-model="form.amount_claimed" type="number" min="0" step="0.01" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                </div>
                <div class="md:col-span-3 flex justify-end">
                    <button type="submit" class="rounded-lg bg-green-600 px-5 py-2 text-sm font-medium text-white hover:bg-green-700">Registrar y asignar folio</button>
                </div>
            </form>

            <div class="flex gap-2 text-sm">
                <button v-for="(label, value) in { abierta: 'Abiertas', respondida: 'Respondidas', todas: 'Todas' }" :key="value" type="button"
                    :class="['rounded-full px-3 py-1', filters.status === value ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']"
                    @click="setStatus(value)">{{ label }}</button>
            </div>

            <p v-if="!complaints.length" class="text-sm text-gray-600">No hay quejas en esta vista.</p>
            <ul v-else class="space-y-3">
                <li v-for="c in complaints" :key="c.id" class="rounded-lg border border-gray-200 bg-white p-4 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <p class="font-semibold text-gray-900">{{ c.folio }} · {{ types[c.type] }} · {{ c.name }}</p>
                            <p class="text-gray-600">
                                {{ channels[c.channel] }} · recibida el {{ day(c.received_at) }} · límite {{ day(c.due_at) }}
                                <template v-if="c.loan_id"> · <a :href="route('loans.show', c.loan_id)" class="text-blue-600 underline">{{ c.loan_folio }}</a></template>
                                <template v-if="c.amount_claimed"> · reclama {{ money(c.amount_claimed) }}</template>
                            </p>
                        </div>
                        <span :class="['rounded px-2 py-0.5 text-xs font-semibold', deadline(c).cls]">{{ deadline(c).text }}</span>
                    </div>
                    <p class="mt-2 whitespace-pre-line text-gray-800">{{ c.description }}</p>
                    <div v-if="c.response" class="mt-2 rounded bg-gray-50 p-2">
                        <p class="font-medium">{{ resolutions[c.resolution] }}<template v-if="c.amount_refunded"> · se abonan {{ money(c.amount_refunded) }}</template></p>
                        <p class="whitespace-pre-line text-gray-700">{{ c.response }}</p>
                    </div>

                    <template v-if="c.status === 'abierta' && canRespond">
                        <button v-if="answering !== c.id" type="button" class="mt-2 text-sm font-medium text-blue-700 underline" @click="answering = c.id">Responder</button>
                        <form v-else class="mt-3 grid gap-3 md:grid-cols-3" @submit.prevent="respond(c)">
                            <select v-model="answer.resolution" aria-label="Sentido de la respuesta" class="rounded-lg border border-gray-300 p-2 text-sm">
                                <option v-for="(label, value) in resolutions" :key="value" :value="value">{{ label }}</option>
                            </select>
                            <input v-model="answer.amount_refunded" type="number" min="0" step="0.01" placeholder="Monto a abonar (opcional)" aria-label="Monto a abonar" class="rounded-lg border border-gray-300 p-2 text-sm" />
                            <div class="flex gap-2">
                                <button type="submit" class="rounded-lg bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-700">Guardar respuesta</button>
                                <button type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm" @click="answering = null">Cancelar</button>
                            </div>
                            <textarea v-model="answer.response" rows="3" placeholder="Respuesta por escrito al cliente" aria-label="Respuesta" class="rounded-lg border border-gray-300 p-2 text-sm md:col-span-3"></textarea>
                        </form>
                    </template>
                </li>
            </ul>
        </div>
    </DashboardLayout>
</template>
