<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import Swal from 'sweetalert2';
import { useToast } from 'vue-toastification';

const props = defineProps({
    active: { type: Array, required: true },
    history: { type: Array, required: true },
    pending: { type: Array, required: true },
    roles: { type: Object, required: true },
    users: { type: Array, required: true },
    noticeDays: { type: Number, required: true },
    sessions: { type: Array, default: () => [] },
});

const sessionForm = useForm({ held_at: new Date().toISOString().slice(0, 10), folio: '', attendees: [], agreements: '', minutes: null });

const addSession = () => {
    sessionForm.post(route('pld.committee.sessions.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            sessionForm.reset();
            toast.success('Sesión registrada.');
        },
        onError: () => toast.error('Revisa los campos de la sesión.'),
    });
};

const toast = useToast();
const today = new Date().toISOString().slice(0, 10);
const date = (v) => (v ? new Date(`${v}T12:00:00`).toLocaleDateString('es-MX', { dateStyle: 'medium' }) : '—');

const form = useForm({ name: '', position: '', role: 'vocal', user_id: '', appointed_at: today, appointment_reference: '', appointment_notified_at: '' });

const add = () => {
    form.transform((d) => ({ ...d, user_id: d.user_id || null, appointment_notified_at: d.appointment_notified_at || null }))
        .post(route('pld.committee.store'), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                toast.success('Integrante dado de alta.');
            },
            onError: () => toast.error('Revisa los campos marcados en rojo.'),
        });
};

const firstError = (errors) => Object.values(errors)[0] || 'No se pudo guardar.';

async function remove(member) {
    const result = await Swal.fire({
        titleText: `Baja de ${member.name}`,
        html: `<label class="block text-left text-sm">Fecha de la baja</label><input id="sw-date" type="date" class="swal2-input" value="${today}" max="${today}">`
            + '<label class="block text-left text-sm">Motivo</label><textarea id="sw-reason" class="swal2-textarea" placeholder="Renuncia, cambio de puesto, acuerdo del consejo…"></textarea>',
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Dar de baja',
        preConfirm: () => ({ removed_at: document.getElementById('sw-date').value, removal_reason: document.getElementById('sw-reason').value.trim() }),
    });
    if (!result.isConfirmed) return;
    router.post(route('pld.committee.remove', member.id), result.value, {
        preserveScroll: true,
        onSuccess: () => toast.success('Integrante dado de baja. Recuerda avisar el cambio a la autoridad.'),
        onError: (errors) => toast.error(firstError(errors)),
    });
}

async function markNotified(item) {
    const result = await Swal.fire({
        titleText: `Aviso de ${item.change} · ${item.name}`,
        html: `<label class="block text-left text-sm">Fecha en que se presentó el aviso</label><input id="sw-date" type="date" class="swal2-input" value="${today}" max="${today}">`,
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        confirmButtonText: 'Registrar aviso',
        preConfirm: () => document.getElementById('sw-date').value,
    });
    if (!result.isConfirmed) return;
    router.post(route('pld.committee.notified', item.member_id), { change: item.change, notified_at: result.value }, {
        preserveScroll: true,
        onSuccess: () => toast.success('Aviso registrado.'),
        onError: (errors) => toast.error(firstError(errors)),
    });
}
</script>

