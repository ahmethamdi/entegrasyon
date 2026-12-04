<script setup>
import BrandMark from '../../../Components/BrandMark.vue';
import { Link } from '@inertiajs/vue3';

// Kodlar YALNIZ BİR KEZ gösterilir; veritabanında yalnız özetleri durur.
defineProps({ codes: { type: Array, required: true } });
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-stone-50 px-6 py-10">
        <div class="w-full max-w-md">
            <BrandMark size="lg" />
            <h1 class="mt-4 text-2xl font-semibold tracking-tight text-stone-900">{{ $t('Kurtarma kodların') }}</h1>
            <p class="mt-1 text-sm text-stone-600">{{ $t('Telefonunu kaybedersen bu kodlarla girersin. Her kod bir kez kullanılır. Parola yöneticine kaydet; bu ekran bir daha gösterilmez.') }}</p>
            <ul class="mt-6 grid grid-cols-2 gap-2 rounded-[10px] border border-stone-200 bg-white p-4 font-mono text-sm tracking-wider text-stone-900 select-all">
                <li v-for="code in codes" :key="code">{{ code }}</li>
            </ul>
            <Link href="/yonetim" class="mt-6 block w-full rounded-[10px] bg-stone-900 px-4 py-2 text-center text-sm font-medium text-white transition hover:bg-stone-700">{{ $t('Kaydettim, panele geç') }}</Link>
        </div>
    </div>
</template>
