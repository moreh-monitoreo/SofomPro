<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    status: { type: Array, required: true },
    documents: { type: Array, required: true },
    trainings: { type: Array, required: true },
    year: { type: Number, required: true },
    untrained: { type: Array, required: true },
    staff: { type: Array, required: true },
    types: { type: Object, required: true },
    modalities: { type: Object, required: true },
});

const toast = useToast();
const today = new Date().toISOString().slice(0, 10);
const date = (v) => (v ? new Date(`${v}T12:00:00`).toLocaleDateString('es-MX', { dateStyle: 'medium' }) : '—');
const statusStyle = { vigente: 'bg-green-100 text-green-800', revisar: 'bg-amber-100 text-amber-800', falta: 'bg-red-100 text-red-800' };
const statusLabel = { vigente: 'Vigente', revisar: 'Toca revisarlo', falta: 'Falta' };

const docForm = useForm({ type: 'manual', title: '', version: '', approved_at: today, approved_by_body: '', notes: '', file: null });
const docFile = ref(null);
const saveDocument = () => {
    docForm.post(route('pld.program.documents.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            docForm.reset();
            if (docFile.value) docFile.value.value = '';
            toast.success('Documento guardado.');
        },
        onError: () => toast.error('Revisa los campos del documento.'),
    });
};

// Asistentes: se marca a quién tomó el curso y, si hubo evaluación, su calificación
const attendees = ref(Object.fromEntries(props.staff.map((u) => [u.id, { selected: false, score: '', passed: true }])));
const trainingForm = useForm({ title: '', held_at: today, hours: '', modality: 'presencial', instructor: '', topics: '', attendees: [], evidence: null });
const evidenceFile = ref(null);
const saveTraining = () => {
    trainingForm
        .transform((d) => ({
            ...d,
            attendees: Object.entries(attendees.value)
                .filter(([, a]) => a.selected)
                .map(([id, a]) => ({ user_id: Number(id), score: a.score === '' ? null : a.score, passed: a.passed ? 1 : 0 })),
        }))
        .post(route('pld.program.trainings.store'), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                trainingForm.reset();
                Object.values(attendees.value).forEach((a) => Object.assign(a, { selected: false, score: '', passed: true }));
                if (evidenceFile.value) evidenceFile.value.value = '';
                toast.success('Capacitación registrada.');
            },
            onError: () => toast.error('Revisa los campos de la capacitación.'),
        });
};

const changeYear = (event) => router.get(route('pld.program.index'), { year: event.target.value }, { preserveScroll: true, preserveState: true });
const years = Array.from({ length: 5 }, (_, i) => new Date().getFullYear() - i);
</script>

