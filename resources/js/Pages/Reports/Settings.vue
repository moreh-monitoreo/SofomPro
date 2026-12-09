<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    reserves: { type: Object, required: true },
});

const toast = useToast();

const copy = (value) => JSON.parse(JSON.stringify(value));

const toForm = (value) => ({
    method: value.method,
    base: value.base,
    stage3_interest_full: value.stage3_interest_full,
    buckets: value.buckets.map((b) => ({ label: b.label, max_days: b.max_days, stage: b.stage, rate: b.rate })),
    product_rates: Object.fromEntries(props.reserves.products.map((type) => [type, { ...(value.product_rates[type] || {}) }])),
});

const form = useForm(toForm(copy(props.reserves.value)));

// Rango de días que abarca cada tramo, calculado de los topes
const ranges = computed(() => {
    let min = 0;
    return form.buckets.map((bucket, index) => {
        const last = index === form.buckets.length - 1;
        const max = last ? null : bucket.max_days === '' || bucket.max_days === null ? null : Number(bucket.max_days);
        let text;
        if (last) text = `${min} días o más`;
        else if (max === null) text = '—';
        else if (max === 0) text = 'Sin atraso';
        else text = `${min} a ${max} días`;
        const key = index === 0 && max === 0 ? 'current' : last ? `${min - 1}_plus` : `${min}_${max}`;
        min = (max ?? min) + 1;
        return { text, key };
    });
});

const addBucket = () => {
    const last = form.buckets[form.buckets.length - 1];
    const previous = form.buckets[form.buckets.length - 2];
    const start = previous && previous.max_days !== null ? Number(previous.max_days) + 30 : 30;
    form.buckets.splice(form.buckets.length - 1, 0, { label: `Hasta ${start} días`, max_days: start, stage: last.stage, rate: last.rate });
};

const removeBucket = (index) => {
    if (form.buckets.length > 2) form.buckets.splice(index, 1);
};

const beforeSave = () => {
    form.buckets[form.buckets.length - 1].max_days = null;
};

const save = () => {
    beforeSave();
    form.put(route('reports.settings.reserves.update'), {
        preserveScroll: true,
        onSuccess: () => toast.success('Parámetros guardados. Quedan como provisionales hasta validarlos.'),
        onError: () => toast.error('Revisa los campos marcados en rojo.'),
    });
};

const restoreDefaults = () => {
    const defaults = toForm(copy(props.reserves.defaults));
    Object.assign(form, defaults);
};

const markValidated = () => {
    if (!confirm('¿Contabilidad ya revisó y aprobó estos parámetros? Quedará registrado a tu nombre.')) return;
    router.post(route('reports.settings.reserves.validate'), {}, {
        preserveScroll: true,
        onSuccess: () => toast.success('Parámetros marcados como validados.'),
    });
};

const status = computed(() => props.reserves.status);
const productLabel = (type) => (type === 'FUNERARIO' ? 'Con garantía (plan funerario)' : 'Personal');
const err = (key) => form.errors[key];
</script>

