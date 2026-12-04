<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { money, orderState, toneClass } from '../../lib/format';
import { intlLocale, useI18n } from '../../lib/i18n';

const props = defineProps({
    search: { type: String, default: '' },
    withDemo: { type: Boolean, default: false },
    summary: { type: Object, required: true },
    rows: { type: Array, required: true },
    failedInvoices: { type: Array, required: true },
    recent: { type: Array, required: true },
});

const { t } = useI18n();
const q = ref(props.search);

const visit = (p) => router.get('/yonetim/siparisler', p, { preserveState: true, replace: true });
const params = (demo) => ({ ...(q.value ? { q: q.value } : {}), ...(demo ? { demo: 1 } : {}) });
const submit = () => visit(params(props.withDemo));
const toggleDemo = () => visit(params(!props.withDemo));

const date = (iso) => (iso ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');
const amounts = (map) => {
    const list = Object.entries(map ?? {});
    return list.length ? list.map(([cur, v]) => money(v, cur)).join(' · ') : '—';
};
const activeTenants = computed(() => props.rows.filter((r) => r.total > 0).length);

const invoiceLabels = { issued: 'Kesildi', failed: 'Başarısız', pending: 'Sırada', issuing: 'Kesiliyor' };
const invoiceTone = { issued: 'done', failed: 'todo', pending: 'muted', issuing: 'muted' };
const accountLabels = { connected: 'Bağlı', needs_company: 'Firma seçilmedi', revoked: 'Bağlantı koptu' };
const kindLabels = { sale: 'Satış', cancel: 'İptal', return: 'İade' };
</script>

<template>
    <AdminLayout>
        <PageHeader
            :section="t('Yönetim')"
            :title="t('Siparişler ve faturalar')"
            :description="t('Bütün müşterilerin siparişleri ve e-faturaları. İptal edilen siparişler ciroya girmez.')"
        />

        <div class="flex flex-wrap items-center gap-2">
            <form class="flex gap-2" role="search" @submit.prevent="submit">
                <label for="order-search" class="sr-only">{{ t('Firma ara') }}</label>
                <input id="order-search" v-model="q" type="search" :placeholder="t('Firma ara')" class="w-64 rounded-[10px] border border-stone-300 px-3 py-2 text-sm">
                <button type="submit" class="rounded-[10px] bg-stone-900 px-4 py-2 text-sm text-white hover:bg-stone-700">{{ t('Ara') }}</button>
            </form>
            <button
                type="button"
                class="rounded-[10px] border px-3 py-2 text-sm transition"
                :class="withDemo ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 text-stone-700 hover:bg-stone-100'"
                :aria-pressed="withDemo"
                @click="toggleDemo"
            >
                {{ t('Demo firmaları dahil et') }}
            </button>
        </div>

        <section class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" :aria-label="t('Son 30 gün')">
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Sipariş (30 gün)') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-stone-900">{{ summary.orders30 }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Son 7 gün') }}: {{ summary.orders7 }} · {{ t('İptal') }}: {{ summary.cancelled30 }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Ciro (30 gün)') }}</p>
                <p class="mt-1 text-lg font-semibold tabular-nums text-stone-900">{{ amounts(summary.revenue30) }}</p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Satış yapan firma') }}: {{ summary.sellingTenants30 }}</p>
            </div>
            <div class="rounded-[14px] border border-stone-200 bg-white p-4">
                <p class="text-xs text-stone-500">{{ t('Kesilen fatura (30 gün)') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-stone-900">{{ summary.invoicesIssued30 }}</p>
            </div>
            <div class="rounded-[14px] border p-4" :class="summary.invoicesFailed || summary.invoicesStuck ? 'border-red-200 bg-red-50' : 'border-stone-200 bg-white'">
                <p class="text-xs text-stone-500">{{ t('Sorunlu fatura') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums" :class="summary.invoicesFailed || summary.invoicesStuck ? 'text-red-800' : 'text-stone-900'">
                    {{ summary.invoicesFailed + summary.invoicesStuck }}
                </p>
                <p class="mt-1 text-xs text-stone-500">{{ t('Başarısız') }}: {{ summary.invoicesFailed }} · {{ t('1 saattir takılı') }}: {{ summary.invoicesStuck }}</p>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Müşteri bazında') }}</h2>
            <p class="text-sm text-stone-500">{{ t(':active / :all firmada en az bir sipariş var.', { active: activeTenants, all: rows.length }) }}</p>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Firma') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('30 gün') }}</th>
                            <th class="hidden px-4 py-2 text-right font-medium md:table-cell">{{ t('7 gün') }}</th>
                            <th class="hidden px-4 py-2 text-right font-medium md:table-cell">{{ t('Toplam') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('Ciro (30 gün)') }}</th>
                            <th class="hidden px-4 py-2 text-right font-medium lg:table-cell">{{ t('Kargo bekliyor') }}</th>
                            <th class="hidden px-4 py-2 font-medium lg:table-cell">{{ t('Son sipariş') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Fatura') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length"><td colspan="8" class="px-4 py-6 text-center text-stone-500">{{ t('Firma yok.') }}</td></tr>
                        <tr v-for="r in rows" :key="r.id" class="border-b border-stone-100 align-top last:border-0">
                            <td class="px-4 py-3">
                                <Link :href="`/yonetim/tenants/${r.id}`" class="font-medium text-stone-900 underline-offset-2 hover:underline">{{ r.name }}</Link>
                                <span v-if="r.demo" class="ml-1 rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Demo') }}</span>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums" :class="r.last30 ? 'font-semibold text-stone-900' : 'text-stone-400'">{{ r.last30 }}</td>
                            <td class="hidden px-4 py-3 text-right tabular-nums text-stone-700 md:table-cell">{{ r.last7 }}</td>
                            <td class="hidden px-4 py-3 text-right tabular-nums text-stone-700 md:table-cell">{{ r.total }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-stone-700">{{ amounts(r.revenue30) }}</td>
                            <td class="hidden px-4 py-3 text-right tabular-nums lg:table-cell" :class="r.awaiting ? 'text-amber-900' : 'text-stone-400'">{{ r.awaiting }}</td>
                            <td class="hidden whitespace-nowrap px-4 py-3 text-stone-700 lg:table-cell">{{ date(r.lastAt) }}</td>
                            <td class="px-4 py-3 text-xs">
                                <p v-if="r.invoiceAccount" class="text-stone-700">{{ t(accountLabels[r.invoiceAccount] ?? r.invoiceAccount) }}</p>
                                <p v-else class="text-stone-400">{{ t('Entegratör yok') }}</p>
                                <p v-if="r.invoicesIssued || r.invoicesFailed" class="text-stone-500">
                                    {{ t('Kesildi') }} {{ r.invoicesIssued }}<span v-if="r.invoicesFailed" class="text-red-800"> · {{ t('Başarısız') }} {{ r.invoicesFailed }}</span>
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Sorunlu faturalar') }}</h2>
            <p class="text-sm text-stone-500">{{ t('Başarısız, kanala yüklenemeyen ya da 1 saattir sırada takılı faturalar. Yeniden deneme satıcının sipariş ekranındadır.') }}</p>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Firma ve sipariş') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Durum') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Hata') }}</th>
                            <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Güncellendi') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!failedInvoices.length"><td colspan="4" class="px-4 py-6 text-center text-stone-500">{{ t('Sorunlu fatura yok.') }}</td></tr>
                        <tr v-for="i in failedInvoices" :key="i.id" class="border-b border-stone-100 align-top last:border-0">
                            <td class="px-4 py-3">
                                <Link :href="`/yonetim/tenants/${i.tenantId}`" class="font-medium text-stone-900 underline-offset-2 hover:underline">{{ i.tenant }}</Link>
                                <p class="text-xs text-stone-500">#{{ i.order }} · {{ t(kindLabels[i.kind] ?? i.kind) }} · {{ i.provider }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded border px-1.5 py-0.5 text-xs" :class="toneClass[invoiceTone[i.status] ?? 'muted']">{{ t(invoiceLabels[i.status] ?? i.status) }}</span>
                                <p class="mt-1 text-xs text-stone-500">{{ t(':n deneme', { n: i.attempts }) }}</p>
                                <p v-if="i.uploadStatus === 'failed'" class="mt-1 text-xs text-red-800">{{ t('Kanala yüklenemedi') }}</p>
                            </td>
                            <td class="max-w-md px-4 py-3 text-xs text-stone-600">
                                <p class="break-words">{{ i.error ?? i.uploadError ?? '—' }}</p>
                            </td>
                            <td class="hidden whitespace-nowrap px-4 py-3 text-stone-700 md:table-cell">{{ date(i.updatedAt) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="text-base font-semibold text-stone-900">{{ t('Son siparişler') }}</h2>
            <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                            <th class="px-4 py-2 font-medium">{{ t('Zaman') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Firma') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Kanal ve no') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('Durum') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('Tutar') }}</th>
                            <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Fatura') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!recent.length"><td colspan="6" class="px-4 py-6 text-center text-stone-500">{{ t('Henüz sipariş yok.') }}</td></tr>
                        <tr v-for="o in recent" :key="o.id" class="border-b border-stone-100 align-top last:border-0">
                            <td class="whitespace-nowrap px-4 py-3 text-stone-700">{{ date(o.at) }}</td>
                            <td class="px-4 py-3">
                                <Link :href="`/yonetim/tenants/${o.tenantId}`" class="text-stone-900 underline-offset-2 hover:underline">{{ o.tenant }}</Link>
                            </td>
                            <td class="px-4 py-3 text-stone-700">{{ o.channel }} <span class="text-xs text-stone-500">#{{ o.number }}</span></td>
                            <td class="px-4 py-3">
                                <span class="rounded border px-1.5 py-0.5 text-xs" :class="toneClass[orderState(o.rawStatus, false, o.state).tone]">{{ t(orderState(o.rawStatus, false, o.state).text) }}</span>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-stone-900">{{ money(o.total, o.currency) }}</td>
                            <td class="hidden px-4 py-3 text-xs md:table-cell">
                                <span v-if="o.invoice" class="rounded border px-1.5 py-0.5" :class="toneClass[invoiceTone[o.invoice] ?? 'muted']">{{ t(invoiceLabels[o.invoice] ?? o.invoice) }}</span>
                                <span v-else class="text-stone-400">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminLayout>
</template>
