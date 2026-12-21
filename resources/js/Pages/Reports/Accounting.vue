<script setup>
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    month: { type: String, required: true },
    monthLabel: { type: String, required: true },
    closed: { type: Boolean, required: true },
    entries: { type: Array, required: true },
    trialBalance: { type: Object, required: true },
    statements: { type: Object, required: true },
    accounts: { type: Array, required: true },
    types: { type: Object, required: true },
    status: { type: Object, required: true },
});

const toast = useToast();
const tab = ref('statements');
const selected = ref(props.month);
const go = () => router.get(route('reports.accounting.index'), { month: selected.value }, { preserveScroll: true });

const money = (value) => Number(value || 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN', minimumFractionDigits: 2 });
const accountName = (code) => props.accounts.find((a) => a.code === code)?.name || 'Cuenta fuera del catálogo';
const SOURCES = {
    desembolso: 'Desembolsos',
    cobro: 'Cobros',
    reverso: 'Pagos revertidos',
    devengo: 'Devengo de intereses',
    comision: 'Comisiones por apertura',
    traspaso: 'Traspasos entre etapas',
    reserva: 'Estimación preventiva',
    manual: 'Manual',
};
const open = ref({});
const toggle = (i) => (open.value[i] = !open.value[i]);

const bs = computed(() => props.statements.balance_sheet);
const results = computed(() => props.statements.income_statement);
const monthAmount = (key, line) => results.value.month[key].find((l) => l.line === line)?.amount || 0;

// Póliza manual
const blankLine = () => ({ account: '', debit: '', credit: '', reference: '', concept: '' });
const entry = useForm({ date: `${props.month}-01`, type: 'diario', concept: '', lines: [blankLine(), blankLine()] });
const debitTotal = computed(() => entry.lines.reduce((s, l) => s + Number(l.debit || 0), 0));
const creditTotal = computed(() => entry.lines.reduce((s, l) => s + Number(l.credit || 0), 0));
const balanced = computed(() => Math.abs(debitTotal.value - creditTotal.value) < 0.005 && debitTotal.value > 0);
const saveEntry = () =>
    entry.post(route('reports.accounting.entries.store'), {
        preserveScroll: true,
        onSuccess: () => {
            toast.success('Póliza registrada.');
            entry.reset();
        },
        onError: () => toast.error('Revisa los campos marcados en rojo.'),
    });
const removeEntry = (id) => {
    if (!confirm('¿Eliminar esta póliza manual? Quedará registrado en la bitácora.')) return;
    router.delete(route('reports.accounting.entries.destroy', id), { preserveScroll: true, onSuccess: () => toast.success('Póliza eliminada.') });
};
</script>

<template>
    <Head title="Contabilidad" />

    <DashboardLayout>
        <div class="flex flex-1 flex-col gap-6 p-4 pt-0">
            <div class="mt-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Link :href="route('reports.index')" class="text-sm text-blue-700 hover:underline">← Reportes</Link>
                    <h1 class="mt-1 text-2xl font-bold text-gray-900">Contabilidad · {{ monthLabel }}</h1>
                    <p class="mt-1 max-w-3xl text-sm text-gray-600">
                        Pólizas generadas de la operación de crédito más las capturadas a mano. Se pueden descargar para CONTPAQi o en Excel.
                    </p>
                </div>
                <form class="flex flex-wrap items-end gap-2" @submit.prevent="go">
                    <div>
                        <label for="acc-month" class="mb-1 block text-sm font-medium text-gray-700">Mes</label>
                        <input id="acc-month" v-model="selected" type="month" class="rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                    </div>
                    <button type="submit" class="rounded-lg bg-gray-700 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Ver</button>
                </form>
            </div>

            <div v-if="!status.validated" role="status" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                El catálogo de cuentas es provisional: contabilidad debe revisarlo (y ponerle los números de cuenta de CONTPAQi) y marcarlo como validado en
                <Link :href="route('reports.settings.index')" class="font-medium underline">Parámetros</Link>.
            </div>
            <div v-if="!closed" role="status" class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                El mes no ha cerrado: aún no incluye el devengo de intereses, la amortización de comisiones, los traspasos entre etapas ni la estimación preventiva.
            </div>
            <div v-if="statements.unknown_accounts.length" role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
                Hay movimientos en cuentas que ya no están en el catálogo: {{ statements.unknown_accounts.join(', ') }}.
            </div>

            <div class="flex flex-wrap gap-2">
                <a :href="route('reports.accounting.contpaq', { month })" class="rounded-lg bg-gray-800 px-4 py-2 text-sm font-medium text-white hover:bg-gray-900">Pólizas para CONTPAQi (TXT)</a>
                <a :href="route('reports.accounting.entries.export', { month })" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Pólizas (CSV)</a>
                <a :href="route('reports.accounting.trial-balance.export', { month })" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Balanza (CSV)</a>
                <a :href="route('reports.accounting.statements.export', { month })" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Estados financieros (CSV)</a>
            </div>

            <div class="flex gap-1 border-b border-gray-200" role="tablist">
                <button
                    v-for="(label, key) in { statements: 'Estados financieros', balance: 'Balanza', entries: `Pólizas (${entries.length})`, manual: 'Póliza manual' }"
                    :key="key"
                    type="button"
                    role="tab"
                    :aria-selected="tab === key"
                    :class="['-mb-px border-b-2 px-4 py-2 text-sm font-medium', tab === key ? 'border-gray-900 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700']"
                    @click="tab = key"
                >
                    {{ label }}
                </button>
            </div>

            <!-- Estados financieros -->
            <div v-if="tab === 'statements'" class="grid gap-6 lg:grid-cols-2">
                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-base font-semibold text-gray-900">Estado de situación financiera</h2>
                    <p class="text-xs text-gray-500">Al cierre de {{ statements.label }}</p>
                    <template v-for="(title, key) in { assets: 'Activo', liabilities: 'Pasivo', equity: 'Capital contable' }" :key="key">
                        <h3 class="mt-4 text-sm font-semibold text-gray-900">{{ title }}</h3>
                        <table class="mt-1 w-full text-sm text-gray-700">
                            <tbody>
                                <tr v-for="line in bs[key]" :key="line.line" class="border-t border-gray-100">
                                    <td class="py-1.5 pr-3">{{ line.line }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ money(line.amount) }}</td>
                                </tr>
                                <tr v-if="!bs[key].length" class="border-t border-gray-100">
                                    <td class="py-1.5 text-gray-400" colspan="2">Sin saldos</td>
                                </tr>
                            </tbody>
                        </table>
                    </template>
                    <dl class="mt-4 space-y-1 border-t border-gray-200 pt-3 text-sm">
                        <div class="flex justify-between font-semibold text-gray-900">
                            <dt>Total activo</dt>
                            <dd class="tabular-nums">{{ money(bs.total_assets) }}</dd>
                        </div>
                        <div class="flex justify-between font-semibold text-gray-900">
                            <dt>Total pasivo y capital</dt>
                            <dd class="tabular-nums">{{ money(bs.total_liabilities + bs.total_equity) }}</dd>
                        </div>
                        <div v-if="bs.difference !== 0" class="flex justify-between text-red-700">
                            <dt>Diferencia</dt>
                            <dd class="tabular-nums">{{ money(bs.difference) }}</dd>
                        </div>
                    </dl>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-5">
                    <h2 class="text-base font-semibold text-gray-900">Estado de resultados</h2>
                    <p class="text-xs text-gray-500">Del mes y del ejercicio (enero a {{ statements.label }})</p>
                    <table class="mt-3 w-full text-sm text-gray-700">
                        <thead class="text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3 text-left">Concepto</th>
                                <th class="py-2 pr-3 text-right">Mes</th>
                                <th class="py-2 text-right">Ejercicio</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="(title, key) in { income: 'Ingresos', expenses: 'Gastos' }" :key="key">
                                <tr class="border-t border-gray-200">
                                    <td class="pt-3 font-semibold text-gray-900" colspan="3">{{ title }}</td>
                                </tr>
                                <tr v-for="line in results.year[key]" :key="line.line" class="border-t border-gray-100">
                                    <td class="py-1.5 pr-3">{{ line.line }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ money(monthAmount(key, line.line)) }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ money(line.amount) }}</td>
                                </tr>
                            </template>
                            <tr class="border-t-2 border-gray-300 font-semibold text-gray-900">
                                <td class="py-2 pr-3">Resultado neto</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ money(results.month.net) }}</td>
                                <td class="py-2 text-right tabular-nums">{{ money(results.year.net) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            </div>

            <!-- Balanza -->
            <section v-if="tab === 'balance'" class="overflow-x-auto rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-base font-semibold text-gray-900">Balanza de comprobación de {{ monthLabel }}</h2>
                <table class="mt-3 w-full text-sm text-gray-700">
                    <thead class="text-xs uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-3 text-left">Cuenta</th>
                            <th class="py-2 pr-3 text-left">Nombre</th>
                            <th class="py-2 pr-3 text-left">Agrupador SAT</th>
                            <th class="py-2 pr-3 text-right">Saldo inicial</th>
                            <th class="py-2 pr-3 text-right">Cargos</th>
                            <th class="py-2 pr-3 text-right">Abonos</th>
                            <th class="py-2 text-right">Saldo final</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in trialBalance.rows" :key="row.code" class="border-t border-gray-100">
                            <td class="py-1.5 pr-3 font-mono">{{ row.code }}</td>
                            <td class="py-1.5 pr-3">{{ row.name }}</td>
                            <td class="py-1.5 pr-3 font-mono text-gray-500">{{ row.sat_code || '—' }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ money(row.nature === 'A' ? -row.opening : row.opening) }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ money(row.debit) }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ money(row.credit) }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ money(row.closing_by_nature) }}</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-gray-300 font-semibold text-gray-900">
                            <td class="py-2" colspan="4">Totales</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ money(trialBalance.totals.debit) }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ money(trialBalance.totals.credit) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </section>

            <!-- Pólizas -->
            <section v-if="tab === 'entries'" class="rounded-lg border border-gray-200 bg-white p-5">
                <p v-if="!entries.length" class="text-sm text-gray-500">No hay pólizas en este mes.</p>
                <ul class="divide-y divide-gray-100">
                    <li v-for="(e, i) in entries" :key="i" class="py-2">
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" class="flex flex-1 flex-wrap items-center gap-3 text-left" :aria-expanded="!!open[i]" @click="toggle(i)">
                                <span class="w-24 text-sm text-gray-500">{{ e.date }}</span>
                                <span class="w-24 text-sm">{{ types[e.type] }} {{ e.number }}</span>
                                <span class="flex-1 text-sm font-medium text-gray-900">{{ e.concept }}</span>
                                <span class="rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{{ SOURCES[e.source] || e.source }}</span>
                                <span class="w-32 text-right text-sm tabular-nums">{{ money(e.debit) }}</span>
                            </button>
                            <button v-if="e.source === 'manual'" type="button" class="text-sm text-red-700 hover:underline" @click="removeEntry(e.id)">Eliminar</button>
                        </div>
                        <table v-if="open[i]" class="mt-2 w-full text-sm text-gray-700">
                            <thead class="text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="py-1 pr-3 text-left">Cuenta</th>
                                    <th class="py-1 pr-3 text-left">Referencia</th>
                                    <th class="py-1 pr-3 text-left">Concepto</th>
                                    <th class="py-1 pr-3 text-right">Cargo</th>
                                    <th class="py-1 text-right">Abono</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(l, j) in e.lines" :key="j" class="border-t border-gray-100">
                                    <td class="py-1 pr-3"><span class="font-mono">{{ l.account }}</span> {{ accountName(l.account) }}</td>
                                    <td class="py-1 pr-3">{{ l.reference }}</td>
                                    <td class="py-1 pr-3">{{ l.concept }}</td>
                                    <td class="py-1 pr-3 text-right tabular-nums">{{ l.debit ? money(l.debit) : '' }}</td>
                                    <td class="py-1 text-right tabular-nums">{{ l.credit ? money(l.credit) : '' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </li>
                </ul>
            </section>

            <!-- Póliza manual -->
            <section v-if="tab === 'manual'" class="rounded-lg border border-gray-200 bg-white p-5">
                <h2 class="text-base font-semibold text-gray-900">Registrar póliza manual</h2>
                <p class="text-sm text-gray-600">Para lo que no sale de la operación de crédito: gastos, nómina, aportaciones de capital, fondeo, saldos iniciales, castigos…</p>
                <form class="mt-4 space-y-4" @submit.prevent="saveEntry">
                    <div class="grid gap-4 md:grid-cols-4">
                        <div>
                            <label for="je-date" class="mb-1 block text-sm font-medium text-gray-700">Fecha</label>
                            <input id="je-date" v-model="entry.date" type="date" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                            <p v-if="entry.errors.date" class="mt-1 text-xs text-red-600">{{ entry.errors.date }}</p>
                        </div>
                        <div>
                            <label for="je-type" class="mb-1 block text-sm font-medium text-gray-700">Tipo</label>
                            <select id="je-type" v-model="entry.type" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm">
                                <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div class="md:col-span-2">
                            <label for="je-concept" class="mb-1 block text-sm font-medium text-gray-700">Concepto</label>
                            <input id="je-concept" v-model="entry.concept" type="text" maxlength="100" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" />
                            <p v-if="entry.errors.concept" class="mt-1 text-xs text-red-600">{{ entry.errors.concept }}</p>
                        </div>
                    </div>
                    <table class="w-full text-sm text-gray-700">
                        <thead class="text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-2 text-left">Cuenta</th>
                                <th class="py-2 pr-2 text-left">Referencia</th>
                                <th class="py-2 pr-2 text-left">Concepto</th>
                                <th class="py-2 pr-2 text-right">Cargo</th>
                                <th class="py-2 pr-2 text-right">Abono</th>
                                <th><span class="sr-only">Quitar</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in entry.lines" :key="i" class="border-t border-gray-100 align-top">
                                <td class="py-1 pr-2">
                                    <select v-model="l.account" class="w-64 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Cuenta del movimiento ${i + 1}`">
                                        <option value="">Elige…</option>
                                        <option v-for="a in accounts" :key="a.code" :value="a.code">{{ a.code }} · {{ a.name }}</option>
                                    </select>
                                    <p v-if="entry.errors[`lines.${i}.account`]" class="mt-1 text-xs text-red-600">{{ entry.errors[`lines.${i}.account`] }}</p>
                                </td>
                                <td class="py-1 pr-2"><input v-model="l.reference" type="text" maxlength="30" class="w-28 rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Referencia del movimiento ${i + 1}`" /></td>
                                <td class="py-1 pr-2"><input v-model="l.concept" type="text" maxlength="100" class="w-full rounded-lg border border-gray-300 bg-gray-50 p-2 text-sm" :aria-label="`Concepto del movimiento ${i + 1}`" /></td>
                                <td class="py-1 pr-2">
                                    <input v-model="l.debit" type="number" step="0.01" min="0" class="w-32 rounded-lg border border-gray-300 bg-gray-50 p-2 text-right text-sm" :aria-label="`Cargo del movimiento ${i + 1}`" />
                                    <p v-if="entry.errors[`lines.${i}.debit`]" class="mt-1 max-w-[10rem] text-xs text-red-600">{{ entry.errors[`lines.${i}.debit`] }}</p>
                                </td>
                                <td class="py-1 pr-2"><input v-model="l.credit" type="number" step="0.01" min="0" class="w-32 rounded-lg border border-gray-300 bg-gray-50 p-2 text-right text-sm" :aria-label="`Abono del movimiento ${i + 1}`" /></td>
                                <td class="py-1 pt-3">
                                    <button v-if="entry.lines.length > 2" type="button" class="text-sm text-red-700 hover:underline" @click="entry.lines.splice(i, 1)">Quitar</button>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-gray-300 font-semibold">
                                <td colspan="3" class="py-2">
                                    <button type="button" class="text-sm font-medium text-blue-700 hover:underline" @click="entry.lines.push(blankLine())">+ Agregar movimiento</button>
                                </td>
                                <td class="py-2 pr-2 text-right tabular-nums">{{ money(debitTotal) }}</td>
                                <td class="py-2 pr-2 text-right tabular-nums">{{ money(creditTotal) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                    <p v-if="entry.errors.lines" class="text-sm text-red-600">{{ entry.errors.lines }}</p>
                    <button type="submit" :disabled="entry.processing || !balanced" class="rounded-lg bg-gray-800 px-4 py-2 text-sm font-medium text-white hover:bg-gray-900 disabled:opacity-50">
                        Registrar póliza
                    </button>
                    <span v-if="!balanced" class="ml-3 text-sm text-gray-500">Los cargos y los abonos deben cuadrar.</span>
                </form>
            </section>
        </div>
    </DashboardLayout>
</template>
