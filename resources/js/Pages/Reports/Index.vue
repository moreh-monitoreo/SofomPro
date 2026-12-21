<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { BarElement, CategoryScale, Chart as ChartJS, Legend, LinearScale, Tooltip } from 'chart.js';
import { computed, reactive, ref } from 'vue';
import { Bar } from 'vue-chartjs';

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip, Legend);

const props = defineProps({
    report: { type: Object, required: true },
    filters: { type: Object, required: true },
    buckets: { type: Object, required: true },
    reserves: { type: Object, required: true },
});

const reserveMonth = ref(sicDefault());
function sicDefault() {
    const d = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}
const reserveMax = computed(() => Math.max(...props.reserves.buckets.map((b) => b.reserve), 1));
const signedMoney = (value) => (value === null || value === undefined ? '—' : `${value > 0 ? '+' : ''}${money(value)}`);

const form = reactive({ ...props.filters });
const apply = () => router.get(route('reports.index'), form, { preserveScroll: true, replace: true });

const money = (value) => Number(value || 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN', maximumFractionDigits: 0 });
const percent = (value) => (value === null || value === undefined ? '—' : `${Number(value).toLocaleString('es-MX', { maximumFractionDigits: 1 })}%`);

// Colores por función: serie 1 azul, serie 2 naranja; rejilla y ejes discretos
const SERIES_1 = '#2a78d6';
const SERIES_2 = '#eb6834';
const GRID = '#e1e0d9';
const MUTED = '#898781';

const baseOptions = (single) => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { display: !single, position: 'top', align: 'start', labels: { boxWidth: 12, boxHeight: 12, color: '#52514e' } },
        tooltip: { callbacks: { label: (ctx) => `${ctx.dataset.label}: ${money(ctx.parsed.y)}` } },
    },
    scales: {
        x: { grid: { display: false }, ticks: { color: MUTED }, border: { color: '#c3c2b7' } },
        y: {
            beginAtZero: true,
            grid: { color: GRID },
            border: { display: false },
            ticks: { color: MUTED, callback: (v) => money(v) },
        },
    },
});

const bar = (label, data, color) => ({
    label,
    data,
    backgroundColor: color,
    borderRadius: { topLeft: 4, topRight: 4 },
    borderSkipped: 'bottom',
    borderColor: '#fcfcfb',
    borderWidth: { left: 1, right: 1 },
    maxBarThickness: 36,
});

const placement = computed(() => props.report.placement);
const collections = computed(() => props.report.collections);
const delinquency = computed(() => props.report.delinquency);

const placementChart = computed(() => ({
    labels: placement.value.months.map((m) => m.label),
    datasets: [bar('Monto colocado', placement.value.months.map((m) => m.amount), SERIES_1)],
}));

const collectionsChart = computed(() => ({
    labels: collections.value.months.map((m) => m.label),
    datasets: [
        bar('Esperado', collections.value.months.map((m) => m.expected), SERIES_1),
        bar('Cobrado', collections.value.months.map((m) => m.collected), SERIES_2),
    ],
}));

const agingMax = computed(() => Math.max(...props.report.aging.map((b) => b.balance), 1));
const showTables = ref(false);

// Mes cerrado más reciente para la base de Buró / Círculo
const lastMonth = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1);
const sicPeriod = ref(`${lastMonth.getFullYear()}-${String(lastMonth.getMonth() + 1).padStart(2, '0')}`);
</script>

