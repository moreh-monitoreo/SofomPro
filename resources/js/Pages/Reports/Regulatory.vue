<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    obligations: { type: Array, required: true },
    reco: { type: Object, required: true },
});

const authority = ref('');
const authorities = computed(() => [...new Set(props.obligations.map((o) => o.authority))]);
const visible = computed(() =>
    props.obligations
        .filter((o) => !authority.value || o.authority === authority.value)
        .slice()
        .sort((a, b) => (a.due_at || '9999').localeCompare(b.due_at || '9999')),
);

const money = (value) => Number(value || 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN', minimumFractionDigits: 2 });
const date = (value) => (value ? new Date(`${value}T12:00:00`).toLocaleDateString('es-MX', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
const urgency = (o) => {
    if (o.business_days_left === null) return 'text-gray-500';
    if (o.business_days_left <= 2) return 'text-red-700 font-semibold';
    if (o.business_days_left <= 5) return 'text-amber-700 font-semibold';
    return 'text-gray-700';
};

const lastMonth = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1);
const recoPeriod = ref(`${lastMonth.getFullYear()}-${String(lastMonth.getMonth() + 1).padStart(2, '0')}`);
const year = new Date().getFullYear();
// Trimestre anterior, el que se informa en el REUNE
const quarter = Math.floor(new Date().getMonth() / 3) || 4;
const quarterYear = quarter === 4 && new Date().getMonth() < 3 ? year - 1 : year;

const links = {
    reco: () => ({ href: route('reports.regulatory.reco.export', { period: recoPeriod.value }), label: 'Cifras del RECO (CSV)' }),
    reune: () => ({ href: route('complaints.export', { year: quarterYear, quarter }), label: 'Insumo REUNE del trimestre (CSV)' }),
    sic: () => ({ href: route('reports.credit-bureau.export', { period: recoPeriod.value }), label: 'Base de cartera para la SIC (CSV)' }),
    accounting: () => ({ href: route('reports.accounting.index'), label: 'Contabilidad' }),
    pld: () => null,
};
</script>

<template>
    <Head title="Reportes regulatorios" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5">
                <Link :href="route('reports.index')" class="text-sm text-blue-700 hover:underline">← Reportes</Link>
                <h1 class="mt-1 text-2xl font-bold text-gray-900">Reportes regulatorios</h1>
                <p class="mt-1 max-w-3xl text-sm text-gray-600">
                    Obligaciones periódicas de la sociedad como SOFOM, E.N.R., según su dictamen técnico de PLD, el Manual PLD/FT, las disposiciones de CONDUSEF, el
                    contrato con TransUnion y su constancia fiscal. Como entidad no regulada no entrega a la CNBV los reportes regulatorios R01 a R04; con la CNBV
                    solo reporta PLD/FT.
                </p>
            </div>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">RECO: cartera de {{ reco.label }}</h2>
                        <p class="text-sm text-gray-600">Cifras que se capturan en el RECO de CONDUSEF los primeros 5 días hábiles de cada mes.</p>
                    </div>
                    <div class="flex items-end gap-2">
                        <div>
                            <label for="reco-period" class="mb-1 block text-sm font-medium text-gray-700">Mes</label>
                            <input id="reco-period" v-model="recoPeriod" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                        </div>
                        <a :href="route('reports.regulatory.reco.export', { period: recoPeriod })" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Descargar CSV</a>
                    </div>
                </div>
                <table class="mt-4 w-full text-sm text-gray-700">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-3 text-left">Cartera</th>
                            <th class="py-2 pr-3 text-right">Contratos</th>
                            <th class="py-2 pr-3 text-right">Capital</th>
                            <th class="py-2 pr-3 text-right">Intereses devengados</th>
                            <th class="py-2 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(label, key) in { vigente: 'Vigente (etapas 1 y 2)', vencida: 'Vencida (etapa 3)', total: 'Total' }" :key="key" class="border-t border-gray-100">
                            <td class="py-2 pr-3" :class="key === 'total' ? 'font-semibold text-gray-900' : ''">{{ label }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ reco[key].contracts }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ money(reco[key].principal) }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ money(reco[key].interest) }}</td>
                            <td class="py-2 text-right tabular-nums">{{ money(reco[key].balance) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-base font-semibold text-gray-900">Calendario de obligaciones</h2>
                    <div>
                        <label for="reg-authority" class="mb-1 block text-sm font-medium text-gray-700">Autoridad</label>
                        <select id="reg-authority" v-model="authority" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm">
                            <option value="">Todas</option>
                            <option v-for="a in authorities" :key="a" :value="a">{{ a }}</option>
                        </select>
                    </div>
                </div>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-sm text-gray-700">
                        <thead class="text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3 text-left">Obligación</th>
                                <th class="py-2 pr-3 text-left">Autoridad</th>
                                <th class="py-2 pr-3 text-left">Frecuencia</th>
                                <th class="py-2 pr-3 text-left">Siguiente fecha límite</th>
                                <th class="py-2 text-left">En el sistema</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="o in visible" :key="o.key" class="border-t border-gray-100 align-top">
                                <td class="py-2 pr-3">
                                    <p class="font-medium text-gray-900">{{ o.name }}</p>
                                    <p class="text-xs text-gray-600">{{ o.detail }}</p>
                                    <p class="text-xs text-gray-400">{{ o.channel }} · Fuente: {{ o.source }}</p>
                                </td>
                                <td class="py-2 pr-3">{{ o.authority }}</td>
                                <td class="py-2 pr-3">{{ o.frequency }}</td>
                                <td class="py-2 pr-3" :class="urgency(o)">
                                    <template v-if="o.due_at">
                                        {{ date(o.due_at) }}
                                        <span class="block text-xs font-normal text-gray-500">
                                            <template v-if="o.opens_at && o.opens_at !== o.due_at">desde {{ date(o.opens_at) }} · </template>
                                            {{ o.business_days_left >= 0 ? `${o.business_days_left} día(s) hábil(es)` : 'vencida' }}
                                        </span>
                                    </template>
                                    <template v-else>Según el evento</template>
                                </td>
                                <td class="py-2">
                                    <a v-if="o.system && links[o.system] && links[o.system]()" :href="links[o.system]().href" class="text-blue-700 hover:underline">{{ links[o.system]().label }}</a>
                                    <span v-else-if="o.system === 'pld'" class="text-gray-600">Módulo de PLD</span>
                                    <span v-else class="text-gray-400">Captura en el portal</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </DashboardLayout>
</template>
