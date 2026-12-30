<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import PanelLayout from '../../Layouts/PanelLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';

const props = defineProps({
    filters: { type: Object, required: true },
    windows: { type: Array, required: true },
    report: { type: Object, required: true },
    maxRows: { type: Number, required: true },
    showCost: { type: Boolean, default: false },
});

const { t } = useI18n();

const days = ref(props.filters.days);
const lead = ref(props.filters.lead);
const cover = ref(props.filters.cover);
const status = ref('attention');

function apply() {
    router.get('/reports/stock-forecast', { days: days.value, lead: lead.value, cover: cover.value }, { preserveState: true, preserveScroll: true });
}

const csvHref = computed(() => `/reports/stock-forecast?format=csv&days=${props.filters.days}&lead=${props.filters.lead}&cover=${props.filters.cover}`);

function num(value, digits = 0) {
    return Number(value).toLocaleString(intlLocale(), { maximumFractionDigits: digits });
}

function money(value) {
    return Number(value).toLocaleString(intlLocale(), { style: 'currency', currency: 'TRY', maximumFractionDigits: 0 });
}

function date(value) {
    return new Date(value).toLocaleDateString(intlLocale(), { day: '2-digit', month: '2-digit' });
}

const STATUS = {
    out: { label: t('Tükendi'), cls: 'bg-red-50 text-red-800 ring-red-200' },
    critical: { label: t('Kritik'), cls: 'bg-amber-50 text-amber-900 ring-amber-200' },
    soon: { label: t('Yakında'), cls: 'bg-sky-50 text-sky-900 ring-sky-200' },
    ok: { label: t('Yeterli'), cls: 'bg-stone-50 text-stone-600 ring-stone-200' },
};

const rows = computed(() => {
    if (status.value === 'all') return props.report.items;
    if (status.value === 'attention') return props.report.items.filter((i) => i.status !== 'ok');
    return props.report.items.filter((i) => i.status === status.value);
});

const tabs = computed(() => [
    { key: 'attention', label: t('Dikkat isteyen'), count: props.report.counts.out + props.report.counts.critical + props.report.counts.soon },
    { key: 'out', label: t('Tükendi'), count: props.report.counts.out },
    { key: 'critical', label: t('Kritik'), count: props.report.counts.critical },
    { key: 'soon', label: t('Yakında'), count: props.report.counts.soon },
    { key: 'all', label: t('Tümü'), count: props.report.total },
]);
</script>

