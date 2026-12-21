<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    reserves: { type: Object, required: true },
    accounting: { type: Object, required: true },
});

const toast = useToast();

const copy = (value) => JSON.parse(JSON.stringify(value));

const toForm = (value) => ({
    method: value.method,
    base: value.base,
    stage3_interest_full: value.stage3_interest_full,
    buckets: value.buckets.map((b) => ({ label: b.label, max_days: b.max_days, stage: b.stage, rate: b.rate })),
    product_rates: Object.fromEntries(props.reserves.products.map((type) => [type, { ...(value.product_rates[type] || {}) }])),
    cnbv: copy(value.cnbv),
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
const isCnbv = computed(() => form.method === 'cnbv_consumo');
const addSeverity = (group) => {
    const rows = form.cnbv.groups[group].severity;
    const previous = rows.length > 1 ? Number(rows[rows.length - 2].max_atr) : 0;
    rows.splice(rows.length - 1, 0, { max_atr: previous + 1, sp: rows[rows.length - 1].sp });
};
const removeSeverity = (group, index) => {
    const rows = form.cnbv.groups[group].severity;
    if (rows.length > 1) rows.splice(index, 1);
};

// Catálogo de cuentas
const accounts = useForm(copy(props.accounting.value));
const accStatus = computed(() => props.accounting.status);
const addAccount = () => accounts.accounts.push({ code: '', name: '', type: 'gasto', line: 'Gastos de administración y promoción', sat_code: '' });
const removeAccount = (index) => {
    const code = accounts.accounts[index].code;
    if (Object.values(accounts.map).includes(code)) {
        toast.error('Esa cuenta la usa la operación: cambia primero la asignación.');
        return;
    }
    accounts.accounts.splice(index, 1);
};
const saveAccounts = () =>
    accounts.put(route('reports.settings.accounting.update'), {
        preserveScroll: true,
        onSuccess: () => toast.success('Catálogo guardado. Queda como provisional hasta validarlo.'),
        onError: () => toast.error('Revisa los campos marcados en rojo.'),
    });
const validateAccounts = () => {
    if (!confirm('¿Contabilidad ya revisó el catálogo y las cuentas de cada concepto? Quedará registrado a tu nombre.')) return;
    router.post(route('reports.settings.accounting.validate'), {}, { preserveScroll: true, onSuccess: () => toast.success('Catálogo marcado como validado.') });
};
const accErr = (key) => accounts.errors[key];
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
                                        <th class="py-2 pr-3">{{ isCnbv ? 'Reserva (%) · solo porcentaje fijo' : 'Reserva (%)' }}</th>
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

                    <div v-if="isCnbv" class="space-y-5 rounded-lg border border-gray-200 bg-gray-50 p-4">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900">Metodología de la CNBV: consumo no revolvente</h3>
                            <p class="max-w-4xl text-xs text-gray-600">
                                Reserva = PI × SP × EI (CUB, arts. 91 Bis a 91 Bis 4). PI = 1 / (1 + e<sup>−z</sup>), con z = β0 + Σ βi · variable. Los coeficientes y las
                                severidades iniciales son los publicados en el DOF del 6 de enero de 2017; contabilidad debe confirmarlos contra el texto vigente de la CUB.
                                Arriba, los tramos definen la etapa de cada crédito; con esta metodología su porcentaje no se usa.
                            </p>
                        </div>
                        <div class="grid gap-4 md:grid-cols-4">
                            <div v-for="type in reserves.products" :key="type">
                                <label :for="`group-${type}`" class="mb-1 block text-sm font-medium text-gray-700">Grupo de {{ productLabel(type) }}</label>
                                <select :id="`group-${type}`" v-model="form.cnbv.product_groups[type]" class="w-full rounded-lg border border-gray-300 bg-white p-2 text-sm">
                                    <option v-for="(label, key) in reserves.cnbv_groups" :key="key" :value="key">{{ label }}</option>
                                </select>
                                <label class="mt-2 flex items-center gap-2 text-xs text-gray-700">
                                    <input v-model="form.cnbv.payroll_deduction[type]" type="checkbox" class="rounded border-gray-300" />
                                    Se cobra por descuento de nómina (DEL)
                                </label>
                            </div>
                            <div>
                                <label for="pi-atr" class="mb-1 block text-sm font-medium text-gray-700">PI de 100 % si el ATR pasa de</label>
                                <input id="pi-atr" v-model.number="form.cnbv.pi_full_atr" type="number" min="1" class="w-24 rounded-lg border border-gray-300 bg-white p-2 text-sm" />
                                <p class="mt-1 text-xs text-gray-500">cuotas mensuales vencidas</p>
                            </div>
                            <div>
                                <label for="pi-days" class="mb-1 block text-sm font-medium text-gray-700">… o el atraso llega a</label>
                                <input id="pi-days" v-model.number="form.cnbv.pi_full_days" type="number" min="1" class="w-24 rounded-lg border border-gray-300 bg-white p-2 text-sm" />
                                <p class="mt-1 text-xs text-gray-500">días</p>
                            </div>
                        </div>
                        <div>
                            <h4 class="text-sm font-semibold text-gray-900">Datos de buró</h4>
                            <p class="text-xs text-gray-600">Mientras no se tenga la información de buró de cada acreditado se usan los valores que fija la CUB para ese caso.</p>
                            <div class="mt-2 flex flex-wrap gap-4">
                                <div v-for="name in ['alto', 'medio', 'bajo', 'veces']" :key="name">
                                    <label :for="`bureau-${name}`" class="mb-1 block text-xs font-medium uppercase text-gray-700">{{ name }}</label>
                                    <input :id="`bureau-${name}`" v-model.number="form.cnbv.bureau_defaults[name]" type="number" step="0.01" min="0" class="w-24 rounded-lg border border-gray-300 bg-white p-2 text-sm" />
                                </div>
                            </div>
                        </div>
                        <div class="grid gap-6 lg:grid-cols-2">
                            <div v-for="(label, group) in reserves.cnbv_groups" :key="group" class="rounded-lg border border-gray-200 bg-white p-3">
                                <h4 class="text-sm font-semibold text-gray-900">Grupo {{ label }}</h4>
                                <table class="mt-2 w-full text-sm">
                                    <tbody>
                                        <tr v-for="name in ['const', ...reserves.cnbv_variables[group]]" :key="name" class="border-t border-gray-100">
                                            <td class="py-1 pr-2 text-gray-700">{{ reserves.cnbv_labels[name] }}</td>
                                            <td class="py-1 text-right">
                                                <input v-model.number="form.cnbv.groups[group].coefficients[name]" type="number" step="0.0001" class="w-28 rounded-lg border border-gray-300 bg-gray-50 p-1.5 text-right text-sm" :aria-label="`Coeficiente ${reserves.cnbv_labels[name]} del grupo ${label}`" />
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <h5 class="mt-3 text-xs font-semibold uppercase text-gray-500">Severidad de la pérdida por ATR</h5>
                                <table class="mt-1 w-full text-sm">
                                    <tbody>
                                        <tr v-for="(row, index) in form.cnbv.groups[group].severity" :key="index" class="border-t border-gray-100">
                                            <td class="py-1 pr-2 text-gray-700">
                                                <template v-if="index < form.cnbv.groups[group].severity.length - 1">
                                                    ATR hasta
                                                    <input v-model.number="row.max_atr" type="number" min="0" class="w-16 rounded-lg border border-gray-300 bg-gray-50 p-1 text-sm" :aria-label="`Tope de ATR del renglón ${index + 1}, grupo ${label}`" />
                                                </template>
                                                <template v-else>Más</template>
                                            </td>
                                            <td class="py-1 pr-2 text-right">
                                                <input v-model.number="row.sp" type="number" step="0.01" min="0" max="100" class="w-20 rounded-lg border border-gray-300 bg-gray-50 p-1 text-right text-sm" :aria-label="`Severidad del renglón ${index + 1}, grupo ${label}`" /> %
                                                <p v-if="err(`cnbv.groups.${group}.severity.${index}.sp`)" class="text-xs text-red-600">{{ err(`cnbv.groups.${group}.severity.${index}.sp`) }}</p>
                                            </td>
                                            <td class="py-1 text-right">
                                                <button v-if="form.cnbv.groups[group].severity.length > 1" type="button" class="text-xs text-red-700 hover:underline" @click="removeSeverity(group, index)">Quitar</button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <button type="button" class="mt-2 text-xs font-medium text-blue-700 hover:underline" @click="addSeverity(group)">+ Agregar renglón</button>
                            </div>
                        </div>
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

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">Catálogo de cuentas</h2>
                        <p class="max-w-3xl text-sm text-gray-600">
                            Usa los mismos números de cuenta que en CONTPAQi para que las pólizas exportadas entren directo. El renglón indica en qué línea de los
                            estados financieros se suma la cuenta.
                        </p>
                    </div>
                    <div :class="['rounded-lg px-3 py-2 text-sm', accStatus.validated ? 'bg-green-50 text-green-800' : 'bg-amber-50 text-amber-800']">
                        <template v-if="accStatus.validated">Validado por {{ accStatus.validated_by || '—' }} el {{ accStatus.validated_at }}</template>
                        <template v-else>Provisional: sin validar por contabilidad{{ accStatus.configured ? '' : ' (catálogo de ejemplo)' }}</template>
                    </div>
                </div>

                <form class="mt-5 space-y-6" @submit.prevent="saveAccounts">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-gray-700">
                            <thead class="text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="py-2 pr-2">Cuenta</th>
                                    <th class="py-2 pr-2">Nombre</th>
                                    <th class="py-2 pr-2">Tipo</th>
                                    <th class="py-2 pr-2">Renglón del estado financiero</th>
                                    <th class="py-2 pr-2">Agrupador SAT</th>
                                    <th class="py-2"><span class="sr-only">Quitar</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(a, i) in accounts.accounts" :key="i" class="border-t border-gray-100 align-top">
                                    <td class="py-1 pr-2">
                                        <input v-model="a.code" type="text" class="w-28 rounded-lg border border-gray-300 bg-gray-50 p-1.5 font-mono text-sm" :aria-label="`Número de la cuenta ${i + 1}`" />
                                        <p v-if="accErr(`accounts.${i}.code`)" class="mt-1 max-w-[10rem] text-xs text-red-600">{{ accErr(`accounts.${i}.code`) }}</p>
                                    </td>
                                    <td class="py-1 pr-2">
                                        <input v-model="a.name" type="text" class="w-64 rounded-lg border border-gray-300 bg-gray-50 p-1.5 text-sm" :aria-label="`Nombre de la cuenta ${i + 1}`" />
                                        <p v-if="accErr(`accounts.${i}.name`)" class="mt-1 text-xs text-red-600">{{ accErr(`accounts.${i}.name`) }}</p>
                                    </td>
                                    <td class="py-1 pr-2">
                                        <select v-model="a.type" class="rounded-lg border border-gray-300 bg-gray-50 p-1.5 text-sm" :aria-label="`Tipo de la cuenta ${i + 1}`">
                                            <option v-for="(label, key) in accounting.types" :key="key" :value="key">{{ label }}</option>
                                        </select>
                                    </td>
                                    <td class="py-1 pr-2">
                                        <input v-model="a.line" type="text" class="w-64 rounded-lg border border-gray-300 bg-gray-50 p-1.5 text-sm" :aria-label="`Renglón de la cuenta ${i + 1}`" />
                                    </td>
                                    <td class="py-1 pr-2">
                                        <input v-model="a.sat_code" type="text" class="w-24 rounded-lg border border-gray-300 bg-gray-50 p-1.5 font-mono text-sm" :aria-label="`Código agrupador SAT de la cuenta ${i + 1}`" />
                                        <p v-if="accErr(`accounts.${i}.sat_code`)" class="mt-1 max-w-[10rem] text-xs text-red-600">{{ accErr(`accounts.${i}.sat_code`) }}</p>
                                    </td>
                                    <td class="py-1 pt-2">
                                        <button type="button" class="text-sm text-red-700 hover:underline" @click="removeAccount(i)">Quitar</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <button type="button" class="mt-3 text-sm font-medium text-blue-700 hover:underline" @click="addAccount">+ Agregar cuenta</button>
                    </div>

                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Cuenta de cada concepto de la operación</h3>
                        <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                            <div v-for="(label, concept) in accounting.map" :key="concept">
                                <label :for="`map-${concept}`" class="mb-1 block text-sm font-medium text-gray-700">{{ label }}</label>
                                <select :id="`map-${concept}`" v-model="accounts.map[concept]" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm">
                                    <option v-for="a in accounts.accounts" :key="a.code" :value="a.code">{{ a.code }} · {{ a.name }}</option>
                                </select>
                                <p v-if="accErr(`map.${concept}`)" class="mt-1 text-xs text-red-600">{{ accErr(`map.${concept}`) }}</p>
                            </div>
                        </div>
                    </div>

                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Tipos de póliza en CONTPAQi</h3>
                        <div class="mt-2 flex flex-wrap gap-4">
                            <div v-for="(label, key) in { ingreso: 'Ingreso', egreso: 'Egreso', diario: 'Diario' }" :key="key">
                                <label :for="`contpaq-${key}`" class="mb-1 block text-sm font-medium text-gray-700">{{ label }}</label>
                                <input :id="`contpaq-${key}`" v-model.number="accounts.contpaq[key]" type="number" min="1" max="99" class="w-20 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4">
                        <button type="submit" :disabled="accounts.processing" class="rounded-lg bg-gray-800 px-4 py-2 text-sm font-medium text-white hover:bg-gray-900 disabled:opacity-60">
                            Guardar catálogo
                        </button>
                        <button type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50" @click="Object.assign(accounts, copy(accounting.defaults))">
                            Volver al catálogo de ejemplo
                        </button>
                        <button
                            v-if="!accStatus.validated"
                            type="button"
                            :disabled="accounts.isDirty"
                            :title="accounts.isDirty ? 'Guarda los cambios antes de validarlos' : ''"
                            class="ml-auto rounded-lg border border-green-600 px-4 py-2 text-sm font-medium text-green-700 hover:bg-green-50 disabled:opacity-50"
                            @click="validateAccounts"
                        >
                            Marcar como validado por contabilidad
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </DashboardLayout>
</template>