<template>
    <Head title="Reportes" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">Reportes</h1>
                    <p class="mt-1 text-sm text-gray-600">
                        Colocación y cobranza del periodo elegido. La cartera por antigüedad y la morosidad son a hoy.
                    </p>
                </div>
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="apply">
                    <div>
                        <label for="report-from" class="mb-1 block text-sm font-medium text-gray-700">Desde</label>
                        <input id="report-from" v-model="form.from" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                    </div>
                    <div>
                        <label for="report-to" class="mb-1 block text-sm font-medium text-gray-700">Hasta</label>
                        <input id="report-to" v-model="form.to" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                    </div>
                    <button type="submit" class="rounded-lg bg-gray-700 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Aplicar</button>
                    <Link :href="route('reports.accounting.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Contabilidad
                    </Link>
                    <Link :href="route('reports.regulatory.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Regulatorios
                    </Link>
                    <Link :href="route('reports.settings.index')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Parámetros
                    </Link>
                </form>
            </div>

            <div class="flex flex-wrap items-end justify-between gap-3 rounded-lg border border-gray-200 bg-white p-4">
                <div>
                    <p class="font-semibold text-gray-900">Base para el reporte a Buró o Círculo de Crédito</p>
                    <p class="text-sm text-gray-600">
                        Foto de cada crédito al cierre del mes (saldos, atraso y forma de pago MOP). Se guarda cada mes automáticamente;
                        el archivo en formato INTF para TransUnion se arma con el Anexo D del contrato.
                    </p>
                </div>
                <div class="flex items-end gap-2">
                    <div>
                        <label for="sic-period" class="mb-1 block text-sm font-medium text-gray-700">Mes</label>
                        <input id="sic-period" v-model="sicPeriod" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                    </div>
                    <a :href="route('reports.credit-bureau.export', { period: sicPeriod })" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Descargar CSV</a>
                </div>
            </div>

            <!-- Cifras principales -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-lg border border-gray-200 bg-white p-5">
                    <p class="text-sm text-gray-600">Colocado en el periodo</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900">{{ money(placement.amount) }}</p>
                    <p class="text-xs text-gray-500">{{ placement.count }} crédito(s) · promedio {{ money(placement.average) }}</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white p-5">
                    <p class="text-sm text-gray-600">Cartera vigente (saldo de capital)</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900">{{ money(delinquency.portfolio_balance) }}</p>
                    <p class="text-xs text-gray-500">{{ delinquency.loans }} crédito(s) activos</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white p-5">
                    <p class="text-sm text-gray-600">Índice de morosidad</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900">{{ percent(delinquency.index) }}</p>
                    <p class="text-xs text-gray-500">
                        {{ money(delinquency.overdue_balance) }} con atraso · más de 90 días: {{ percent(delinquency.index_90) }}
                    </p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white p-5">
                    <p class="text-sm text-gray-600">Cobranza real contra esperada</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900">{{ percent(collections.efficiency) }}</p>
                    <p class="text-xs text-gray-500">{{ money(collections.collected) }} de {{ money(collections.expected) }}</p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-base font-semibold text-gray-900">Colocación por mes</h2>
                    <p class="text-xs text-gray-500">Monto desembolsado (o aprobado, en créditos anteriores al registro de desembolsos).</p>
                    <div class="mt-4 h-72">
                        <Bar :data="placementChart" :options="baseOptions(true)" aria-label="Monto colocado por mes" />
                    </div>
                    <div v-if="placement.by_product.length" class="mt-3 flex flex-wrap gap-4 text-xs text-gray-600">
                        <span v-for="product in placement.by_product" :key="product.type">
                            {{ product.type === 'FUNERARIO' ? 'Con garantía (plan funerario)' : 'Personal' }}:
                            <strong class="text-gray-900">{{ product.count }}</strong> · {{ money(product.amount) }}
                        </span>
                    </div>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-base font-semibold text-gray-900">Cobranza esperada contra real</h2>
                    <p class="text-xs text-gray-500">Esperado: cuotas que vencían en el mes. Cobrado: pagos registrados en el mes (sin los revertidos).</p>
                    <div class="mt-4 h-72">
                        <Bar :data="collectionsChart" :options="baseOptions(false)" aria-label="Cobranza esperada y cobrada por mes" />
                    </div>
                </section>
            </div>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">Cartera por antigüedad</h2>
                        <p class="text-xs text-gray-500">
                            Saldo de capital de los créditos activos según los días de atraso de su cuota más antigua. Dentro de los días de gracia cuenta como al corriente.
                        </p>
                    </div>
                    <a :href="route('reports.aging.export')" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Descargar detalle (CSV)
                    </a>
                </div>
                <table class="mt-4 w-full text-left text-sm text-gray-700">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-4">Tramo</th>
                            <th class="py-2 pr-4 text-right">Créditos</th>
                            <th class="py-2 pr-4 text-right">Saldo de capital</th>
                            <th class="py-2 pr-4 text-right">Monto vencido</th>
                            <th class="hidden w-1/3 py-2 md:table-cell"><span class="sr-only">Proporción</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="bucket in report.aging" :key="bucket.key" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium text-gray-900">{{ bucket.label }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ bucket.count }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ money(bucket.balance) }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ money(bucket.overdue_amount) }}</td>
                            <td class="hidden py-2 md:table-cell">
                                <div class="h-3 rounded-r" :style="{ width: `${(bucket.balance / agingMax) * 100}%`, minWidth: bucket.balance > 0 ? '4px' : '0', background: SERIES_1 }"></div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">Reservas preventivas para riesgos crediticios</h2>
                        <p class="text-xs text-gray-500">A hoy, con los parámetros vigentes: {{ reserves.method }} · base: {{ reserves.base }}.</p>
                    </div>
                    <div class="flex flex-wrap items-end gap-2">
                        <a :href="route('reports.reserves.export')" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Detalle a hoy (CSV)
                        </a>
                        <div>
                            <label for="reserve-month" class="mb-1 block text-xs font-medium text-gray-600">Cierre de mes</label>
                            <input id="reserve-month" v-model="reserveMonth" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                        </div>
                        <a :href="route('reports.reserves.export', { period: reserveMonth })" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Descargar cierre (CSV)
                        </a>
                    </div>
                </div>

                <div v-if="!reserves.status.validated" role="status" class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <strong>Parámetros provisionales, sin validar por contabilidad.</strong>
                    Los porcentajes son de ejemplo hasta que se capturen y validen los definitivos en
                    <Link :href="route('reports.settings.index')" class="font-medium underline">Parámetros</Link>.
                </div>

                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <div class="rounded-lg border border-gray-200 p-4">
                        <p class="text-sm text-gray-600">Reserva total</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">{{ money(reserves.totals.reserve) }}</p>
                        <p class="text-xs text-gray-500">{{ percent(reserves.totals.reserve_rate) }} de {{ money(reserves.totals.base_balance) }}</p>
                    </div>
                    <div class="rounded-lg border border-gray-200 p-4">
                        <p class="text-sm text-gray-600">Cartera en etapa 3</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">{{ money(reserves.totals.stage3_balance) }}</p>
                        <p class="text-xs text-gray-500">Cobertura de la reserva: {{ percent(reserves.totals.coverage) }}</p>
                    </div>
                    <div class="rounded-lg border border-gray-200 p-4">
                        <p class="text-sm text-gray-600">Cambio contra el último cierre</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900">{{ signedMoney(reserves.change) }}</p>
                        <p class="text-xs text-gray-500">
                            <template v-if="reserves.previous">{{ reserves.previous.label }}: {{ money(reserves.previous.reserve) }}</template>
                            <template v-else>Aún no hay cierres guardados</template>
                        </p>
                    </div>
                    <div class="rounded-lg border border-gray-200 p-4">
                        <p class="text-sm text-gray-600">Por etapa</p>
                        <ul class="mt-1 space-y-0.5 text-sm text-gray-700">
                            <li v-for="stage in reserves.stages" :key="stage.stage" class="flex justify-between gap-2">
                                <span>{{ stage.label }}</span>
                                <span class="tabular-nums">{{ money(stage.reserve) }}</span>
                            </li>
                        </ul>
                    </div>
                </div>

                <table class="mt-4 w-full text-left text-sm text-gray-700">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-4">Tramo</th>
                            <th class="py-2 pr-4">Etapa</th>
                            <th class="py-2 pr-4 text-right">Créditos</th>
                            <th class="py-2 pr-4 text-right">Saldo base</th>
                            <th class="py-2 pr-4 text-right">% de reserva</th>
                            <th class="py-2 pr-4 text-right">Reserva</th>
                            <th class="hidden w-1/4 py-2 md:table-cell"><span class="sr-only">Proporción</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="bucket in reserves.buckets" :key="bucket.key" class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium text-gray-900">{{ bucket.label }}</td>
                            <td class="py-2 pr-4">{{ bucket.stage }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ bucket.count }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ money(bucket.base_balance) }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ percent(bucket.effective_rate ?? bucket.rate) }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ money(bucket.reserve) }}</td>
                            <td class="hidden py-2 md:table-cell">
                                <div class="h-3 rounded-r" :style="{ width: `${(bucket.reserve / reserveMax) * 100}%`, minWidth: bucket.reserve > 0 ? '4px' : '0', background: SERIES_2 }"></div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="mt-2 text-xs text-gray-500">Si un producto tiene porcentaje propio para un tramo, el detalle en CSV muestra el que se aplicó a cada crédito.</p>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5">
                <button type="button" class="text-sm font-medium text-blue-700 hover:underline" @click="showTables = !showTables">
                    {{ showTables ? 'Ocultar' : 'Ver' }} las cifras por mes en tabla
                </button>
                <div v-if="showTables" class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm text-gray-700">
                        <thead class="text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-4">Mes</th>
                                <th class="py-2 pr-4 text-right">Créditos colocados</th>
                                <th class="py-2 pr-4 text-right">Monto colocado</th>
                                <th class="py-2 pr-4 text-right">Cobranza esperada</th>
                                <th class="py-2 pr-4 text-right">Cobrado</th>
                                <th class="py-2 text-right">Cobrado / esperado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(month, index) in placement.months" :key="month.month" class="border-t border-gray-100">
                                <td class="py-2 pr-4">{{ month.label }}</td>
                                <td class="py-2 pr-4 text-right tabular-nums">{{ month.count }}</td>
                                <td class="py-2 pr-4 text-right tabular-nums">{{ money(month.amount) }}</td>
                                <td class="py-2 pr-4 text-right tabular-nums">{{ money(collections.months[index]?.expected) }}</td>
                                <td class="py-2 pr-4 text-right tabular-nums">{{ money(collections.months[index]?.collected) }}</td>
                                <td class="py-2 text-right tabular-nums">{{ percent(collections.months[index]?.efficiency) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </DashboardLayout>
</template>
