<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import PageHeader from '../../Components/PageHeader.vue';
import StatCard from '../../Components/StatCard.vue';
import AdminLayout from '../../Layouts/AdminLayout.vue';
import { intlLocale, useI18n } from '../../lib/i18n';

/*
 * SİSTEM SAĞLIĞI — her açılış canlı ölçümdür (SystemHealth). Bir bölümün
 * kaynağı okunamazsa o bölüm hatasını gösterir, diğerleri yine çizilir.
 */
const props = defineProps({
    health: { type: Object, required: true },
});

const { t } = useI18n();

const s = (key) => props.health[key] ?? { ok: false, error: t('Veri yok') };
const alerts = computed(() => s('alerts'));
const scheduler = computed(() => s('scheduler'));
const queues = computed(() => s('queues'));
const failed = computed(() => s('failedJobs'));
const sync = computed(() => s('sync'));
const channels = computed(() => s('channels'));
const backup = computed(() => s('backup'));
const logs = computed(() => s('logErrors'));
const disk = computed(() => s('disk'));

const when = (iso) => (iso
    ? new Date(iso).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
    : '—');

const queueTotal = computed(() => (queues.value.ok ? queues.value.data.sizes.reduce((n, q) => n + q.size, 0) : 0));
const horizonLabel = { running: 'Çalışıyor', paused: 'Duraklatıldı', inactive: 'Çalışmıyor' };
const statusList = (obj) => Object.entries(obj ?? {}).sort((a, b) => b[1] - a[1]);

const refresh = () => router.reload({ only: ['health'] });
</script>

