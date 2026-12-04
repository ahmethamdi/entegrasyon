<script setup>
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';
import { errorClassLabel, healthLabel } from './channelLabels';

const props = defineProps({
    search: { type: String, default: '' },
    filter: { type: String, default: 'problem' },
    counts: { type: Object, required: true },
    connections: { type: Array, required: true },
});

const { t } = useI18n();
const q = ref(props.search);

const tabs = [
    { key: 'problem', label: 'Sorunlu' },
    { key: 'all', label: 'Tüm bağlantılar' },
];

const visit = (p) => router.get('/yonetim/kanallar', p, { preserveState: true, replace: true });
const submit = () => visit({ ...(q.value ? { q: q.value } : {}), ...(props.filter !== 'problem' ? { filter: props.filter } : {}) });
const setFilter = (key) => visit({ ...(q.value ? { q: q.value } : {}), ...(key !== 'problem' ? { filter: key } : {}) });

const date = (iso) => (iso ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');
const n = (v) => Number(v).toLocaleString(intlLocale());
</script>

<template>
    <AdminLayout>
        <PageHeader
            :section="t('Yönetim')"
            :title="t('Kanal hataları')"
            :description="t('Müşteri bağlantılarının sağlığı, ölü işlemler ve son 24 saatin API hataları. Yeniden deneme satıcının ekranındadır.')"
        />

        <nav class="-mx-1 flex gap-1 overflow-x-auto pb-1" :aria-label="t('Bağlantı süzgeci')">
            <button
                v-for="tab in tabs"
                :key="tab.key"
                type="button"
                class="shrink-0 rounded-[10px] border px-3 py-1.5 text-sm transition"
                :class="filter === tab.key ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 text-stone-700 hover:bg-stone-100'"
                :aria-pressed="filter === tab.key"
                @click="setFilter(tab.key)"
            >
                {{ t(tab.label) }} <span class="tabular-nums" :class="filter === tab.key ? 'text-stone-300' : 'text-stone-500'">{{ counts[tab.key] }}</span>
            </button>
        </nav>

        <form class="mt-3 flex gap-2" role="search" @submit.prevent="submit">
            <label for="channel-search" class="sr-only">{{ t('Firma, bağlantı ya da mağaza adresi ara') }}</label>
            <input id="channel-search" v-model="q" type="search" :placeholder="t('Firma, bağlantı ya da mağaza adresi ara')" class="w-full max-w-sm rounded-[10px] border border-stone-300 px-3 py-2 text-sm">
            <button type="submit" class="rounded-[10px] bg-stone-900 px-4 py-2 text-sm text-white hover:bg-stone-700">{{ t('Ara') }}</button>
        </form>

        <div class="mt-4 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                        <th class="px-4 py-2 font-medium">{{ t('Firma ve kanal') }}</th>
                        <th class="px-4 py-2 font-medium">{{ t('Sağlık') }}</th>
                        <th class="px-4 py-2 text-right font-medium">{{ t('Ölü işlem') }}</th>
                        <th class="px-4 py-2 text-right font-medium">{{ t('Hatalı senkron') }}</th>
                        <th class="hidden px-4 py-2 text-right font-medium md:table-cell">{{ t('Bekleyen') }}</th>
                        <th class="hidden px-4 py-2 text-right font-medium md:table-cell">{{ t('API hatası (24 sa)') }}</th>
                        <th class="hidden px-4 py-2 font-medium lg:table-cell">{{ t('Son hata') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!connections.length">
                        <td colspan="7" class="px-4 py-6 text-center text-stone-500">
                            {{ filter === 'problem' ? t('Sorunlu bağlantı yok.') : t('Bu aramada bağlantı yok.') }}
                        </td>
                    </tr>
                    <tr v-for="c in connections" :key="c.id" class="border-b border-stone-100 align-top last:border-0">
                        <td class="px-4 py-3">
                            <Link :href="`/yonetim/tenants/${c.tenantId}`" class="font-medium text-stone-900 underline-offset-2 hover:underline">{{ c.tenant }}</Link>
                            <span v-if="c.demo" class="ml-1 rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Demo') }}</span>
                            <p class="text-stone-700">
                                <Link :href="`/yonetim/kanallar/${c.id}`" class="underline underline-offset-2 hover:text-stone-900">{{ c.channel }} · {{ c.label }}</Link>
                            </p>
                            <p class="break-all text-xs text-stone-500">{{ c.account }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <span v-if="!c.connected" class="rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Bağlı değil') }}</span>
                            <span v-else-if="!['active', 'pending'].includes(c.status)" class="rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Kapalı') }}</span>
                            <span
                                v-else
                                class="rounded px-1.5 py-0.5 text-xs"
                                :class="c.health === 'healthy' ? 'bg-emerald-50 text-emerald-800' : c.health === 'unknown' ? 'bg-stone-100 text-stone-700' : 'bg-red-50 text-red-800'"
                            >{{ t(healthLabel(c.health)) }}</span>
                            <p class="mt-1 text-xs text-stone-500">{{ t('Son sağlıklı') }}: {{ date(c.lastHealthyAt) }}</p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            <span :class="c.dead ? 'font-semibold text-red-800' : 'text-stone-500'">{{ n(c.dead) }}</span>
                            <p v-for="(count, cls) in c.deadByClass" :key="cls" class="text-xs text-stone-500">{{ t(errorClassLabel(cls)) }} {{ count }}</p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums" :class="c.syncErrors ? 'font-semibold text-amber-900' : 'text-stone-500'">{{ n(c.syncErrors) }}</td>
                        <td class="hidden px-4 py-3 text-right tabular-nums text-stone-700 md:table-cell">{{ n(c.open) }}</td>
                        <td class="hidden px-4 py-3 text-right tabular-nums md:table-cell">
                            <span :class="c.apiErrors24h ? 'font-semibold text-red-800' : 'text-stone-500'">{{ n(c.apiErrors24h) }}</span>
                            <span class="text-xs text-stone-500"> / {{ n(c.apiCalls24h) }}</span>
                            <p v-if="c.rateLimited24h" class="text-xs text-amber-900">{{ t(':count kez hız sınırı', { count: c.rateLimited24h }) }}</p>
                        </td>
                        <td class="hidden max-w-xs px-4 py-3 text-xs text-stone-600 lg:table-cell">
                            <p class="line-clamp-3 break-words">{{ c.lastError ?? '—' }}</p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AdminLayout>
</template>