<template>
    <PanelLayout>
        <PageHeader :section="t('Katalog')" :title="t('Stok tahmini')" />

        <p class="mt-1 max-w-3xl text-[13px] leading-relaxed text-stone-600">
            {{ t('Son :days günün net satışından (iptal ve iade düşülür) her ürünün günlük satış hızı hesaplanır. Eldeki stok bu hızla kaç gün yeter, tedarik süresi ve hedef gün için ne kadar sipariş vermen gerekir, burada görünür. Hiçbir şey değiştirilmez.', { days: filters.days }) }}
        </p>

        <form class="mt-5 flex flex-wrap items-end gap-3" @submit.prevent="apply">
            <label class="text-[13px] text-stone-600">
                <span class="mb-1 block">{{ t('Satış dönemi') }}</span>
                <select v-model.number="days" class="h-9 rounded-[10px] border border-stone-300 px-3 text-sm">
                    <option v-for="w in windows" :key="w" :value="w">{{ t('Son :days gün', { days: w }) }}</option>
                </select>
            </label>
            <label class="text-[13px] text-stone-600">
                <span class="mb-1 block">{{ t('Tedarik süresi (gün)') }}</span>
                <input v-model.number="lead" type="number" min="0" max="180" class="h-9 w-24 rounded-[10px] border border-stone-300 px-3 text-sm" />
            </label>
            <label class="text-[13px] text-stone-600">
                <span class="mb-1 block">{{ t('Stok kaç gün yetsin') }}</span>
                <input v-model.number="cover" type="number" min="1" max="365" class="h-9 w-24 rounded-[10px] border border-stone-300 px-3 text-sm" />
            </label>
            <button type="submit" class="h-9 rounded-[10px] bg-stone-900 px-4 text-sm font-semibold text-white hover:bg-stone-700">{{ t('Hesapla') }}</button>
            <a :href="csvHref" class="ml-auto inline-flex h-9 items-center rounded-[10px] border border-stone-300 bg-white px-4 text-sm font-medium text-stone-800 hover:bg-stone-50">{{ t('Sipariş listesini indir (CSV)') }}</a>
        </form>

        <div v-if="report.total === 0" class="mt-6 rounded-[14px] border border-stone-200 bg-white px-5 py-8 text-center">
            <p class="text-sm text-stone-700">{{ t('Bu dönemde satış yok; tahmin için en az bir satış gerekir.') }}</p>
        </div>

        <template v-else>
            <div class="mt-5 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                <div class="flex flex-col gap-1.5 rounded-[14px] border border-red-200 bg-red-50 p-4 sm:p-5">
                    <span class="text-[13px] text-red-900">{{ t('Tükendi') }}</span>
                    <span class="text-xl font-bold tabular-nums text-red-900 sm:text-[26px]">{{ num(report.counts.out) }}</span>
                    <span class="text-[13px] text-red-800">{{ t('Satılıyor ama stok yok') }}</span>
                </div>
                <div class="flex flex-col gap-1.5 rounded-[14px] border border-amber-200 bg-amber-50 p-4 sm:p-5">
                    <span class="text-[13px] text-amber-900">{{ t('Kritik') }}</span>
                    <span class="text-xl font-bold tabular-nums text-amber-900 sm:text-[26px]">{{ num(report.counts.critical) }}</span>
                    <span class="text-[13px] text-amber-800">{{ t('Tedarik süresinden önce biter') }}</span>
                </div>
                <div class="flex flex-col gap-1.5 rounded-[14px] border border-stone-200 bg-white p-4 sm:p-5">
                    <span class="text-[13px] text-stone-600">{{ t('Yakında') }}</span>
                    <span class="text-xl font-bold tabular-nums text-stone-900 sm:text-[26px]">{{ num(report.counts.soon) }}</span>
                    <span class="text-[13px] text-stone-600">{{ t('Tedarik süresinden sonraki 14 günde biter') }}</span>
                </div>
                <div class="flex flex-col gap-1.5 rounded-[14px] border border-stone-200 bg-white p-4 sm:p-5">
                    <span class="text-[13px] text-stone-600">{{ t('Önerilen sipariş tutarı') }}</span>
                    <span class="text-xl font-bold tabular-nums text-stone-900 sm:text-[26px]">{{ showCost ? money(report.order_value) : '—' }}</span>
                    <span class="text-[13px] text-stone-600">
                        <template v-if="!showCost">{{ t('Maliyetleri yalnız finans yetkisi görür') }}</template>
                        <template v-else-if="report.order_value_missing_cost > 0">{{ t(':count üründe alış maliyeti girilmemiş, tutara katılmadı', { count: report.order_value_missing_cost }) }}</template>
                        <template v-else>{{ t('Alış maliyetinden, dikkat isteyen ürünler') }}</template>
                    </span>
                </div>
            </div>

            <div class="mt-5 flex flex-wrap gap-1.5" role="tablist">
                <button
                    v-for="tab in tabs"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :aria-selected="status === tab.key"
                    class="rounded-lg px-3 py-1.5 text-[13px] font-medium"
                    :class="status === tab.key ? 'bg-stone-900 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200 hover:bg-stone-50'"
                    @click="status = tab.key"
                >
                    {{ tab.label }} <span class="tabular-nums opacity-70">{{ num(tab.count) }}</span>
                </button>
            </div>

            <p v-if="report.truncated" class="mt-3 text-sm text-amber-800">{{ t('Satışı olan ürün :max taneden fazla; en acil :max tanesi gösteriliyor.', { max: maxRows }) }}</p>

            <div class="mt-3 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
                <table class="w-full min-w-[760px] text-sm">
                    <thead class="border-b border-stone-200 text-left text-[12px] text-stone-500">
                        <tr>
                            <th class="px-4 py-2.5 font-medium">{{ t('Ürün') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ t('Durum') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ t('Eldeki stok') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ t('Günlük satış') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ t('Kalan gün') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ t('Önerilen sipariş') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="rows.length === 0">
                            <td colspan="6" class="px-4 py-6 text-center text-stone-600">{{ t('Bu grupta ürün yok.') }}</td>
                        </tr>
                        <tr v-for="item in rows" :key="item.variant_id" class="border-b border-stone-100 last:border-0">
                            <td class="px-4 py-2.5">
                                <span class="block font-medium text-stone-900">{{ item.title }}</span>
                                <span class="text-[12px] text-stone-500">{{ item.sku }}</span>
                            </td>
                            <td class="px-3 py-2.5">
                                <span class="rounded-md px-2 py-0.5 text-[12px] font-medium ring-1" :class="STATUS[item.status].cls">{{ STATUS[item.status].label }}</span>
                            </td>
                            <td class="px-3 py-2.5 text-right tabular-nums" :class="item.available <= 0 ? 'text-red-800' : 'text-stone-900'">{{ num(item.available) }}</td>
                            <td class="px-3 py-2.5 text-right tabular-nums text-stone-700">
                                {{ num(item.daily, 2) }}
                                <span class="block text-[11px] text-stone-500">{{ t(':sold adet / :days gün', { sold: num(item.sold), days: item.observed_days }) }}</span>
                            </td>
                            <td class="px-3 py-2.5 text-right tabular-nums text-stone-900">
                                <template v-if="item.available > 0">
                                    {{ num(item.days_left) }}
                                    <span class="block text-[11px] text-stone-500">{{ date(item.stockout_on) }}</span>
                                </template>
                                <template v-else>—</template>
                            </td>
                            <td class="px-3 py-2.5 text-right tabular-nums">
                                <span :class="item.suggest > 0 ? 'font-semibold text-stone-900' : 'text-stone-400'">{{ num(item.suggest) }}</span>
                                <span v-if="showCost && item.suggest_cost !== null && item.suggest > 0" class="block text-[11px] text-stone-500">{{ money(item.suggest_cost) }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="mt-3 text-[12px] text-stone-500">
                {{ t('Önerilen sipariş = günlük satış × (tedarik süresi + hedef gün) − eldeki stok. Kampanya, sezon ya da stoksuz geçen günler satış hızını etkiler; öneriyi kendi bilginle düzelt.') }}
                <Link href="/products" class="underline">{{ t('Stoğu ürünlerde güncelle') }}</Link>
            </p>
        </template>
    </PanelLayout>
</template>
