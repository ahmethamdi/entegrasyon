<script setup>
import { brandIcon } from '../../lib/format.js';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import WriteGuard from '../../Components/WriteGuard.vue';
import PanelLayout from '../../Layouts/PanelLayout.vue';
import { k, useI18n } from '../../lib/i18n';

const props = defineProps({
    // [{ code, name, unverified, autoTracking, hint, fields: [{ name, label, type, required, help, options }],
    //    account: { status, environment, username, details: [{ label, value }], lastError, verifiedAt } | null }]
    carriers: { type: Array, default: () => [] },
});

const { t } = useI18n();
const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);
const errors = computed(() => page.props.errors ?? {});

const statusLabels = {
    connected: { text: k('Bağlı'), class: 'bg-emerald-50 text-emerald-800 border-emerald-200' },
    revoked: { text: k('Bağlantı koptu'), class: 'bg-red-50 text-red-800 border-red-200' },
};

// Firma başına ayrı form: biri gönderilirken öteki etkilenmez.
const forms = reactive({});
for (const carrier of props.carriers) {
    const fields = Object.fromEntries((carrier.fields ?? []).map((field) => [field.name, '']));
    forms[carrier.code] = useForm({
        provider: carrier.code,
        environment: carrier.account?.environment ?? 'live',
        ...fields,
    });
}

const editing = reactive({});

function save(code) {
    forms[code].post('/settings/shipping', {
        preserveScroll: true,
        onSuccess: () => {
            forms[code].reset(...(props.carriers.find((c) => c.code === code)?.fields ?? []).map((f) => f.name));
            editing[code] = false;
        },
    });
}

function remove(carrier) {
    if (!window.confirm(t(':name hesabı kaldırılsın mı? Açılmış gönderiler firmada kalır.', { name: carrier.name }))) return;
    router.delete(`/settings/shipping/${carrier.code}`, { preserveScroll: true });
}
</script>

