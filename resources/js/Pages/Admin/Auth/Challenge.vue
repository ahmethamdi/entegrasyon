<script setup>
import BrandMark from '../../../Components/BrandMark.vue';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    email: { type: String, required: true },
    recoveryLeft: { type: Number, default: 0 },
});

// Telefon yoksa tek kullanımlık kurtarma koduyla girilir.
const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
const submit = () => form
    .transform((data) => (useRecovery.value ? { recovery_code: data.recovery_code } : { code: data.code }))
    .post('/yonetim/dogrula', { onFinish: () => form.reset() });
const logout = () => router.post('/yonetim/cikis');
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-stone-50 px-6">
        <div class="w-full max-w-sm">
            <BrandMark size="lg" />
            <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-stone-500">{{ $t('Yönetim') }}</p>
            <h1 class="mt-4 text-2xl font-semibold tracking-tight text-stone-900">{{ $t('Doğrulama kodu') }}</h1>
            <p class="mt-1 text-sm text-stone-600">{{ email }}</p>

            <form class="mt-8 space-y-4" @submit.prevent="submit">
                <div v-if="!useRecovery">
                    <label for="code" class="block text-sm font-medium text-stone-700">{{ $t('Authenticator uygulamasındaki 6 haneli kod') }}</label>
                    <input id="code" v-model="form.code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus placeholder="123456" class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-2 text-sm focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring">
                    <p v-if="form.errors.code" class="mt-1 text-sm text-red-700">{{ form.errors.code }}</p>
                </div>
                <div v-else>
                    <label for="recovery_code" class="block text-sm font-medium text-stone-700">{{ $t('Kurtarma kodu') }}</label>
                    <input id="recovery_code" v-model="form.recovery_code" type="text" autocomplete="off" maxlength="20" required autofocus placeholder="ABCDE-FGHIJ" class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-2 text-sm focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring">
                    <p v-if="form.errors.recovery_code" class="mt-1 text-sm text-red-700">{{ form.errors.recovery_code }}</p>
                    <p class="mt-1 text-xs text-stone-500">{{ $t('Kalan kurtarma kodu: :count', { count: recoveryLeft }) }}</p>
                </div>
                <button type="submit" :disabled="form.processing" class="w-full rounded-[10px] bg-stone-900 px-4 py-2 text-sm font-medium text-white transition hover:bg-stone-700 disabled:cursor-not-allowed disabled:opacity-50">{{ $t('Giriş yap') }}</button>
            </form>

            <div class="mt-6 flex items-center justify-between text-sm">
                <button type="button" class="text-stone-600 underline hover:text-stone-900" @click="useRecovery = !useRecovery; form.clearErrors()">
                    {{ useRecovery ? $t('Authenticator koduyla gir') : $t('Telefonum yanımda değil') }}
                </button>
                <button type="button" class="text-stone-600 underline hover:text-stone-900" @click="logout">{{ $t('Çıkış') }}</button>
            </div>
        </div>
    </div>
</template>
