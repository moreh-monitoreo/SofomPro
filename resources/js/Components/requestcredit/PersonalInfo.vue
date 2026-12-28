<template>
    <div class="space-y-6">
        <h2 class="text-lg font-medium text-gray-900">Información Personal</h2>

        <form class="space-y-4">
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Nombre
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.name"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.name
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('name')"
                    />
                    <span v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Segundo Nombre
                    </label>
                    <input
                        v-model="form.second_name"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.second_name
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                    />
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Primer Apellido
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.last_name"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.last_name
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('last_name')"
                    />
                    <span v-if="errors.last_name" class="mt-1 text-sm text-red-600">{{ errors.last_name }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Segundo Apellido
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.maiden_name"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.maiden_name
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('maiden_name')"
                    />
                    <span v-if="errors.maiden_name" class="mt-1 text-sm text-red-600">{{ errors.maiden_name }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Género
                        <span class="text-red-500">*</span>
                    </label>
                    <select
                        v-model="form.gender"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.gender
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('gender')"
                    >
                        <option value="">Seleccione un género</option>
                        <option value="Femenino">Femenino</option>
                        <option value="Masculino">Masculino</option>
                    </select>
                    <span v-if="errors.gender" class="mt-1 text-sm text-red-600">{{ errors.gender }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Fecha de Nacimiento
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.birthday"
                        type="date"
                        :min="minBirthday"
                        :max="maxBirthday"
                        autocomplete="bday"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.birthday
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @change="validateField('birthday')"
                        @blur="validateField('birthday')"
                    />
                    <span v-if="errors.birthday" class="mt-1 text-sm text-red-600">{{ errors.birthday }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        RFC
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.rfc"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.rfc
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('rfc')"
                    />
                    <span v-if="errors.rfc" class="mt-1 text-sm text-red-600">{{ errors.rfc }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        CURP
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.curp"
                        type="text"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.curp
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('curp')"
                    />
                    <span v-if="errors.curp" class="mt-1 text-sm text-red-600">{{ errors.curp }}</span>
                </div>

                <div>
                    <label for="ine-key" class="block text-sm font-medium text-gray-700">
                        Clave de elector (INE)
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        id="ine-key"
                        v-model="form.ine_key"
                        type="text"
                        maxlength="18"
                        autocomplete="off"
                        :class="[
                            'mt-1 block w-full rounded-md uppercase shadow-sm transition-colors duration-200',
                            errors.ine_key
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('ine_key')"
                    />
                    <p class="mt-1 text-xs text-gray-500">Viene al frente de tu credencial como "Clave de elector": 18 letras y números.</p>
                    <span v-if="errors.ine_key" class="mt-1 text-sm text-red-600">{{ errors.ine_key }}</span>
                </div>

                <div>
                    <label for="efirma-serial" class="block text-sm font-medium text-gray-700">
                        Número de serie de la e.firma (opcional)
                    </label>
                    <input
                        id="efirma-serial"
                        v-model="form.efirma_serial"
                        type="text"
                        inputmode="numeric"
                        maxlength="20"
                        autocomplete="off"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.efirma_serial
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('efirma_serial')"
                    />
                    <p class="mt-1 text-xs text-gray-500">Solo si tienes e.firma del SAT: son 20 dígitos. Si no tienes, déjalo vacío.</p>
                    <span v-if="errors.efirma_serial" class="mt-1 text-sm text-red-600">{{ errors.efirma_serial }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Estado
                        <span class="text-red-500">*</span>
                    </label>
                    <select
                        v-model="form.state"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.state
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('state')"
                    >
                        <option value="">Seleccione un estado</option>
                        <option value="Aguascalientes">Aguascalientes</option>
                        <option value="Baja California">Baja California</option>
                        <option value="Baja California Sur">Baja California Sur</option>
                        <option value="Campeche">Campeche</option>
                        <option value="Coahuila de Zaragoza">Coahuila de Zaragoza</option>
                        <option value="Colima">Colima</option>
                        <option value="Chiapas">Chiapas</option>
                        <option value="Chihuahua">Chihuahua</option>
                        <option value="Ciudad de México">Ciudad de México</option>
                        <option value="Durango">Durango</option>
                        <option value="Guanajuato">Guanajuato</option>
                        <option value="Guerrero">Guerrero</option>
                        <option value="Hidalgo">Hidalgo</option>
                        <option value="Jalisco">Jalisco</option>
                        <option value="México">México</option>
                        <option value="Michoacán de Ocampo">Michoacán de Ocampo</option>
                        <option value="Morelos">Morelos</option>
                        <option value="Nayarit">Nayarit</option>
                        <option value="Nuevo León">Nuevo León</option>
                        <option value="Oaxaca">Oaxaca</option>
                        <option value="Puebla">Puebla</option>
                        <option value="Querétaro">Querétaro</option>
                        <option value="Quintana Roo">Quintana Roo</option>
                        <option value="San Luis Potosí">San Luis Potosí</option>
                        <option value="Sinaloa">Sinaloa</option>
                        <option value="Sonora">Sonora</option>
                        <option value="Tabasco">Tabasco</option>
                        <option value="Tamaulipas">Tamaulipas</option>
                        <option value="Tlaxcala">Tlaxcala</option>
                        <option value="Veracruz de Ignacio de la Llave">Veracruz de Ignacio de la Llave</option>
                        <option value="Yucatán">Yucatán</option>
                        <option value="Zacatecas">Zacatecas</option>
                    </select>
                    <span v-if="errors.state" class="mt-1 text-sm text-red-600">{{ errors.state }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Correo electrónico
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.email"
                        type="email"
                        placeholder="correo@ejemplo.com"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.email
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('email')"
                    />
                    <span v-if="errors.email" class="mt-1 text-sm text-red-600">{{ errors.email }}</span>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">
                        Teléfono (10 dígitos)
                        <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.phone"
                        type="tel"
                        placeholder="6671234567"
                        :class="[
                            'mt-1 block w-full rounded-md shadow-sm transition-colors duration-200',
                            errors.phone
                                ? 'border-red-300 focus:border-red-500 focus:ring-red-500'
                                : 'border-gray-300 focus:border-blue-500 focus:ring-blue-500',
                        ]"
                        @blur="validateField('phone')"
                    />
                    <span v-if="errors.phone" class="mt-1 text-sm text-red-600">{{ errors.phone }}</span>
                </div>
            </div>

            <div class="space-y-3 rounded-md border border-gray-200 bg-gray-50 p-4">
                <label class="flex items-start gap-3 text-sm text-gray-700">
                    <input
                        v-model="form.accept_privacy"
                        type="checkbox"
                        class="mt-1 rounded border-gray-300 text-vermilion-500 focus:ring-vermilion-500"
                        @change="validateField('accept_privacy')"
                    />
                    <span>
                        He leído y acepto el
                        <a :href="route('site.privacy')" target="_blank" class="font-semibold text-vermilion-500 underline">Aviso de Privacidad</a>.
                        <span class="text-red-500">*</span>
                    </span>
                </label>
                <span v-if="errors.accept_privacy" class="block text-sm text-red-600">{{ errors.accept_privacy }}</span>

                <label class="flex items-start gap-3 text-sm text-gray-700">
                    <input
                        v-model="form.authorize_credit_check"
                        type="checkbox"
                        class="mt-1 rounded border-gray-300 text-vermilion-500 focus:ring-vermilion-500"
                        @change="validateField('authorize_credit_check')"
                    />
                    <span>
                        Autorizo la consulta de mis datos en Sociedades de Información Crediticia (Buró de Crédito y Círculo de Crédito),
                        como se explica en la sección 4 del
                        <a :href="route('site.privacy')" target="_blank" class="font-semibold text-vermilion-500 underline">Aviso de Privacidad</a>.
                        <span class="text-red-500">*</span>
                    </span>
                </label>
                <span v-if="errors.authorize_credit_check" class="block text-sm text-red-600">{{ errors.authorize_credit_check }}</span>
            </div>

            <div class="flex justify-end mt-4">
                <button
                    type="button"
                    class="rounded-md bg-vermilion-500 px-4 py-2 text-white hover:bg-vermilion-600 transition-colors duration-200"
                    @click="handleSubmit"
                >
                    Siguiente
                </button>
            </div>
        </form>
    </div>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue';
import { useRequestCreditStore } from '@/stores/requestCredit';

const isoDate = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const today = new Date();
const maxBirthday = isoDate(new Date(today.getFullYear() - 18, today.getMonth(), today.getDate()));
const minBirthday = '1900-01-01';

const store = useRequestCreditStore();
const form = ref({ ...store.personalInfo });
const errors = ref({});

// Cargar datos existentes si los hay
onMounted(() => {
    if (store.personalInfo) {
        form.value = { ...store.personalInfo };
    }
});

// Actualizar datos del store cuando cambie el formulario local
watch(
    form,
    (newValue) => {
        store.updatePersonalInfo(newValue);
    },
    { deep: true },
);

const validateField = (field) => {
    errors.value[field] = '';

    switch (field) {
        case 'name':
        case 'last_name':
        case 'maiden_name':
        case 'gender':
        case 'state':
            if (!form.value[field]) {
                errors.value[field] = 'Este campo es requerido';
            }
            break;
        case 'birthday':
            if (!form.value.birthday) {
                errors.value.birthday = 'Este campo es requerido';
            } else if (form.value.birthday > maxBirthday) {
                errors.value.birthday = 'Debes ser mayor de edad para solicitar un préstamo';
            } else if (form.value.birthday < minBirthday) {
                errors.value.birthday = 'La fecha no es válida';
            }
            break;
        case 'email':
            if (!form.value.email) {
                errors.value.email = 'El correo es requerido';
            } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email)) {
                errors.value.email = 'El correo no es válido';
            }
            break;
        case 'phone':
            if (!form.value.phone) {
                errors.value.phone = 'El teléfono es requerido';
            } else if (!/^[0-9]{10}$/.test(form.value.phone)) {
                errors.value.phone = 'El teléfono debe tener 10 dígitos';
            }
            break;
        case 'accept_privacy':
            if (!form.value.accept_privacy) {
                errors.value.accept_privacy = 'Debes aceptar el Aviso de Privacidad para continuar';
            }
            break;
        case 'authorize_credit_check':
            if (!form.value.authorize_credit_check) {
                errors.value.authorize_credit_check = 'Debes autorizar la consulta en Sociedades de Información Crediticia para continuar';
            }
            break;
        case 'rfc':
            if (!form.value.rfc) {
                errors.value.rfc = 'El RFC es requerido';
            } else {
                const rfcRegex = /^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/;
                if (!rfcRegex.test(form.value.rfc)) {
                    errors.value.rfc = 'El RFC no es válido';
                }
            }
            break;
        case 'curp':
            if (!form.value.curp) {
                errors.value.curp = 'La CURP es requerida';
            } else {
                const curpRegex = /^[A-Z]{4}[0-9]{6}[HM][A-Z]{5}[0-9A-Z]{2}$/;
                if (!curpRegex.test(form.value.curp)) {
                    errors.value.curp = 'La CURP no es válida';
                }
            }
            break;
        case 'ine_key': {
            const key = (form.value.ine_key || '').toUpperCase().replace(/\s+/g, '');
            const match = key.match(/^[A-Z]{6}(\d{6})\d{2}[HM][0-9A-Z]{3}$/);
            if (!key) {
                errors.value.ine_key = 'La clave de elector es requerida';
            } else if (!match) {
                errors.value.ine_key = 'La clave de elector no es válida (18 caracteres)';
            } else if (form.value.birthday && match[1] !== String(form.value.birthday).replaceAll('-', '').slice(2, 8)) {
                errors.value.ine_key = 'La clave de elector no coincide con tu fecha de nacimiento';
            }
            break;
        }
        case 'efirma_serial': {
            const serial = (form.value.efirma_serial || '').replace(/\s+/g, '');
            if (serial && !/^\d{20}$/.test(serial)) {
                errors.value.efirma_serial = 'Son 20 dígitos (déjalo vacío si no tienes e.firma)';
            }
            break;
        }
    }
};

const validateForm = () => {
    const requiredFields = ['name', 'last_name', 'maiden_name', 'gender', 'birthday', 'rfc', 'curp', 'ine_key', 'efirma_serial', 'state', 'email', 'phone', 'accept_privacy', 'authorize_credit_check'];
    requiredFields.forEach(field => validateField(field));
    return !Object.values(errors.value).some(error => error !== '');
};

const handleSubmit = async () => {
    form.value.curp = (form.value.curp || '').toUpperCase().trim();
    form.value.rfc = (form.value.rfc || '').toUpperCase().trim();
    form.value.ine_key = (form.value.ine_key || '').toUpperCase().replace(/\s+/g, '');
    form.value.efirma_serial = (form.value.efirma_serial || '').replace(/\s+/g, '');
    if (validateForm()) {
        await store.sendPersonalInfo();
    } else {
        store.setErrors({ submit: 'Revisa los campos marcados en rojo antes de continuar.' });
    }
};

</script>

<style scoped>
.transition-colors {
    transition: all 0.2s ease-in-out;
}
</style>