<template>
    <PanelLayout>
        <PageHeader :section="t('Katalog')" :title="t('Kargo')" />
        <WriteGuard permission="settings.manage">

            <p v-if="flashSuccess" class="mt-4 rounded-[10px] border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                {{ flashSuccess }}
            </p>

            <p class="mt-6 max-w-2xl text-sm text-stone-600">
                {{ t('Kendi kargo sözleşmenizle gönderi açın: siparişten kargo gönderisi oluşturulur, etiket buradan basılır. Alıcının adı, adresi ve telefonu gönderi anında kanaldan okunur ve 34Pazar\'da saklanmaz.') }}
            </p>
            <p class="mt-2 max-w-2xl text-sm text-stone-600">
                {{ t('Etiketin hazır olması kargoya verildi demek değildir: takip numarası kanala, paket kargoya teslim edilince gider.') }}
            </p>

            <div class="mt-6 grid gap-4 lg:grid-cols-2">
                <section v-for="carrier in carriers" :key="carrier.code" class="rounded-[14px] border border-stone-200 bg-white p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-3">
                            <span class="flex size-11 shrink-0 items-center justify-center rounded-[10px] border border-stone-200 bg-stone-50">
                                <img v-if="brandIcon(carrier.code)" :src="brandIcon(carrier.code)" alt="" class="size-6 object-contain">
                            </span>
                            <p class="text-base font-semibold text-stone-900">{{ carrier.name }}</p>
                        </div>
                        <span
                            v-if="carrier.account && statusLabels[carrier.account.status]"
                            class="rounded-full border px-2.5 py-0.5 text-xs font-medium"
                            :class="statusLabels[carrier.account.status].class"
                        >
                            {{ t(statusLabels[carrier.account.status].text) }}
                        </span>
                    </div>

                    <p v-if="carrier.unverified" class="mt-2 rounded-[10px] border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        {{ t('Bu firma belgesine göre bağlandı; gerçek bir hesapta henüz denenmedi. İlk gönderilerinizi firmanın kendi panelinden de kontrol edin.') }}
                    </p>

                    <p class="mt-2 text-xs text-stone-500">
                        {{ carrier.autoTracking
                            ? t('Durum kendiliğinden izlenir: kargo paketi teslim alınca takip numarası kanala bildirilir.')
                            : t('Firma durum sorgusu sunmuyor: paketi kuryeye verince sipariş ekranından "Kargoya verdim" deyin; takip numarası kanala gider.') }}
                    </p>

                    <p v-if="errors['carrier_' + carrier.code]" class="mt-3 rounded-[10px] border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                        {{ errors['carrier_' + carrier.code] }}
                    </p>

                    <div v-if="carrier.account && !editing[carrier.code]" class="mt-4 text-sm">
                        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 border-t border-stone-100 pt-4">
                            <template v-if="carrier.account.username">
                                <dt class="text-stone-500">{{ t('Kullanıcı') }}</dt>
                                <dd class="font-mono text-stone-900">{{ carrier.account.username }}</dd>
                            </template>
                            <template v-for="detail in carrier.account.details ?? []" :key="detail.label">
                                <dt class="text-stone-500">{{ detail.label }}</dt>
                                <dd class="font-mono text-stone-900">{{ detail.value }}</dd>
                            </template>
                            <dt class="text-stone-500">{{ t('Ortam') }}</dt>
                            <dd class="text-stone-900">{{ carrier.account.environment === 'test' ? t('Test ortamı (gerçek gönderi açılmaz)') : t('Canlı') }}</dd>
                        </dl>
                        <p v-if="carrier.account.lastError" class="mt-2 text-xs text-red-700">{{ carrier.account.lastError }}</p>
                        <div class="flex gap-2 pt-4">
                            <button type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 text-[13px] font-medium text-stone-700 hover:bg-stone-50" @click="editing[carrier.code] = true">
                                {{ t('Bilgileri değiştir') }}
                            </button>
                            <button type="button" class="rounded-[10px] border border-red-200 px-3 py-1.5 text-[13px] font-medium text-red-700 hover:bg-red-50" @click="remove(carrier)">
                                {{ t('Kaldır') }}
                            </button>
                        </div>
                    </div>

                    <form v-else class="mt-4 space-y-3" @submit.prevent="save(carrier.code)">
                        <label v-for="field in carrier.fields" :key="field.name" class="block text-xs font-medium text-stone-700">
                            {{ field.label }}
                            <select
                                v-if="field.type === 'select'"
                                v-model="forms[carrier.code][field.name]"
                                :required="field.required"
                                class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-1.5 text-sm"
                            >
                                <option value="" disabled>{{ t('Seçin') }}</option>
                                <option v-for="(label, value) in field.options" :key="value" :value="value">{{ label }}</option>
                            </select>
                            <input
                                v-else
                                v-model="forms[carrier.code][field.name]"
                                :type="['password', 'number'].includes(field.type) ? field.type : 'text'"
                                :step="field.type === 'number' ? 'any' : null"
                                :autocomplete="field.type === 'password' ? 'new-password' : 'off'"
                                :required="field.required"
                                class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-1.5 text-sm"
                            />
                            <span v-if="field.help" class="mt-1 block font-normal text-stone-500">{{ field.help }}</span>
                            <span v-if="forms[carrier.code].errors[field.name]" class="mt-1 block font-normal text-red-700">{{ forms[carrier.code].errors[field.name] }}</span>
                        </label>
                        <label class="block text-xs font-medium text-stone-700">
                            {{ t('Ortam') }}
                            <select v-model="forms[carrier.code].environment" class="mt-1 w-full rounded-[10px] border border-stone-300 px-3 py-1.5 text-sm">
                                <option value="live">{{ t('Canlı') }}</option>
                                <option value="test">{{ t('Test ortamı (gerçek gönderi açılmaz)') }}</option>
                            </select>
                        </label>
                        <p class="text-xs text-stone-500">
                            {{ carrier.hint }}
                        </p>
                        <div class="flex gap-2">
                            <button
                                type="submit"
                                :disabled="forms[carrier.code].processing"
                                class="rounded-[10px] bg-stone-900 px-4 py-1.5 text-sm font-medium text-white transition hover:bg-stone-700 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {{ t('Bağla') }}
                            </button>
                            <button v-if="carrier.account" type="button" class="rounded-[10px] border border-stone-300 px-3 py-1.5 text-sm text-stone-700" @click="editing[carrier.code] = false">
                                {{ t('Vazgeç') }}
                            </button>
                        </div>
                    </form>
                </section>
            </div>
        </WriteGuard>
    </PanelLayout>
</template>
