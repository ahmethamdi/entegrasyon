<script setup>
import { Link } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';
import { errorClassLabel, healthLabel } from './channelLabels';

defineProps({
    connection: { type: Object, required: true },
    listings: { type: Number, required: true },
    syncByStatus: { type: Object, required: true },
    attempts: { type: Array, required: true },
    apiErrors: { type: Array, required: true },
});

const { t } = useI18n();

const date = (iso) => (iso ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');

const syncLabels = {
    synced: 'Senkron',
    pending: 'Bekliyor',
    syncing: 'Gönderiliyor',
    error_transient: 'Geçici hata',
    error_permanent: 'Kalıcı hata',
    blocked: 'Engelli',
};
const outcomeLabels = { transient: 'Geçici', permanent: 'Kalıcı' };
</script>

<template>
    <AdminLayout>
        <PageHeader :section="t('Kanal hataları')" :title="`${connection.channel} · ${connection.label}`" :description="connection.account" />

        <p class="mb-4 text-sm">
            <Link href="/yonetim/kanallar" class="text-stone-700 underline underline-offset-2 hover:text-stone-900">{{ t('Tüm bağlantılar') }}</Link>
            <span class="text-stone-400"> · </span>
            <Link :href="`/yonetim/tenants/${connection.tenantId}`" class="text-stone-700 underline underline-offset-2 hover:text-stone-900">{{ connection.tenant }}</Link>
            <span v-if="connection.demo" class="ml-1 rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Demo') }}</span>
        </p>

        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Sağlık') }}</p>
                <p class="mt-1 font-semibold" :class="connection.health === 'healthy' ? 'text-emerald-800' : 'text-red-800'">
                    {{ connection.connected ? t(healthLabel(connection.health)) : t('Bağlı değil') }}
                </p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Son sağlıklı') }}: {{ date(connection.lastHealthyAt) }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Bağlantı durumu') }}</p>
                <p class="mt-1 font-semibold text-stone-900">{{ connection.status }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Bağlandı') }}: {{ date(connection.connectedAt) }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('İlan') }}</p>
                <p class="mt-1 font-semibold tabular-nums text-stone-900">{{ listings }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Senkron satırları') }}</p>
                <p v-if="!Object.keys(syncByStatus).length" class="mt-1 text-stone-500">—</p>
                <p v-for="(count, status) in syncByStatus" :key="status" class="mt-1 flex justify-between text-sm">
                    <span :class="status.startsWith('error') ? 'text-red-800' : 'text-stone-700'">{{ t(syncLabels[status] ?? status) }}</span>
                    <span class="tabular-nums">{{ count }}</span>
                </p>
            </div>
        </section>

        <section v-if="connection.lastError" class="mt-4 rounded-[14px] border border-red-200 bg-red-50 p-4">
            <h2 class="text-sm font-semibold text-red-900">{{ t('Bağlantının son hatası') }}</h2>
            <p class="mt-1 whitespace-pre-wrap break-words text-sm text-red-900">{{ connection.lastError }}</p>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Başarısız denemeler') }}</h2>
            <p class="text-sm text-stone-500">{{ t('Son 30 deneme. Kalıcı hatalar satıcının "Başarısız işlemler" ekranında yeniden denenir.') }}</p>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Zaman') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('İşlem') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Sınıf') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Mesaj') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!attempts.length"><td colspan="4" class="px-4 py-6 text-center text-stone-500">{{ t('Başarısız deneme yok.') }}</td></tr>
                        <tr v-for="(a, i) in attempts" :key="i" class="border-b border-stone-100 align-top last:border-0">
                            <td class="whitespace-nowrap px-4 py-3 text-stone-700">{{ date(a.at) }}</td>
                            <td class="px-4 py-3">
                                <p class="text-stone-900">{{ a.operation }}</p>
                                <p class="text-xs text-stone-500">{{ t(':n. deneme', { n: a.attempt }) }} · {{ t(outcomeLabels[a.outcome] ?? a.outcome) }} · {{ a.operationStatus }}</p>
                            </td>
                            <td class="px-4 py-3 text-stone-700">{{ a.errorClass ? t(errorClassLabel(a.errorClass)) : '—' }}</td>
                            <td class="max-w-md px-4 py-3 text-xs text-stone-600"><p class="break-words">{{ a.message ?? '—' }}</p></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('API hataları') }}</h2>
            <p class="text-sm text-stone-500">{{ t('Son 30 hatalı çağrı (4xx, 5xx, cevapsız). Hatalı çağrılar 90 gün saklanır.') }}</p>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Zaman') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('İstek') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('Kod') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Sınıf') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!apiErrors.length"><td colspan="4" class="px-4 py-6 text-center text-stone-500">{{ t('API hatası yok.') }}</td></tr>
                        <tr v-for="(r, i) in apiErrors" :key="i" class="border-b border-stone-100 align-top last:border-0">
                            <td class="whitespace-nowrap px-4 py-3 text-stone-700">{{ date(r.at) }}</td>
                            <td class="px-4 py-3 text-xs"><span class="font-semibold text-stone-900">{{ r.method }}</span> <span class="break-all text-stone-600">{{ r.endpoint }}</span></td>
                            <td class="px-4 py-3 text-right tabular-nums" :class="r.status === 429 ? 'text-amber-900' : 'text-red-800'">{{ r.status ?? '—' }}</td>
                            <td class="px-4 py-3 text-stone-700">{{ r.errorClass ? t(errorClassLabel(r.errorClass)) : '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminLayout>
</template>
