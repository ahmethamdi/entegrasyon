<script setup>
import BrandMark from '../../../Components/BrandMark.vue';
import { useForm } from '@inertiajs/vue3';

// Yönetim girişi — satıcı girişinden ayrı. Paroladan sonra her zaman
// authenticator kodu istenir (AdminAuthController).
const form = useForm({ email: '', password: '' });
const submit = () => form.post('/yonetim/giris', { onFinish: () => form.reset('password') });
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-stone-50 px-6">
        <div class="w-full max-w-sm">
            <BrandMark size="lg" />
            <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-stone-500">{{ $t('Yönetim') }}</p>
            <h1 class="mt-4 text-2xl font-semibold tracking-tight text-stone-900">{{ $t('Yönetim girişi') }}</h1>
            <p class="mt-1 text-sm text-stone-600">{{ $t('Parolandan sonra authenticator uygulamasındaki kod istenir.') }}</p>

            <form class="mt-8 space-y-4" @submit.prevent="submit">
                <div>
                    <label for="email" class="block text-sm font-medium text-stone-700">{{ $t('E-posta') }}</label>
                    <input id="email" v-model="form.email" type="email" autocomplete="username" required autofocus class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-2 text-sm focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring">
                    <p v-if="form.errors.email" class="mt-1 text-sm text-red-700">{{ form.errors.email }}</p>
                </div>
                <div>
                    <label for="password" class="block text-sm font-medium text-stone-700">{{ $t('Parola') }}</label>
                    <input id="password" v-model="form.password" type="password" autocomplete="current-password" required class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-2 text-sm focus:border-ring focus:outline-2 focus:outline-offset-0 focus:outline-ring">
                    <p v-if="form.errors.password" class="mt-1 text-sm text-red-700">{{ form.errors.password }}</p>
                </div>
                <button type="submit" :disabled="form.processing" class="w-full rounded-[10px] bg-stone-900 px-4 py-2 text-sm font-medium text-white transition hover:bg-stone-700 disabled:cursor-not-allowed disabled:opacity-50">{{ $t('Devam et') }}</button>
            </form>
        </div>
    </div>
</template>
