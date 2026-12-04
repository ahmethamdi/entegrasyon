<script setup>
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';

const props = defineProps({
    book: { type: String, default: 'admin' },
    action: { type: String, default: '' },
    search: { type: String, default: '' },
    actions: { type: Object, required: true },
    entries: { type: Object, required: true },
});

const { t } = useI18n();
const q = ref(props.search);
const selected = ref(props.action);

const books = [
    { key: 'admin', label: 'Yönetim işlemleri' },
    { key: 'tenant', label: 'Firma işlemleri' },
];

/* Bilinen yönetim olayları okunur adla; bilinmeyen kod olduğu gibi kalır. */
const actionLabels = {
    'login.failed': 'Başarısız giriş',
    'login.rejected_not_admin': 'Yönetici olmayan giriş denemesi',
    'two_factor.enabled': 'İki adımlı doğrulama kuruldu',
    'two_factor.passed': 'Yönetime giriş',
    'two_factor.failed': 'Yanlış doğrulama kodu',
    'two_factor.recovery_code_used': 'Kurtarma kodu kullanıldı',
    logout: 'Çıkış',
    'tenant.plan_assigned': 'Plan atandı',
    'plan.created': 'Plan oluşturuldu',
    'tenant.refund_issued': 'İade yapıldı',
    'user.verification_resent': 'Doğrulama postası gönderildi',
};
const warn = ['login.failed', 'login.rejected_not_admin', 'two_factor.failed', 'two_factor.recovery_code_used', 'tenant.refund_issued'];
const label = (code) => (actionLabels[code] ? t(actionLabels[code]) : code);

const params = (extra = {}) => ({
    ...(props.book !== 'admin' ? { book: props.book } : {}),
    ...(selected.value ? { action: selected.value } : {}),
    ...(q.value ? { q: q.value } : {}),
    ...extra,
});
const visit = (p) => router.get('/yonetim/denetim', p, { preserveState: true, replace: true });
const setBook = (key) => {
    selected.value = '';
    q.value = '';
    visit(key === 'admin' ? {} : { book: key });
};
const submit = () => visit(params());
const go = (n) => visit(params({ page: n }));

const time = (iso) => new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <AdminLayout>
        <PageHeader
            :section="t('Yönetim')"
            :title="t('Denetim kaydı')"
            :description="t('Kim, ne zaman, nereden ne yaptı. Kayıtlar silinmez ve düzenlenmez.')"
        />

        <nav class="-mx-1 flex gap-1 overflow-x-auto pb-1" :aria-label="t('Kayıt defteri')">
            <button
                v-for="b in books"
                :key="b.key"
                type="button"
                class="shrink-0 rounded-[10px] border px-3 py-1.5 text-sm transition"
                :class="book === b.key ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 text-stone-700 hover:bg-stone-100'"
                :aria-pressed="book === b.key"
                @click="setBook(b.key)"
            >
                {{ t(b.label) }}
            </button>
        </nav>

        <form class="mt-3 flex flex-wrap gap-2" role="search" @submit.prevent="submit">
            <label for="audit-action" class="sr-only">{{ t('Olay türü') }}</label>
            <select id="audit-action" v-model="selected" class="rounded-[10px] border border-stone-300 px-3 py-2 text-sm" @change="submit">
                <option value="">{{ t('Bütün olaylar') }}</option>
                <option v-for="(count, code) in actions" :key="code" :value="code">{{ label(code) }} ({{ count }})</option>
            </select>
            <label for="audit-search" class="sr-only">{{ t('E-posta, firma ya da IP ara') }}</label>
            <input id="audit-search" v-model="q" type="search" :placeholder="book === 'admin' ? t('E-posta ya da IP ara') : t('Firma ya da e-posta ara')" class="w-full max-w-xs rounded-[10px] border border-stone-300 px-3 py-2 text-sm">
            <button type="submit" class="rounded-[10px] bg-stone-900 px-4 py-2 text-sm text-white hover:bg-stone-700">{{ t('Ara') }}</button>
        </form>

        <p class="mt-3 text-sm text-stone-500">{{ t(':count kayıt', { count: entries.total }) }}</p>

        <div class="mt-2 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                        <th class="px-4 py-2 font-medium">{{ t('Zaman') }}</th>
                        <th class="px-4 py-2 font-medium">{{ t('Olay') }}</th>
                        <th class="px-4 py-2 font-medium">{{ t('Kim') }}</th>
                        <th class="hidden px-4 py-2 font-medium lg:table-cell">{{ t('Ayrıntı') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!entries.data.length"><td colspan="4" class="px-4 py-6 text-center text-stone-500">{{ t('Kayıt yok.') }}</td></tr>
                    <tr v-for="e in entries.data" :key="e.id" class="border-b border-stone-100 align-top last:border-0">
                        <td class="whitespace-nowrap px-4 py-3 text-stone-700">{{ time(e.at) }}</td>
                        <td class="px-4 py-3">
                            <span :class="warn.includes(e.action) ? 'font-semibold text-red-800' : 'text-stone-900'">{{ label(e.action) }}</span>
                            <p v-if="e.tenant" class="text-xs">
                                <Link :href="`/yonetim/tenants/${e.tenantId}`" class="text-stone-600 underline-offset-2 hover:underline">{{ e.tenant }}</Link>
                            </p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="break-all text-stone-800">{{ e.who ?? '—' }}</p>
                            <p class="text-xs text-stone-500">{{ e.ip ?? '' }}</p>
                            <p v-if="e.agent" class="hidden text-xs text-stone-400 md:block">{{ e.agent }}</p>
                        </td>
                        <td class="hidden max-w-md px-4 py-3 font-mono text-xs text-stone-600 lg:table-cell"><p class="break-words">{{ e.detail || '—' }}</p></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="entries.lastPage > 1" class="mt-4 flex items-center justify-between text-sm">
            <button type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 disabled:opacity-40" :disabled="entries.currentPage <= 1" @click="go(entries.currentPage - 1)">{{ t('Önceki') }}</button>
            <span class="text-stone-600">{{ t('Sayfa :page / :last', { page: entries.currentPage, last: entries.lastPage }) }}</span>
            <button type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 disabled:opacity-40" :disabled="entries.currentPage >= entries.lastPage" @click="go(entries.currentPage + 1)">{{ t('Sonraki') }}</button>
        </div>
    </AdminLayout>
</template>
