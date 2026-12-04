<script setup>
import { Link, router } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { money, toneClass } from '../../lib/format';
import { intlLocale, useI18n } from '../../lib/i18n';

const props = defineProps({
    withDemo: { type: Boolean, default: false },
    summary: { type: Object, required: true },
    subscriptions: { type: Array, required: true },
    refunds: { type: Array, required: true },
    webhooks: { type: Object, required: true },
    stripe: { type: Object, required: true },
});

const { t } = useI18n();

const toggleDemo = () => router.get('/yonetim/odemeler', props.withDemo ? {} : { demo: 1 }, { preserveState: true, replace: true });

const date = (iso) => (iso ? new Date(iso).toLocaleDateString(intlLocale(), { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
const time = (iso) => (iso ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');
const amounts = (map) => {
    const list = Object.entries(map ?? {});
    return list.length ? list.map(([cur, v]) => money(v, cur)).join(' · ') : '—';
};

const subLabels = {
    active: 'Aktif',
    trialing: 'Deneme',
    past_due: 'Ödeme gecikti',
    cancelled: 'İptal',
    canceled: 'İptal',
    incomplete: 'Tamamlanmadı',
    unpaid: 'Ödenmedi',
};
const subTone = { active: 'done', trialing: 'muted', past_due: 'todo', unpaid: 'todo', incomplete: 'todo' };
const chargeLabels = { succeeded: 'Tahsil edildi', failed: 'Başarısız', pending: 'Bekliyor' };
const chargeTone = { succeeded: 'done', failed: 'todo', pending: 'muted' };
</script>

<template>
    <AdminLayout>
        <PageHeader
            :section="t('Yönetim')"
            :title="t('Ödemeler')"
            :description="t('Abonelikler, Stripe tahsilatları, iadeler ve ödeme bildirimleri. Plan atama ve iade müşteri sayfasındadır.')"
        />

        <button
            type="button"
            class="rounded-[10px] border px-3 py-2 text-sm transition"
            :class="withDemo ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 text-stone-700 hover:bg-stone-100'"
            :aria-pressed="withDemo"
            @click="toggleDemo"
        >
            {{ t('Demo firmaları dahil et') }}
        </button>

        <section class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Aktif abonelik') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-stone-900">{{ summary.active }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Deneme') }}: {{ summary.trialing }} · {{ t('Son 30 gün iptal') }}: {{ summary.cancelled30 }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Aylık gelir (Stripe)') }}</p>
                <p class="mt-1 text-lg font-semibold tabular-nums text-stone-900">{{ amounts(summary.mrrStripe) }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Plan liste fiyatıyla') }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Aylık gelir (Shopify)') }}</p>
                <p class="mt-1 text-lg font-semibold tabular-nums text-stone-900">{{ amounts(summary.mrrShopify) }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Shopify payı düşülmeden') }}</p>
            </div>
            <div class="rounded-[14px] border p-4" :class="summary.pastDue || webhooks.unprocessed ? 'border-red-200 bg-red-50' : 'border-stone-200 bg-white'">
                <p class="text-xs text-stone-500">{{ t('Dikkat') }}</p>
                <p class="mt-1 text-sm" :class="summary.pastDue ? 'font-semibold text-red-800' : 'text-stone-700'">{{ t('Ödemesi geciken') }}: {{ summary.pastDue }}</p>
                <p class="mt-1 text-sm" :class="webhooks.unprocessed ? 'font-semibold text-red-800' : 'text-stone-700'">{{ t('İşlenmemiş bildirim') }}: {{ webhooks.unprocessed }}</p>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Abonelikler') }}</h2>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Firma') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Plan') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Durum') }}</th>
                            <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Başladı') }}</th>
                            <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Dönem sonu') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!subscriptions.length"><td colspan="5" class="px-4 py-6 text-center text-stone-500">{{ t('Abonelik yok.') }}</td></tr>
                        <tr v-for="s in subscriptions" :key="s.id" class="border-b border-stone-100 align-top last:border-0">
                            <td class="px-4 py-3">
                                <Link :href="`/yonetim/tenants/${s.tenantId}`" class="font-medium text-stone-900 underline-offset-2 hover:underline">{{ s.tenant }}</Link>
                                <span v-if="s.demo" class="ml-1 rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Demo') }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <p class="text-stone-900">{{ s.plan }}</p>
                                <p class="text-xs text-stone-500">{{ s.provider === 'shopify' ? 'Shopify' : 'Stripe' }} · {{ s.price.amount === null ? '—' : money(s.price.amount, s.price.currency) }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded border px-1.5 py-0.5 text-xs" :class="toneClass[subTone[s.status] ?? 'muted']">{{ t(subLabels[s.status] ?? s.status) }}</span>
                                <p v-if="s.cancelAt && !s.cancelledAt" class="mt-1 text-xs text-amber-900">{{ t('Dönem sonunda bitecek') }}: {{ date(s.cancelAt) }}</p>
                                <p v-if="s.cancelledAt" class="mt-1 text-xs text-stone-500">{{ date(s.cancelledAt) }}</p>
                            </td>
                            <td class="hidden px-4 py-3 text-stone-700 md:table-cell">{{ date(s.startedAt) }}</td>
                            <td class="hidden px-4 py-3 text-stone-700 md:table-cell">{{ date(s.periodEnd) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Stripe tahsilatları') }}</h2>
            <p class="text-sm text-stone-500">
                {{ t('Yalnız 34Pazar müşterileri (:count Stripe müşterisi). Stripe\'tan canlı okunur, 5 dakikada bir yenilenir.', { count: stripe.customers }) }}
                <span v-if="stripe.fetchedAt">{{ t('Son okuma') }}: {{ time(stripe.fetchedAt) }}</span>
            </p>
            <p v-if="!stripe.configured" class="mt-2 rounded-[14px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ t('Stripe anahtarı tanımlı değil.') }}</p>
            <p v-else-if="stripe.error" class="mt-2 rounded-[14px] border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900" role="alert">{{ t('Stripe okunamadı') }}: {{ stripe.error }}</p>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Zaman') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Firma') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('Tutar') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Durum') }}</th>
                            <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Makbuz') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!stripe.charges.length"><td colspan="5" class="px-4 py-6 text-center text-stone-500">{{ t('Tahsilat yok.') }}</td></tr>
                        <tr v-for="c in stripe.charges" :key="c.id" class="border-b border-stone-100 align-top last:border-0">
                            <td class="whitespace-nowrap px-4 py-3 text-stone-700">{{ time(c.createdAt) }}</td>
                            <td class="px-4 py-3">
                                <Link :href="`/yonetim/tenants/${c.tenantId}`" class="text-stone-900 underline-offset-2 hover:underline">{{ c.tenant }}</Link>
                                <p v-if="c.description" class="text-xs text-stone-500">{{ c.description }}</p>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-stone-900">
                                {{ money(c.amount, c.currency) }}
                                <p v-if="c.refunded" class="text-xs text-amber-900">{{ t('İade') }}: {{ money(c.refunded, c.currency) }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded border px-1.5 py-0.5 text-xs" :class="toneClass[chargeTone[c.status] ?? 'muted']">{{ t(chargeLabels[c.status] ?? c.status) }}</span>
                                <p v-if="c.failureMessage" class="mt-1 text-xs text-red-800">{{ c.failureMessage }}</p>
                            </td>
                            <td class="hidden px-4 py-3 text-xs md:table-cell">
                                <a v-if="c.receiptUrl" :href="c.receiptUrl" target="_blank" rel="noopener noreferrer" class="text-stone-700 underline hover:text-stone-900">{{ t('Aç') }}</a>
                                <span v-else class="text-stone-400">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <section>
                <h2 class="text-base font-semibold text-stone-900">{{ t('İadeler') }}</h2>
                <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-if="!refunds.length"><td class="px-4 py-6 text-center text-stone-500">{{ t('İade yok.') }}</td></tr>
                            <tr v-for="r in refunds" :key="r.id" class="border-b border-stone-100 last:border-0">
                                <td class="px-4 py-3">
                                    <Link :href="`/yonetim/tenants/${r.tenantId}`" class="text-stone-900 underline-offset-2 hover:underline">{{ r.tenant }}</Link>
                                    <p class="text-xs text-stone-500">{{ time(r.at) }} · {{ r.guarantee ? t('14 gün güvencesi') : r.full ? t('Tam iade') : t('Kısmi iade') }}</p>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums text-stone-900">{{ money(r.amount, r.currency) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section>
                <h2 class="text-base font-semibold text-stone-900">{{ t('Ödeme bildirimleri') }}</h2>
                <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-if="!webhooks.recent.length"><td class="px-4 py-6 text-center text-stone-500">{{ t('Bildirim yok.') }}</td></tr>
                            <tr v-for="w in webhooks.recent" :key="w.id" class="border-b border-stone-100 last:border-0">
                                <td class="px-4 py-3">
                                    <p class="font-mono text-xs text-stone-900">{{ w.type }}</p>
                                    <p class="text-xs text-stone-500">{{ w.provider }} · {{ time(w.receivedAt) }}</p>
                                </td>
                                <td class="px-4 py-3 text-right text-xs">
                                    <span v-if="w.processedAt" class="text-emerald-800">{{ t('İşlendi') }}</span>
                                    <span v-else class="text-red-800">{{ t('İşlenmedi') }} · {{ t(':n deneme', { n: w.attempts }) }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AdminLayout>
</template>