<template>
    <Head title="Comité de cumplimiento" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5">
                <Link :href="route('pld.index')" class="text-sm text-blue-600 hover:underline">← Cumplimiento PLD</Link>
                <h1 class="text-2xl font-bold text-gray-900">Comité de cumplimiento</h1>
                <p class="mt-1 text-sm text-gray-600">
                    Integrantes vigentes, historial de altas y bajas, y avisos de cambios a la autoridad (plazo configurado: {{ noticeDays }} días naturales).
                </p>
            </div>

            <section v-if="pending.length" class="rounded-lg border border-amber-300 bg-amber-50 p-5">
                <h2 class="text-lg font-semibold text-gray-900">Cambios sin avisar a la autoridad ({{ pending.length }})</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="item in pending" :key="`${item.member_id}-${item.change}`" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-3">
                        <span>
                            <span class="font-semibold">{{ item.change === 'alta' ? 'Alta' : 'Baja' }}</span> de {{ item.name }} ({{ roles[item.role] }}) el {{ date(item.date) }} ·
                            <span :class="item.overdue ? 'font-semibold text-red-700' : 'text-gray-700'">avisar a más tardar el {{ date(item.due_at) }}{{ item.overdue ? ' (vencido)' : '' }}</span>
                        </span>
                        <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50" @click="markNotified(item)">Registrar aviso</button>
                    </li>
                </ul>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Integrantes vigentes ({{ active.length }})</h2>
                <p v-if="!active.length" class="mt-3 text-sm text-orange-700">No hay integrantes registrados.</p>
                <table v-else class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Nombre</th><th class="py-2 pr-4">Papel</th><th class="py-2 pr-4">Puesto</th><th class="py-2 pr-4">Nombrado</th><th class="py-2 pr-4">Aviso del alta</th><th class="py-2"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in active" :key="m.id" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium">{{ m.name }}<span v-if="m.user" class="block text-xs text-gray-500">Usuario: {{ m.user }}</span></td>
                            <td class="py-2 pr-4">{{ roles[m.role] }}</td>
                            <td class="py-2 pr-4">{{ m.position }}</td>
                            <td class="py-2 pr-4">{{ date(m.appointed_at) }}<span v-if="m.appointment_reference" class="block text-xs text-gray-500">{{ m.appointment_reference }}</span></td>
                            <td class="py-2 pr-4">{{ m.appointment_notified_at ? date(m.appointment_notified_at) : 'Pendiente' }}</td>
                            <td class="py-2 text-right"><button type="button" class="text-sm text-red-600 hover:underline" @click="remove(m)">Dar de baja</button></td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Alta de integrante</h2>
                <form class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="add">
                    <div>
                        <label for="c-name" class="mb-1 block text-sm font-medium text-gray-700">Nombre completo</label>
                        <input id="c-name" v-model="form.name" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="form.errors.name" class="mt-1 text-sm text-red-600">{{ form.errors.name }}</p>
                    </div>
                    <div>
                        <label for="c-position" class="mb-1 block text-sm font-medium text-gray-700">Puesto en la empresa</label>
                        <input id="c-position" v-model="form.position" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="form.errors.position" class="mt-1 text-sm text-red-600">{{ form.errors.position }}</p>
                    </div>
                    <div>
                        <label for="c-role" class="mb-1 block text-sm font-medium text-gray-700">Papel en el comité</label>
                        <select id="c-role" v-model="form.role" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                            <option v-for="(label, value) in roles" :key="value" :value="value">{{ label }}</option>
                        </select>
                        <p v-if="form.errors.role" class="mt-1 text-sm text-red-600">{{ form.errors.role }}</p>
                    </div>
                    <div>
                        <label for="c-user" class="mb-1 block text-sm font-medium text-gray-700">Usuario del sistema (opcional)</label>
                        <select id="c-user" v-model="form.user_id" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                            <option value="">Sin usuario</option>
                            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="c-date" class="mb-1 block text-sm font-medium text-gray-700">Fecha del nombramiento</label>
                        <input id="c-date" v-model="form.appointed_at" type="date" :max="today" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="form.errors.appointed_at" class="mt-1 text-sm text-red-600">{{ form.errors.appointed_at }}</p>
                    </div>
                    <div>
                        <label for="c-ref" class="mb-1 block text-sm font-medium text-gray-700">Acta o sesión (opcional)</label>
                        <input id="c-ref" v-model="form.appointment_reference" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <div>
                        <label for="c-notified" class="mb-1 block text-sm font-medium text-gray-700">Fecha del aviso a la autoridad (si ya se presentó)</label>
                        <input id="c-notified" v-model="form.appointment_notified_at" type="date" :max="today" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="form.errors.appointment_notified_at" class="mt-1 text-sm text-red-600">{{ form.errors.appointment_notified_at }}</p>
                    </div>
                    <div class="flex items-end">
                        <button type="submit" :disabled="form.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Dar de alta</button>
                    </div>
                </form>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Sesiones del comité ({{ sessions.length }})</h2>
                <p class="text-sm text-gray-600">Las alertas inusuales y las internas preocupantes se dictaminan en sesión: regístrala aquí y elígela al dictaminar en la bandeja de PLD.</p>

                <form class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="addSession">
                    <div>
                        <label for="s-date" class="mb-1 block text-sm font-medium text-gray-700">Fecha de la sesión</label>
                        <input id="s-date" v-model="sessionForm.held_at" type="date" :max="today" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="sessionForm.errors.held_at" class="mt-1 text-sm text-red-600">{{ sessionForm.errors.held_at }}</p>
                    </div>
                    <div>
                        <label for="s-folio" class="mb-1 block text-sm font-medium text-gray-700">Número de sesión o acta (opcional)</label>
                        <input id="s-folio" v-model="sessionForm.folio" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <div>
                        <label for="s-minutes" class="mb-1 block text-sm font-medium text-gray-700">Acta firmada (PDF, opcional)</label>
                        <input id="s-minutes" type="file" accept=".pdf" class="text-sm" @change="sessionForm.minutes = $event.target.files[0] ?? null" />
                        <p v-if="sessionForm.errors.minutes" class="mt-1 text-sm text-red-600">{{ sessionForm.errors.minutes }}</p>
                    </div>
                    <fieldset class="sm:col-span-2 lg:col-span-3">
                        <legend class="mb-1 text-sm font-medium text-gray-700">Asistentes</legend>
                        <p v-if="!active.length" class="text-sm text-orange-700">Primero da de alta a los integrantes del comité.</p>
                        <div class="flex flex-wrap gap-4">
                            <label v-for="m in active" :key="m.id" class="flex items-center gap-2 text-sm">
                                <input v-model="sessionForm.attendees" type="checkbox" :value="m.id" /> {{ m.name }} ({{ roles[m.role] }})
                            </label>
                        </div>
                        <p v-if="sessionForm.errors.attendees" class="mt-1 text-sm text-red-600">{{ sessionForm.errors.attendees }}</p>
                    </fieldset>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <label for="s-agreements" class="mb-1 block text-sm font-medium text-gray-700">Acuerdos (opcional)</label>
                        <textarea id="s-agreements" v-model="sessionForm.agreements" rows="3" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <div>
                        <button type="submit" :disabled="sessionForm.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Registrar sesión</button>
                    </div>
                </form>

                <table v-if="sessions.length" class="mt-5 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Fecha</th><th class="py-2 pr-4">Sesión</th><th class="py-2 pr-4">Asistentes</th><th class="py-2 pr-4 text-right">Alertas dictaminadas</th><th class="py-2">Acta</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in sessions" :key="s.id" class="border-t border-gray-100 align-top">
                            <td class="py-2 pr-4">{{ date(s.held_at) }}</td>
                            <td class="py-2 pr-4">{{ s.folio || '—' }}<span v-if="s.agreements" class="block text-xs text-gray-500">{{ s.agreements }}</span></td>
                            <td class="py-2 pr-4">{{ s.attendees.join(', ') }}</td>
                            <td class="py-2 pr-4 text-right">{{ s.alerts }}</td>
                            <td class="py-2">
                                <a v-if="s.has_minutes" :href="route('pld.committee.sessions.minutes', s.id)" class="text-blue-600 underline">Descargar</a>
                                <span v-else class="text-gray-500">Sin acta</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Historial de bajas ({{ history.length }})</h2>
                <p v-if="!history.length" class="mt-3 text-sm text-gray-600">Sin bajas registradas.</p>
                <table v-else class="mt-3 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Nombre</th><th class="py-2 pr-4">Papel</th><th class="py-2 pr-4">Periodo</th><th class="py-2 pr-4">Motivo</th><th class="py-2">Aviso de la baja</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in history" :key="m.id" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium">{{ m.name }}</td>
                            <td class="py-2 pr-4">{{ roles[m.role] }}</td>
                            <td class="py-2 pr-4">{{ date(m.appointed_at) }} – {{ date(m.removed_at) }}</td>
                            <td class="py-2 pr-4">{{ m.removal_reason }}</td>
                            <td class="py-2">{{ m.removal_notified_at ? date(m.removal_notified_at) : 'Pendiente' }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </DashboardLayout>
</template>