<template>
    <Head title="Parámetros de reportes" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Link :href="route('reports.index')" class="text-sm text-blue-700 hover:underline">← Reportes</Link>
                    <h1 class="mt-1 text-2xl font-bold text-gray-900">Parámetros de reportes</h1>
                    <p class="mt-1 max-w-3xl text-sm text-gray-600">
                        Valores que define contabilidad. Cada cambio queda en la bitácora y deja los parámetros como provisionales hasta que se marquen como validados.
                    </p>
                </div>
            </div>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">Clasificación de cartera y reservas preventivas</h2>
                        <p class="text-sm text-gray-600">Los tramos también definen la cartera por antigüedad del reporte.</p>
                    </div>
                    <div
                        :class="[
                            'rounded-lg px-3 py-2 text-sm',
                            status.validated ? 'bg-green-50 text-green-800' : 'bg-amber-50 text-amber-800',
                        ]"
                    >
                        <template v-if="status.validated">Validados por {{ status.validated_by || '—' }} el {{ status.validated_at }}</template>
                        <template v-else>Provisionales: sin validar por contabilidad{{ status.configured ? '' : ' (valores de ejemplo)' }}</template>
                    </div>
                </div>

                <form class="mt-5 space-y-6" @submit.prevent="save">
                    <div class="grid gap-4 md:grid-cols-3">
                        <div>
                            <label for="reserve-method" class="mb-1 block text-sm font-medium text-gray-700">Metodología</label>
                            <select id="reserve-method" v-model="form.method" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm">
                                <option v-for="(label, key) in reserves.methods" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <p v-if="err('method')" class="mt-1 text-xs text-red-600">{{ err('method') }}</p>
                        </div>
                        <div>
                            <label for="reserve-base" class="mb-1 block text-sm font-medium text-gray-700">Saldo sobre el que se reserva</label>
                            <select id="reserve-base" v-model="form.base" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm">
                                <option v-for="(label, key) in reserves.bases" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <label class="flex items-start gap-2 pt-6 text-sm text-gray-700">
                            <input v-model="form.stage3_interest_full" type="checkbox" class="mt-0.5 rounded border-gray-300" />
                            <span>En etapa 3, reservar el 100 % de los intereses devengados no cobrados</span>
                        </label>
                    </div>

                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Tramos por días de atraso</h3>
                        <p class="text-xs text-gray-500">El atraso se cuenta desde la cuota vencida más antigua; dentro de los días de gracia del producto cuenta como sin atraso.</p>
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full text-left text-sm text-gray-700">
                                <thead class="text-xs uppercase text-gray-500">
                                    <tr>
                                        <th class="py-2 pr-3">Nombre</th>
                                        <th class="py-2 pr-3">Hasta (días)</th>
                                        <th class="py-2 pr-3">Abarca</th>
                                        <th class="py-2 pr-3">Etapa</th>
                                        <th class="py-2 pr-3">Reserva (%)</th>
                                        <th v-for="type in reserves.products" :key="type" class="py-2 pr-3">% {{ productLabel(type) }}</th>
                                        <th class="py-2"><span class="sr-only">Quitar</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(bucket, index) in form.buckets" :key="index" class="border-t border-gray-100 align-top">
                                        <td class="py-2 pr-3">
                                            <input v-model="bucket.label" type="text" class="w-40 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Nombre del tramo ${index + 1}`" />
                                            <p v-if="err(`buckets.${index}.label`)" class="mt-1 text-xs text-red-600">{{ err(`buckets.${index}.label`) }}</p>
                                        </td>
                                        <td class="py-2 pr-3">
                                            <input
                                                v-if="index < form.buckets.length - 1"
                                                v-model.number="bucket.max_days"
                                                type="number"
                                                min="0"
                                                class="w-24 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm"
                                                :aria-label="`Días máximos del tramo ${index + 1}`"
                                            />
                                            <span v-else class="block p-2 text-gray-500">Sin tope</span>
                                            <p v-if="err(`buckets.${index}.max_days`)" class="mt-1 max-w-[12rem] text-xs text-red-600">{{ err(`buckets.${index}.max_days`) }}</p>
                                        </td>
                                        <td class="py-2 pr-3 pt-4 text-gray-600">{{ ranges[index].text }}</td>
                                        <td class="py-2 pr-3">
                                            <select v-model.number="bucket.stage" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Etapa del tramo ${index + 1}`">
                                                <option v-for="(label, stage) in reserves.stages" :key="stage" :value="Number(stage)">{{ label }}</option>
                                            </select>
                                        </td>
                                        <td class="py-2 pr-3">
                                            <input v-model.number="bucket.rate" type="number" step="0.0001" min="0" max="100" class="w-24 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Porcentaje de reserva del tramo ${index + 1}`" />
                                            <p v-if="err(`buckets.${index}.rate`)" class="mt-1 text-xs text-red-600">{{ err(`buckets.${index}.rate`) }}</p>
                                        </td>
                                        <td v-for="type in reserves.products" :key="type" class="py-2 pr-3">
                                            <input
                                                v-model="form.product_rates[type][ranges[index].key]"
                                                type="number"
                                                step="0.0001"
                                                min="0"
                                                max="100"
                                                placeholder="Igual"
                                                class="w-24 rounded-lg border border-gray-300 bg-white p-2 text-sm"
                                                :aria-label="`Porcentaje para ${productLabel(type)} en el tramo ${index + 1}`"
                                            />
                                        </td>
                                        <td class="py-2 pt-3">
                                            <button v-if="form.buckets.length > 2" type="button" class="text-sm text-red-700 hover:underline" @click="removeBucket(index)">Quitar</button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p class="mt-2 text-xs text-gray-500">Las columnas por producto son opcionales: vacías usan el porcentaje general del tramo.</p>
                        <button type="button" class="mt-3 text-sm font-medium text-blue-700 hover:underline" :disabled="form.buckets.length >= 10" @click="addBucket">
                            + Agregar tramo
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4">
                        <button type="submit" :disabled="form.processing" class="rounded-lg bg-gray-800 px-4 py-2 text-sm font-medium text-white hover:bg-gray-900 disabled:opacity-60">
                            Guardar parámetros
                        </button>
                        <button type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50" @click="restoreDefaults">
                            Volver a los valores de ejemplo
                        </button>
                        <button
                            v-if="!status.validated"
                            type="button"
                            :disabled="form.isDirty"
                            :title="form.isDirty ? 'Guarda los cambios antes de validarlos' : ''"
                            class="ml-auto rounded-lg border border-green-600 px-4 py-2 text-sm font-medium text-green-700 hover:bg-green-50 disabled:opacity-50"
                            @click="markValidated"
                        >
                            Marcar como validados por contabilidad
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </DashboardLayout>
</template>