<template>
    <Head title="Programa de PLD" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5">
                <Link :href="route('pld.index')" class="text-sm text-blue-600 hover:underline">← Cumplimiento PLD</Link>
                <h1 class="text-2xl font-bold text-gray-900">Programa de PLD y capacitación</h1>
                <p class="mt-1 text-sm text-gray-600">Documentos del programa de cumplimiento con todas sus versiones, y la capacitación anual del personal.</p>
            </div>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Documentos vigentes</h2>
                <p class="text-sm text-gray-600">Se marcan para revisión 12 meses después de su última aprobación.</p>
                <ul class="mt-3 space-y-2 text-sm">
                    <li v-for="s in status" :key="s.type" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-100 p-3">
                        <span>
                            <span class="font-medium">{{ s.label }}</span>
                            <span v-if="s.current" class="block text-gray-600">
                                {{ s.current.title }} · versión {{ s.current.version }} · aprobado el {{ date(s.current.approved_at) }} por {{ s.current.approved_by_body }} · revisar antes del {{ date(s.review_at) }}
                            </span>
                        </span>
                        <span class="flex items-center gap-3">
                            <a v-if="s.current" :href="route('pld.program.documents.download', s.current.id)" class="text-blue-600 underline">Descargar</a>
                            <span :class="['rounded-full px-3 py-0.5 text-xs font-semibold', statusStyle[s.status]]">{{ statusLabel[s.status] }}</span>
                        </span>
                    </li>
                </ul>

                <h3 class="mt-6 font-semibold text-gray-900">Subir documento o nueva versión</h3>
                <form class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="saveDocument">
                    <div>
                        <label for="d-type" class="mb-1 block text-sm font-medium text-gray-700">Tipo</label>
                        <select id="d-type" v-model="docForm.type" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                            <option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="d-title" class="mb-1 block text-sm font-medium text-gray-700">Título</label>
                        <input id="d-title" v-model="docForm.title" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="docForm.errors.title" class="mt-1 text-sm text-red-600">{{ docForm.errors.title }}</p>
                    </div>
                    <div>
                        <label for="d-version" class="mb-1 block text-sm font-medium text-gray-700">Versión</label>
                        <input id="d-version" v-model="docForm.version" type="text" placeholder="Ej. 2.0" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="docForm.errors.version" class="mt-1 text-sm text-red-600">{{ docForm.errors.version }}</p>
                    </div>
                    <div>
                        <label for="d-date" class="mb-1 block text-sm font-medium text-gray-700">Fecha de aprobación</label>
                        <input id="d-date" v-model="docForm.approved_at" type="date" :max="today" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="docForm.errors.approved_at" class="mt-1 text-sm text-red-600">{{ docForm.errors.approved_at }}</p>
                    </div>
                    <div>
                        <label for="d-body" class="mb-1 block text-sm font-medium text-gray-700">Aprobado por</label>
                        <input id="d-body" v-model="docForm.approved_by_body" type="text" placeholder="Consejo, comité, auditor externo…" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="docForm.errors.approved_by_body" class="mt-1 text-sm text-red-600">{{ docForm.errors.approved_by_body }}</p>
                    </div>
                    <div>
                        <label for="d-file" class="mb-1 block text-sm font-medium text-gray-700">Archivo (PDF o Word)</label>
                        <input id="d-file" ref="docFile" type="file" accept=".pdf,.doc,.docx" class="text-sm" @change="docForm.file = $event.target.files[0] ?? null" />
                        <p v-if="docForm.errors.file" class="mt-1 text-sm text-red-600">{{ docForm.errors.file }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="d-notes" class="mb-1 block text-sm font-medium text-gray-700">Notas (opcional)</label>
                        <input id="d-notes" v-model="docForm.notes" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <div class="flex items-end">
                        <button type="submit" :disabled="docForm.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Guardar documento</button>
                    </div>
                </form>

                <details v-if="documents.length" class="mt-5 text-sm">
                    <summary class="cursor-pointer font-medium text-gray-700">Historial de versiones ({{ documents.length }})</summary>
                    <table class="mt-2 w-full text-left">
                        <thead class="text-xs uppercase text-gray-500">
                            <tr><th class="py-2 pr-4">Tipo</th><th class="py-2 pr-4">Documento</th><th class="py-2 pr-4">Aprobado</th><th class="py-2 pr-4">Huella SHA-256</th><th class="py-2"></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="d in documents" :key="d.id" class="border-t border-gray-100">
                                <td class="py-2 pr-4">{{ types[d.type] }}</td>
                                <td class="py-2 pr-4">{{ d.title }} · v{{ d.version }}</td>
                                <td class="py-2 pr-4">{{ date(d.approved_at) }} · {{ d.approved_by_body }}</td>
                                <td class="py-2 pr-4 font-mono text-xs">{{ d.sha256.slice(0, 16) }}…</td>
                                <td class="py-2"><a :href="route('pld.program.documents.download', d.id)" class="text-blue-600 underline">Descargar</a></td>
                            </tr>
                        </tbody>
                    </table>
                </details>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-lg font-semibold text-gray-900">Capacitación del personal</h2>
                    <label class="flex items-center gap-2 text-sm">Año
                        <select :value="year" class="rounded-lg border border-gray-300 p-1.5 text-sm" @change="changeYear">
                            <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                        </select>
                    </label>
                </div>
                <p v-if="!untrained.length" class="mt-3 text-sm text-green-700">Todo el personal activo aprobó al menos una capacitación de PLD en {{ year }}.</p>
                <div v-else class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm">
                    <p class="font-medium">Sin capacitación aprobada en {{ year }} ({{ untrained.length }}):</p>
                    <p class="text-gray-700">{{ untrained.map((u) => u.name).join(', ') }}</p>
                </div>

                <h3 class="mt-6 font-semibold text-gray-900">Registrar capacitación</h3>
                <form class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="saveTraining">
                    <div class="sm:col-span-2">
                        <label for="t-title" class="mb-1 block text-sm font-medium text-gray-700">Curso</label>
                        <input id="t-title" v-model="trainingForm.title" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="trainingForm.errors.title" class="mt-1 text-sm text-red-600">{{ trainingForm.errors.title }}</p>
                    </div>
                    <div>
                        <label for="t-date" class="mb-1 block text-sm font-medium text-gray-700">Fecha</label>
                        <input id="t-date" v-model="trainingForm.held_at" type="date" :max="today" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="trainingForm.errors.held_at" class="mt-1 text-sm text-red-600">{{ trainingForm.errors.held_at }}</p>
                    </div>
                    <div>
                        <label for="t-hours" class="mb-1 block text-sm font-medium text-gray-700">Horas</label>
                        <input id="t-hours" v-model="trainingForm.hours" type="number" step="0.5" min="0.5" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                        <p v-if="trainingForm.errors.hours" class="mt-1 text-sm text-red-600">{{ trainingForm.errors.hours }}</p>
                    </div>
                    <div>
                        <label for="t-modality" class="mb-1 block text-sm font-medium text-gray-700">Modalidad</label>
                        <select id="t-modality" v-model="trainingForm.modality" class="w-full rounded-lg border border-gray-300 p-2 text-sm">
                            <option v-for="(label, value) in modalities" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="t-instructor" class="mb-1 block text-sm font-medium text-gray-700">Instructor o proveedor (opcional)</label>
                        <input id="t-instructor" v-model="trainingForm.instructor" type="text" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <label for="t-topics" class="mb-1 block text-sm font-medium text-gray-700">Temas (opcional)</label>
                        <textarea id="t-topics" v-model="trainingForm.topics" rows="2" class="w-full rounded-lg border border-gray-300 p-2 text-sm" />
                    </div>
                    <fieldset class="sm:col-span-2 lg:col-span-3">
                        <legend class="mb-1 text-sm font-medium text-gray-700">Asistentes</legend>
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase text-gray-500"><tr><th class="py-1 pr-4">Tomó el curso</th><th class="py-1 pr-4">Calificación (opcional)</th><th class="py-1">Aprobó</th></tr></thead>
                            <tbody>
                                <tr v-for="u in staff" :key="u.id" class="border-t border-gray-100">
                                    <td class="py-1 pr-4"><label class="flex items-center gap-2"><input v-model="attendees[u.id].selected" type="checkbox" /> {{ u.name }}</label></td>
                                    <td class="py-1 pr-4"><input v-model="attendees[u.id].score" :disabled="!attendees[u.id].selected" type="number" min="0" max="100" :aria-label="`Calificación de ${u.name}`" class="w-24 rounded border border-gray-300 p-1 text-sm disabled:bg-gray-100" /></td>
                                    <td class="py-1"><input v-model="attendees[u.id].passed" :disabled="!attendees[u.id].selected" type="checkbox" :aria-label="`${u.name} aprobó`" /></td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="trainingForm.errors.attendees" class="mt-1 text-sm text-red-600">{{ trainingForm.errors.attendees }}</p>
                    </fieldset>
                    <div>
                        <label for="t-evidence" class="mb-1 block text-sm font-medium text-gray-700">Evidencia (constancias o lista, opcional)</label>
                        <input id="t-evidence" ref="evidenceFile" type="file" accept=".pdf,.jpg,.jpeg,.png,.zip" class="text-sm" @change="trainingForm.evidence = $event.target.files[0] ?? null" />
                    </div>
                    <div class="flex items-end">
                        <button type="submit" :disabled="trainingForm.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Registrar capacitación</button>
                    </div>
                </form>

                <table v-if="trainings.length" class="mt-6 w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr><th class="py-2 pr-4">Fecha</th><th class="py-2 pr-4">Curso</th><th class="py-2 pr-4">Horas</th><th class="py-2 pr-4">Asistentes</th><th class="py-2">Evidencia</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="t in trainings" :key="t.id" class="border-t border-gray-100 align-top">
                            <td class="py-2 pr-4">{{ date(t.held_at) }}</td>
                            <td class="py-2 pr-4">{{ t.title }}<span class="block text-xs text-gray-500">{{ modalities[t.modality] }}{{ t.instructor ? ` · ${t.instructor}` : '' }}</span></td>
                            <td class="py-2 pr-4">{{ t.hours }}</td>
                            <td class="py-2 pr-4">
                                <span v-for="(a, i) in t.attendees" :key="i" :class="a.passed ? '' : 'text-red-700'">
                                    {{ a.name }}<template v-if="a.score !== null"> ({{ a.score }})</template><template v-if="!a.passed"> · no aprobó</template>{{ i < t.attendees.length - 1 ? ', ' : '' }}
                                </span>
                            </td>
                            <td class="py-2">
                                <a v-if="t.has_evidence" :href="route('pld.program.trainings.evidence', t.id)" class="text-blue-600 underline">Descargar</a>
                                <span v-else class="text-gray-500">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </DashboardLayout>
</template>
