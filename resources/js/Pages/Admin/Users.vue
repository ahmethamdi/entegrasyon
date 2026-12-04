<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';

const props = defineProps({
    search: { type: String, default: '' },
    filter: { type: String, default: 'all' },
    counts: { type: Object, required: true },
    users: { type: Object, required: true },
});

const { t } = useI18n();
const page = usePage();
const q = ref(props.search);
const flashSuccess = computed(() => page.props.flash?.success);
const verificationError = computed(() => page.props.errors?.verification ?? null);

/* Süzgeçler "kaç kişi gerçekten kullanıyor" sorusunun parçaları. */
const tabs = [
    { key: 'all', label: 'Tümü' },
    { key: 'unverified', label: 'Doğrulamamış' },
    { key: 'never', label: 'Hiç giriş yapmamış' },
    { key: 'inactive', label: '30 gündür girmemiş' },
    { key: 'no_tenant', label: 'Firması yok' },
];

const params = (extra = {}) => ({
    ...(q.value ? { q: q.value } : {}),
    ...(props.filter !== 'all' ? { filter: props.filter } : {}),
    ...extra,
});
const visit = (p) => router.get('/yonetim/users', p, { preserveState: true, replace: true });
const submit = () => visit(params());
const setFilter = (key) => visit({ ...(q.value ? { q: q.value } : {}), ...(key !== 'all' ? { filter: key } : {}) });
const go = (n) => visit(params({ page: n }));

const resend = (user) => {
    if (!window.confirm(t(':email adresine doğrulama postası yeniden gönderilsin mi?', { email: user.email }))) return;
    router.post(`/yonetim/users/${user.id}/verification`, {}, { preserveScroll: true });
};

const date = (iso) => (iso ? new Date(iso).toLocaleDateString(intlLocale(), { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
const roleLabel = { owner: 'Sahip', admin: 'Yönetici', warehouse: 'Depo', viewer: 'İzleyici' };
</script>

<template>
    <AdminLayout>
        <PageHeader :section="t('Yönetim')" :title="t('Kullanıcılar')" :description="t(':count kullanıcı hesabı', { count: counts.all })" />

        <div v-if="flashSuccess" class="mb-4 rounded-[14px] border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">{{ flashSuccess }}</div>
        <div v-if="verificationError" class="mb-4 rounded-[14px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">{{ verificationError }}</div>

        <nav class="-mx-1 flex gap-1 overflow-x-auto pb-1" :aria-label="t('Kullanıcı süzgeci')">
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
            <label for="user-search" class="sr-only">{{ t('Ad ya da e-posta ara') }}</label>
            <input id="user-search" v-model="q" type="search" :placeholder="t('Ad ya da e-posta ara')" class="w-full max-w-sm rounded-[10px] border border-stone-300 px-3 py-2 text-sm">
            <button type="submit" class="rounded-[10px] bg-stone-900 px-4 py-2 text-sm text-white hover:bg-stone-700">{{ t('Ara') }}</button>
        </form>

        <div class="mt-4 overflow-x-auto rounded-[14px] border border-stone-200 bg-white">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-stone-200 text-left text-xs text-stone-500">
                        <th class="px-4 py-2 font-medium">{{ t('Kullanıcı') }}</th>
                        <th class="px-4 py-2 font-medium">{{ t('Firma') }}</th>
                        <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Kayıt') }}</th>
                        <th class="hidden px-4 py-2 font-medium md:table-cell">{{ t('Son giriş') }}</th>
                        <th class="px-4 py-2 font-medium">{{ t('Durum') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!users.data.length"><td colspan="5" class="px-4 py-6 text-center text-stone-500">{{ t('Bu süzgeçte kullanıcı yok.') }}</td></tr>
                    <tr v-for="u in users.data" :key="u.id" class="border-b border-stone-100 align-top last:border-0">
                        <td class="px-4 py-3">
                            <p class="font-medium text-stone-900">{{ u.name }}</p>
                            <p class="break-all text-xs text-stone-500">{{ u.email }}</p>
                            <p class="mt-1 text-xs text-stone-500 md:hidden">{{ t('Kayıt') }}: {{ date(u.createdAt) }} · {{ t('Son giriş') }}: {{ date(u.lastLoginAt) }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p v-if="!u.tenants.length" class="text-stone-500">—</p>
                            <p v-for="m in u.tenants" :key="m.id" class="text-stone-800">
                                <Link :href="`/yonetim/tenants/${m.id}`" class="underline-offset-2 hover:underline">{{ m.name }}</Link>
                                <span class="text-xs text-stone-500"> · {{ t(roleLabel[m.role] ?? m.role) }}</span>
                                <span v-if="m.demo" class="ml-1 rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-600">{{ t('Demo') }}</span>
                            </p>
                        </td>
                        <td class="hidden px-4 py-3 text-stone-700 md:table-cell">{{ date(u.createdAt) }}</td>
                        <td class="hidden px-4 py-3 text-stone-700 md:table-cell">{{ date(u.lastLoginAt) }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-1">
                                <span v-if="u.verified" class="rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-800">{{ t('Doğrulanmış') }}</span>
                                <span v-else class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900">{{ t('Doğrulanmamış') }}</span>
                                <span v-if="u.superAdmin" class="rounded bg-stone-900 px-1.5 py-0.5 text-xs text-white">{{ t('Platform yöneticisi') }}</span>
                                <span v-if="u.twoFactor" class="rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-700">{{ t('2 adımlı') }}</span>
                            </div>
                            <button v-if="!u.verified" type="button" class="mt-2 text-xs text-stone-700 underline hover:text-stone-900" @click="resend(u)">
                                {{ t('Doğrulama postasını yeniden gönder') }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="users.lastPage > 1" class="mt-4 flex items-center justify-between text-sm">
            <button type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 disabled:opacity-40" :disabled="users.currentPage <= 1" @click="go(users.currentPage - 1)">{{ t('Önceki') }}</button>
            <span class="text-stone-600">{{ t('Sayfa :page / :last', { page: users.currentPage, last: users.lastPage }) }}</span>
            <button type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 disabled:opacity-40" :disabled="users.currentPage >= users.lastPage" @click="go(users.currentPage + 1)">{{ t('Sonraki') }}</button>
        </div>
    </AdminLayout>
</template>