<template>
    <AdminLayout>
        <PageHeader :section="t('Yönetim')" :title="t('Sistem sağlığı')" :description="t('Kuyruk, zamanlayıcı, kanal bağlantıları, yedek ve hata kaydı. Rakamlar sayfa açıldığı anda ölçülür.')">
            <template #actions>
                <button type="button" class="rounded-[10px] border border-stone-300 px-4 py-2 text-sm text-stone-700 transition hover:bg-stone-100" @click="refresh">
                    {{ t('Yenile') }}
                </button>
            </template>
        </PageHeader>
        <p class="-mt-2 mb-5 text-xs text-stone-500">{{ t('Ölçüm: :time', { time: when(health.measuredAt) }) }}</p>

        <!-- ŞU ANKİ ALARMLAR: 5 dakikada bir 34Devs'e giden ops:watch bulgularının aynısı. -->
        <section class="rounded-[14px] border p-5" :class="alerts.ok && alerts.data.length ? 'border-red-200 bg-red-50' : 'border-stone-200 bg-white'">
            <h2 class="text-sm font-semibold text-stone-900">{{ t('Şu anki alarmlar') }}</h2>
            <p v-if="!alerts.ok" class="mt-2 text-sm text-red-700">{{ t('Ölçülemedi: :error', { error: alerts.error }) }}</p>
            <p v-else-if="!alerts.data.length" class="mt-2 text-sm text-emerald-800">{{ t('Alarm yok. Kuyruk, devre kesici, hız sınırı, ölü işlem, kur ve kanal sağlığı eşiklerin içinde.') }}</p>
            <ul v-else class="mt-3 space-y-3">
                <li v-for="(a, i) in alerts.data" :key="i" class="text-sm">
                    <p class="font-medium text-red-900">{{ a.title }}</p>
                    <p class="mt-0.5 whitespace-pre-line text-red-800">{{ a.body }}</p>
                </li>
            </ul>
        </section>

        <div class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard
                :label="t('Zamanlayıcı')"
                :value="scheduler.ok ? (scheduler.data.alive ? t('Çalışıyor') : t('Durmuş olabilir')) : '—'"
                :hint="scheduler.ok ? t('Son tur: :time', { time: when(scheduler.data.lastWatchAt) }) : scheduler.error"
                :tone="scheduler.ok && scheduler.data.alive ? 'good' : 'warning'"
            />
            <StatCard
                :label="t('Kuyruk (Horizon)')"
                :value="queues.ok ? t(horizonLabel[queues.data.horizon] ?? queues.data.horizon) : '—'"
                :hint="queues.ok ? t(':count iş bekliyor', { count: queueTotal }) : queues.error"
                :tone="queues.ok && queues.data.horizon === 'running' ? 'good' : 'error'"
            />
            <StatCard
                :label="t('Başarısız iş · 24 saat')"
                :value="failed.ok ? failed.data.last24h : '—'"
                :hint="failed.ok ? t('Toplam: :count', { count: failed.data.total }) : failed.error"
                :tone="failed.ok && failed.data.last24h === 0 ? 'good' : 'warning'"
            />
            <StatCard
                :label="t('Disk')"
                :value="disk.ok ? `%${disk.data.usedPct}` : '—'"
                :hint="disk.ok ? t(':free GB boş / :total GB', { free: disk.data.freeGb, total: disk.data.totalGb }) : disk.error"
                :tone="disk.ok && disk.data.usedPct < 80 ? 'good' : 'warning'"
            />
        </div>

        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <section class="rounded-[14px] border border-stone-200 bg-white p-5">
                <h2 class="text-sm font-semibold text-stone-900">{{ t('Yedek') }}</h2>
                <p v-if="!backup.ok" class="mt-2 text-sm text-red-700">{{ backup.error }}</p>
                <template v-else>
                    <div v-if="!backup.data.offsiteConfigured" class="mt-3 rounded-[10px] border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <p class="font-medium">{{ t('Sunucu dışı yedek kurulmadı') }}</p>
                        <p class="mt-1">{{ t('Eksik ayarlar: :list', { list: backup.data.missing.join(', ') }) }}</p>
                        <p class="mt-1 text-xs">{{ t('Sunucudaki gece yedeği bundan bağımsız alınıyor; bu ekrandan görünmez.') }}</p>
                    </div>
                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex justify-between gap-3">
                            <dt class="text-stone-600">{{ t('Son sunucu dışı yedek') }}</dt>
                            <dd class="text-right text-stone-900">
                                <template v-if="backup.data.lastOffsite">{{ when(backup.data.lastOffsite.at) }} · {{ backup.data.lastOffsite.status === 'ok' ? t('Başarılı') : t('Başarısız') }}<br><span class="text-xs text-stone-500">{{ backup.data.lastOffsite.detail }}</span></template>
                                <template v-else>{{ t('Kayıt yok') }}</template>
                            </dd>
                        </div>
                        <div class="flex justify-between gap-3">
                            <dt class="text-stone-600">{{ t('Son geri yükleme denemesi') }}</dt>
                            <dd class="text-right text-stone-900">
                                <template v-if="backup.data.lastVerify">{{ when(backup.data.lastVerify.at) }} · {{ backup.data.lastVerify.status === 'ok' ? t('Başarılı') : t('Başarısız') }}<br><span class="text-xs text-stone-500">{{ backup.data.lastVerify.detail }}</span></template>
                                <template v-else>{{ t('Kayıt yok') }}</template>
                            </dd>
                        </div>
                        <div class="flex justify-between gap-3">
                            <dt class="text-stone-600">{{ t('Dışarıdan nabız izleme') }}</dt>
                            <dd class="text-stone-900">{{ scheduler.ok && scheduler.data.heartbeatConfigured ? t('Kurulu') : t('Kurulmadı') }}</dd>
                        </div>
                    </dl>
                </template>
            </section>

            <section class="rounded-[14px] border border-stone-200 bg-white p-5">
                <h2 class="text-sm font-semibold text-stone-900">{{ t('Senkron · son 24 saat') }}</h2>
                <p v-if="!sync.ok" class="mt-2 text-sm text-red-700">{{ sync.error }}</p>
                <dl v-else class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-stone-600">{{ t('Kanal API isteği') }}</dt><dd class="tabular-nums text-stone-900">{{ sync.data.apiCalls24h }}</dd></div>
                    <div class="flex justify-between"><dt class="text-stone-600">{{ t('Hatalı istek') }}</dt><dd class="tabular-nums" :class="sync.data.apiErrors24h ? 'text-red-700' : 'text-stone-900'">{{ sync.data.apiErrors24h }}</dd></div>
                    <div class="flex justify-between"><dt class="text-stone-600">{{ t('Hız sınırına takılan (429)') }}</dt><dd class="tabular-nums text-stone-900">{{ sync.data.rateLimited24h }}</dd></div>
                    <div class="flex justify-between"><dt class="text-stone-600">{{ t('Bekleyen senkron işlemi') }}</dt><dd class="tabular-nums text-stone-900">{{ sync.data.operationsOpen }}</dd></div>
                    <div class="flex justify-between"><dt class="text-stone-600">{{ t('İşlenmemiş olay (5 dk+)') }}</dt><dd class="tabular-nums" :class="sync.data.outboxUnconsumed ? 'text-amber-800' : 'text-stone-900'">{{ sync.data.outboxUnconsumed }}</dd></div>
                    <div class="border-t border-stone-100 pt-2">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-stone-500">{{ t('Senkron işlemleri · duruma göre') }}</dt>
                        <dd class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                            <span v-for="[status, n] in statusList(sync.data.operations24h)" :key="status" class="tabular-nums text-stone-800"><span class="font-mono text-xs text-stone-500">{{ status }}</span> {{ n }}</span>
                            <span v-if="!statusList(sync.data.operations24h).length" class="text-stone-500">{{ t('İşlem yok') }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-wide text-stone-500">{{ t('Gelen kanal olayları · duruma göre') }}</dt>
                        <dd class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                            <span v-for="[status, n] in statusList(sync.data.inbox24h)" :key="status" class="tabular-nums text-stone-800"><span class="font-mono text-xs text-stone-500">{{ status }}</span> {{ n }}</span>
                            <span v-if="!statusList(sync.data.inbox24h).length" class="text-stone-500">{{ t('Olay yok') }}</span>
                        </dd>
                    </div>
                </dl>
            </section>
        </div>

        <section class="mt-6 rounded-[14px] border border-stone-200 bg-white p-5">
            <h2 class="text-sm font-semibold text-stone-900">{{ t('Kanal bağlantıları') }}</h2>
            <p v-if="!channels.ok" class="mt-2 text-sm text-red-700">{{ channels.error }}</p>
            <template v-else>
                <p class="mt-1 text-sm text-stone-600">{{ t(':count bağlı kanal, :bad tanesi sağlıksız.', { count: channels.data.connected, bad: channels.data.unhealthy.length }) }}</p>
                <ul v-if="channels.data.unhealthy.length" class="mt-3 divide-y divide-stone-100 text-sm">
                    <li v-for="(c, i) in channels.data.unhealthy" :key="i" class="py-2">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <span><Link :href="`/yonetim/tenants/${c.tenantId}`" class="font-medium text-stone-900 underline-offset-2 hover:underline">{{ c.tenant }}</Link> <span class="text-stone-500">· {{ c.channel }} · {{ c.label }}</span></span>
                            <span class="font-mono text-xs text-red-700">{{ c.health }}</span>
                        </div>
                        <p v-if="c.lastError" class="mt-1 break-words text-xs text-stone-600">{{ c.lastError }}</p>
                    </li>
                </ul>
            </template>
        </section>

        <section class="mt-6 rounded-[14px] border border-stone-200 bg-white p-5">
            <h2 class="text-sm font-semibold text-stone-900">{{ t('Kuyruklar') }}</h2>
            <p v-if="!queues.ok" class="mt-2 text-sm text-red-700">{{ queues.error }}</p>
            <ul v-else class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-3 lg:grid-cols-4">
                <li v-for="q in queues.data.sizes" :key="q.name" class="flex justify-between gap-2">
                    <span class="font-mono text-xs text-stone-600">{{ q.name }}</span>
                    <b class="tabular-nums" :class="q.size > 100 ? 'text-amber-800' : 'text-stone-900'">{{ q.size }}</b>
                </li>
            </ul>
        </section>

        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <section class="rounded-[14px] border border-stone-200 bg-white p-5">
                <h2 class="text-sm font-semibold text-stone-900">{{ t('Son başarısız işler') }}</h2>
                <p v-if="!failed.ok" class="mt-2 text-sm text-red-700">{{ failed.error }}</p>
                <p v-else-if="!failed.data.recent.length" class="mt-2 text-sm text-stone-500">{{ t('Başarısız iş yok.') }}</p>
                <ul v-else class="mt-3 divide-y divide-stone-100 text-sm">
                    <li v-for="(j, i) in failed.data.recent" :key="i" class="py-2">
                        <div class="flex justify-between gap-2"><span class="truncate font-medium text-stone-900">{{ j.job }}</span><span class="shrink-0 text-xs text-stone-500">{{ when(j.at) }}</span></div>
                        <p class="mt-0.5 font-mono text-xs text-stone-500">{{ j.queue }}</p>
                        <p class="mt-1 break-words text-xs text-stone-700">{{ j.error }}</p>
                    </li>
                </ul>
            </section>

            <section class="rounded-[14px] border border-stone-200 bg-white p-5">
                <h2 class="text-sm font-semibold text-stone-900">{{ t('Hata kaydı · son 24 saat') }}</h2>
                <p v-if="!logs.ok" class="mt-2 text-sm text-red-700">{{ logs.error }}</p>
                <template v-else>
                    <p class="mt-1 text-sm text-stone-600">{{ t(':count hata satırı', { count: logs.data.count24h }) }}</p>
                    <ul v-if="logs.data.recent.length" class="mt-3 divide-y divide-stone-100 text-sm">
                        <li v-for="(l, i) in logs.data.recent" :key="i" class="py-2">
                            <div class="flex justify-between gap-2"><span class="font-mono text-xs text-red-700">{{ l.level }}</span><span class="text-xs text-stone-500">{{ when(l.at) }}</span></div>
                            <p class="mt-1 break-words text-xs text-stone-700">{{ l.message }}</p>
                        </li>
                    </ul>
                </template>
            </section>
        </div>
    </AdminLayout>
</template>
