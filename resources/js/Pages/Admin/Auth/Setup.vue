<script setup>
import BrandMark from '../../../Components/BrandMark.vue';
import { router, useForm } from '@inertiajs/vue3';

// İlk kurulum: QR okutulur, ilk kod girilince iki adımlı doğrulama açılır.
// Sır onaylanana kadar yalnız oturumda durur; sayfa yenilense de aynı kalır.
defineProps({
    qrSvg: { type: String, required: true },
    secret: { type: String, required: true },
    email: { type: String, required: true },
});

const form = useForm({ code: '' });
const submit = () => form.post('/yonetim/kurulum', { onFinish: () => form.reset('code') });
const logout = () => router.post('/yonetim/cikis');
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-stone-50 px-6 py-10">
        <div class="w-full max-w-md">
            <BrandMark size="lg" />
            <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-stone-500">{{ $t('Yönetim') }}</p>
            <h1 class="mt-4 text-2xl font-semibold tracking-tight text-stone-900">{{ $t('İki adımlı doğrulamayı kur') }}</h1>
            <p class="mt-1 text-sm text-stone-600">{{ $t('Yönetim girişi için zorunlu. Google Authenticator, Microsoft Authenticator ya da 1Password gibi bir uygulama kullan.') }}</p>

            <ol class="mt-6 space-y-5 text-sm text-stone-700">
                <li>
                    <p class="font-medium text-stone-900">{{ $t('1. Uygulamada QR kodunu okut') }}</p>
                    <div class="mt-3 inline-block rounded-[10px] border border-stone-200 bg-white p-3" role="img" :aria-label="$t('Authenticator için QR kodu')" v-html="qrSvg" />
                    <p class="mt-2 text-xs text-stone-500">{{ $t('Okutamıyorsan bu anahtarı elle yaz:') }}</p>
                    <p class="mt-1 select-all font-mono text-sm tracking-wider text-stone-900">{{ secret }}</p>
                    <p class="mt-1 text-xs text-stone-500">{{ $t('Hesap: :email', { email }) }}</p>
                </li>
                <li>
                    <p class="font-medium text-stone-900">{{ $t('2. Uygulamanın gösterdiği 6 haneli kodu yaz') }}</p>
                    <form class="mt-3 space-y-3" @submit.prevent="submit">
                        <label for="code" class="sr-only">{{ $t('Doğrulama kodu') }}</label>
                        <input id="code" v-model="form.code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus placeholder="123456" class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-2 text-sm focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring">
                        <p v-if="form.errors.code" class="text-sm text-red-700">{{ form.errors.code }}</p>
                        <button type="submit" :disabled="form.processing" class="w-full rounded-[10px] bg-stone-900 px-4 py-2 text-sm font-medium text-white transition hover:bg-stone-700 disabled:cursor-not-allowed disabled:opacity-50">{{ $t('Doğrula ve aç') }}</button>
                    </form>
                </li>
            </ol>

            <button type="button" class="mt-6 text-sm text-stone-600 underline hover:text-stone-900" @click="logout">{{ $t('Çıkış') }}</button>
        </div>
    </div>
</template>
