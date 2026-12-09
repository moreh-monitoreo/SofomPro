<script setup>
import axios from 'axios';
import { reactive, ref } from 'vue';
import { useToast } from 'vue-toastification';

const props = defineProps({
    customer: { type: Object, required: true },
    regimes: { type: Object, required: true },
    uses: { type: Object, required: true },
    compact: { type: Boolean, default: false },
});

const toast = useToast();
const form = reactive({
    wants_invoice: Boolean(props.customer.wants_invoice),
    tax_name: props.customer.tax_name || '',
    tax_regime: props.customer.tax_regime || '',
    tax_zip: props.customer.tax_zip || '',
    cfdi_use: props.customer.cfdi_use || 'G03',
});
const errors = ref({});
const saving = ref(false);

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await axios.put(route('customers.fiscal', props.customer.id), form);
        toast.success(data.message);
    } catch (error) {
        const list = error.response?.data?.errors;
        if (list) errors.value = Object.fromEntries(Object.entries(list).map(([k, v]) => [k, v[0]]));
        else toast.error(error.response?.data?.message || 'No se pudieron guardar los datos fiscales.');
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <form class="space-y-3 text-sm" @submit.prevent="save">
        <label class="flex items-center gap-2 font-medium text-gray-900">
            <input v-model="form.wants_invoice" type="checkbox" class="rounded border-gray-300" />
            {{ compact ? 'Quiero factura de mis intereses y comisiones' : 'El cliente quiere factura a su nombre' }}
        </label>
        <p v-if="!form.wants_invoice" class="text-gray-600">
            Sin factura a su nombre, lo cobrado se incluye en la factura global mensual a público en general.
        </p>
        <div v-else class="grid gap-3 md:grid-cols-2">
            <div class="md:col-span-2">
                <label for="fiscal-name" class="mb-1 block font-medium text-gray-700">Nombre o razón social (como en la constancia fiscal)</label>
                <input id="fiscal-name" v-model="form.tax_name" type="text" maxlength="255" class="w-full rounded-lg border border-gray-300 p-2" />
                <p v-if="errors.tax_name" class="mt-1 text-red-600">{{ errors.tax_name }}</p>
            </div>
            <div>
                <label for="fiscal-regime" class="mb-1 block font-medium text-gray-700">Régimen fiscal</label>
                <select id="fiscal-regime" v-model="form.tax_regime" class="w-full rounded-lg border border-gray-300 p-2">
                    <option value="">Selecciona…</option>
                    <option v-for="(label, value) in regimes" :key="value" :value="value">{{ label }}</option>
                </select>
                <p v-if="errors.tax_regime" class="mt-1 text-red-600">{{ errors.tax_regime }}</p>
            </div>
            <div>
                <label for="fiscal-zip" class="mb-1 block font-medium text-gray-700">C.P. del domicilio fiscal</label>
                <input id="fiscal-zip" v-model="form.tax_zip" type="text" inputmode="numeric" maxlength="5" class="w-full rounded-lg border border-gray-300 p-2" />
                <p v-if="errors.tax_zip" class="mt-1 text-red-600">{{ errors.tax_zip }}</p>
            </div>
            <div>
                <label for="fiscal-use" class="mb-1 block font-medium text-gray-700">Uso del CFDI</label>
                <select id="fiscal-use" v-model="form.cfdi_use" class="w-full rounded-lg border border-gray-300 p-2">
                    <option v-for="(label, value) in uses" :key="value" :value="value">{{ label }}</option>
                </select>
                <p v-if="errors.cfdi_use" class="mt-1 text-red-600">{{ errors.cfdi_use }}</p>
            </div>
            <div class="flex items-end">
                <p class="text-gray-600">RFC: <strong>{{ customer.rfc || 'sin registrar' }}</strong></p>
            </div>
        </div>
        <div class="flex justify-end">
            <button type="submit" :disabled="saving" class="rounded-lg bg-gray-700 px-4 py-2 font-medium text-white hover:bg-gray-800 disabled:opacity-60">Guardar datos fiscales</button>
        </div>
    </form>
</template>
