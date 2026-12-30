<script setup>
import BrandMark from '../Components/BrandMark.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { k, switchLocale, useI18n } from '../lib/i18n';

const props = defineProps({
    /*
     * Geniş içerik (ERP liste görünümü, 17 Kas 2026 kullanıcı kararı):
     * yoğun tablolar (Siparişler, Ürünler) ekranın tamamını kullanır;
     * diğer ekranlar okunaklı genişlikte (max-w-6xl) kalır.
     */
    wide: { type: Boolean, default: false },
});

const page = usePage();
const { t, locale } = useI18n();

const tenantName = computed(() => page.props.tenant?.name ?? '');

/*
 * S7 · rol yetkileri. Menü YALNIZ GÖRÜNÜM: göremediği bölümün bağlantısını
 * elle yazan üye `AuthorizeTenantRoute`'tan 403 alır. `perm` taşımayan öğe
 * herkese görünür.
 */
const permissions = computed(() => page.props.permissions ?? []);
const allowed = (item) => !item.perm || permissions.value.includes(item.perm);

/* Birden çok firmanın üyesi olan kullanıcı firma değiştirir. */
const memberships = computed(() => page.props.memberships ?? []);
function switchTenant(event) {
    router.post('/tenants/switch', { tenant_id: event.target.value });
}

/*
 * Sol sidebar gezinmesi (kullanıcı kararı, 21 Ağustos 2026).
 *
 * ÜST ŞERİTTEN SOL SIDEBAR'A GEÇİLDİ. Menü `/help` ile ON BİR öğeye
 * çıkmıştı ve yatay şeritte yer daralıyordu; sidebar dikeyde
 * sınırsızdır ve on ikinci öğe düzeni bozmaz.
 *
 * ÖĞELER ÜÇ GRUBA AYRILDI. On bir düz öğe tarama maliyetini yükseltir
 * (Hick yasası: karar süresi seçenek sayısıyla logaritmik artar);
 * gruplama sayacı grup başına sıfırlar.
 *
 * SIRA KULLANIM SIKLIĞINA GÖRE: satıcı siparişi ve stoğu günde defalarca
 * açar. 5 Ekim'den beri stok AYRI EKRAN DEĞİL, Ürünler listesinde
 * (kullanıcı kararı) — bu yüzden "Ürünler" günlük grupta, Siparişler'in
 * hemen altında.
 *
 * "Abonelik" ve "Yardım" gezinme değil HESAP öğeleridir; sidebar
 * altında, ayrı bir bölümde yaşarlar (yerleşik SaaS konvansiyonu).
 */
const ICONS = {
    home: 'M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z',
    orders: 'M6 6h15l-2 9H7L5 3H2 M9 20h.01 M18 20h.01',
    products: 'M21 8l-9-5-9 5 9 5 9-5z M3 8v8l9 5 9-5V8',
    channels: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1 M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
    returns: 'M9 14L4 9l5-5 M4 9h11a5 5 0 0 1 0 10h-3',
    questions: 'M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z',
    catalog: 'M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z M7.5 7.5h.01',
    finance: 'M4 19V9 M10 19V5 M16 19v-7 M22 19H2',
    advanced: 'M4 21v-7 M4 10V3 M12 21v-9 M12 8V3 M20 21v-5 M20 12V3 M1 14h6 M9 8h6 M17 16h6',
    account: 'M20 21a8 8 0 0 0-16 0 M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10z',
};

/*
 * Yön A "Sade beyaz" (kullanıcı kararı, 13 Kasım 2026).
 *
 * HİÇBİR EKRAN MENÜDEN ÇIKMADI — kullanıcı kararı. Tasarım taslağındaki
 * kısa menü yalnız günlük grubu gösteriyordu; geri kalanlar başlıklı
 * gruplara ve kapalı "Gelişmiş"e dağıtıldı.
 *
 * GÜNLÜK GRUP İKONLUDUR, diğerleri değil: ikon taramayı hızlandırır ama
 * her satırda olsaydı ayırt edici olmaktan çıkardı. Rozet (`badge`)
 * paylaşılan `navBadges`'ten gelir; sıfırsa gösterilmez.
 *
 * Stok AYRI EKRAN DEĞİL, Ürünler listesinde (5 Ekim kullanıcı kararı).
 */
const navGroups = [
    {
        heading: null,
        items: [
            { href: '/panel', label: k('Ana sayfa'), perm: 'panel', icon: ICONS.home },
            { href: '/orders', label: k('Siparişler'), perm: 'orders.view', icon: ICONS.orders, badge: 'brand' },
            { href: '/products', label: k('Ürünler'), perm: 'stock.view', icon: ICONS.products },
            { href: '/channels', label: k('Kanallar'), perm: 'channels.view', icon: ICONS.channels },
            { href: '/returns', label: k('İadeler'), perm: 'orders.view', icon: ICONS.returns },
            { href: '/questions', label: k('Müşteri soruları'), perm: 'orders.view', icon: ICONS.questions, badge: 'muted' },
        ],
    },
    {
        heading: k('Katalog'),
        icon: ICONS.catalog,
        items: [
            // Satış hızından kalan gün ve sipariş önerisi (salt okunur).
            { href: '/reports/stock-forecast', label: k('Stok tahmini'), perm: 'stock.view' },
            { href: '/suppliers', label: k('Tedarikçi XML'), perm: 'catalog.view' },
            // Onaylar günlük işe yakın: Trendyol'un red sebebi burada.
            { href: '/approvals', label: k('Kanal onayları'), perm: 'catalog.view' },
            // Süreli indirim; kalıcı kanal farkı Kanallar → "Fiyat kuralı"nda.
            { href: '/campaigns', label: k('Kampanyalar'), perm: 'catalog.view' },
            // Satıcının kendi kargo sözleşmesi; acil kapatma anahtarıyla gizlenir.
            { href: '/settings/shipping', label: k('Kargo'), feature: 'carrierShipping', perm: 'settings.view' },
            // Satıcının kendi Netgsm hesabıyla bildirim SMS'leri.
            { href: '/settings/sms', label: k('SMS bildirimleri'), feature: 'sms', perm: 'settings.view' },
        ],
    },
    {
        heading: k('Finans'),
        icon: ICONS.finance,
        items: [
            // Mutabakat: kanaldaki fiyat/stok bizimkiyle aynı mı.
            { href: '/reconciliation', label: k('Fiyat ve stok kontrolü'), perm: 'catalog.view' },
            { href: '/reports/profit', label: k('Kâr paneli'), perm: 'finance.view' },
            { href: '/reports/pricing', label: k('Fiyat ve kâr'), perm: 'finance.view' },
            { href: '/reports/contribution', label: k('Katkı raporu'), perm: 'finance.view' },
            { href: '/settings/charge-rules', label: k('Kesinti varsayılanları'), perm: 'finance.view' },
            { href: '/reports/oversell', label: k('Fazla satış koruması'), perm: 'catalog.view' },
            // e-Fatura ile muhasebe aktarımı AYNI bağlantı, AYNI ekran.
            { href: '/settings/invoicing', label: k('Fatura ve muhasebe'), perm: 'settings.view' },
        ],
    },
    {
        /*
         * GELİŞMİŞ — KATLANIR, varsayılan KAPALI. Sistemin iç işleyişi;
         * içinde yapılacak iş çıkarsa ana sayfa "Yapman gerekenler"
         * oraya bağlantı verir.
         */
        heading: k('Gelişmiş'),
        icon: ICONS.advanced,
        collapsible: true,
        items: [
            { href: '/mappings', label: k('Kategori eşleştirme'), perm: 'catalog.view' },
            { href: '/failures', label: k('Gönderilemeyenler'), perm: 'catalog.view' },
            { href: '/metrics', label: k('Sistem durumu'), perm: 'catalog.view' },
        ],
    },
];

const badgeCount = (item) => (item.badge ? Number(page.props.navBadges?.[item.href] ?? 0) : 0);

/* Hesap öğeleri — gezinme listesinin dışında, sidebar altında. */
const accountNav = computed(() => [
    /*
     * Yönetim yalnız süper admin'e görünür. Bu SADECE görünüm: yetki
     * rotadaki `can:superAdmin`'dedir, bağlantıyı elle yazan 403 alır.
     */
    ...(page.props.auth?.user?.isSuperAdmin ? [{ href: '/yonetim', label: k('Yönetim') }] : []),
    { href: '/settings/team', label: k('Ekip'), perm: 'team.manage' },
    { href: '/billing', label: k('Abonelik'), perm: 'billing.manage' },
    { href: '/help', label: k('Yardım') },
].filter(allowed));

/* Dil seçenekleri — her biri KENDİ dilinde yazılır. */
const languages = [
    { code: 'tr', label: 'TR · Türkçe' },
    { code: 'en', label: 'EN · English' },
];

/* Telefon alt menüsü — sıklık sırası; ikonlar 20×20 çizgi. */
const tabItems = [
    { href: '/panel', label: k('Ana sayfa'), perm: 'panel', icon: 'M3 9l7-6 7 6v8H3z M8 17v-5h4v5' },
    { href: '/orders', label: k('Siparişler'), perm: 'orders.view', icon: 'M4 4h12l-1 12H5z M7 4a3 3 0 016 0' },
    { href: '/products', label: k('Ürünler'), perm: 'stock.view', icon: 'M3 6l7-3 7 3-7 3z M3 6v8l7 3 7-3V6 M10 9v8' },
    { href: '/channels', label: k('Kanallar'), perm: 'channels.view', icon: 'M8 12l4-4 M6.5 9.5l-2 2a3 3 0 004 4l2-2 M13.5 10.5l2-2a3 3 0 00-4-4l-2 2' },
];

const currentPath = computed(() => page.url.split('?')[0]);

/*
 * Gelişmiş grubu, içindeki bir ekrandaysan AÇIK başlar: kapalı kalsaydı
 * satıcı bulunduğu sayfanın menüde nerede olduğunu göremezdi.
 */
const advancedOpen = ref(false);

watch(currentPath, (path) => {
    if (navGroups.some((g) => g.collapsible && g.items.some((i) => i.href && path.startsWith(i.href)))) {
        advancedOpen.value = true;
    }
}, { immediate: true });

/*
 * Mobil çekmece (§13 · Faz 4 · panel cilası — sidebar turunda korundu).
 *
 * Dar ekranda sidebar ekranın dışına kayar ve düğmeyle çekmece olarak
 * açılır. Cila öncesi üst şerit 390px görünüm alanında 1001px
 * genişliyordu ve YEDİ ekran ile ÇIKIŞ düğmesi erişilemezdi.
 *
 * SIDEBAR TEK KEZ RENDER EDİLİR. Masaüstü ve mobil için iki ayrı liste
 * yazılsaydı on bir öğe iki yerde yaşar ve zamanla AYRIŞIRDI.
 *
 * MENÜ GEZİNMEDE KAPANIR. Kapanmasaydı seçilen bağlantı yeni ekranı
 * açar ama çekmece açık kalıp içeriği örterdi.
 */
const mobileMenuOpen = ref(false);

watch(currentPath, () => {
    mobileMenuOpen.value = false;
});

/*
 * Çekmece açıkken arkadaki sayfa KAYDIRILMAZ. Kaydırılsaydı kullanıcı
 * çekmeceyi kaydırdığını sanır, arkadaki içerik kayar ve ekran bozuk
 * görünürdü.
 */
watch(mobileMenuOpen, (open) => {
    document.body.classList.toggle('overflow-hidden', open);
});

/* ESC ile kapanır — örtü katmanlarının en yerleşik beklentisi. */
function onKeydown(event) {
    if (event.key === 'Escape' && mobileMenuOpen.value) {
        mobileMenuOpen.value = false;
    }

    if (event.key === 'Escape' && openFlyout.value) {
        openFlyout.value = null;
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    document.body.classList.remove('overflow-hidden');
});

/*
 * Onboarding şeridi (§13 · Faz 4; S11 ile beş adım) — kanal bağla → ürün
 * çek → stok → fatura (isteğe bağlı) → ilk sipariş.
 *
 * İlerleme VERİDEN türetilir ve `HandleInertiaRequests` ile her panel
 * ekranında paylaşılır; şerit bu yüzden layout'ta yaşar, tek bir ekranda
 * değil. Kullanıcı kurulumun ortasında herhangi bir ekrana gidebilir.
 *
 * ZORUNLU ADIMLAR BİTİNCE ŞERİT KAYBOLUR — kullanıcı kararı. KAPATMA YOK,
 * KATLAMA VAR: katlanan şerit tek satır ilerleme çubuğu olarak kalır ve
 * bir tıkla açılır. Katlama yalnız GÖRÜNÜM tercihidir (tarayıcıda, kiracı
 * başına); ilerlemenin kaynağı yine veridir — kapatma saklansaydı
 * ilerlemenin iki gerçek kaynağı olurdu.
 *
 * Şerit yalnız kanal bağlayabilen üyeye (sahip/yönetici) görünür: depo
 * ya da salt okunur üye adımların hiçbirini yapamaz.
 */
const onboarding = computed(() => page.props.onboarding ?? null);

const showOnboarding = computed(() => onboarding.value?.visible === true && permissions.value.includes('channels.manage'));

const collapseKey = computed(() => `34p:kurulum-katli:${page.props.tenant?.id ?? ''}`);
const onboardingCollapsed = ref(false);

function readCollapsed() {
    try {
        onboardingCollapsed.value = window.localStorage.getItem(collapseKey.value) === '1';
    } catch {
        onboardingCollapsed.value = false;
    }
}

function toggleOnboarding() {
    onboardingCollapsed.value = !onboardingCollapsed.value;
    try {
        window.localStorage.setItem(collapseKey.value, onboardingCollapsed.value ? '1' : '0');
    } catch {
        /* Gizli pencere: tercih yalnız bu sayfada geçerli. */
    }
}

onMounted(readCollapsed);
watch(collapseKey, readCollapsed);

const onboardingSteps = [
    {
        key: 'channel',
        label: k('Kanal bağla'),
        done: k('Kanalın bağlı ve çalışıyor.'),
        todo: k('Mağazanı bağla. Bağlantı denenip çalıştığı görülünce kanal açılır.'),
        href: '/channels/create',
        action: k('Kanal bağla'),
    },
    {
        key: 'product',
        label: k('Ürün çek'),
        done: k('Ürünlerin sistemde.'),
        todo: k('Ürünlerini mağazandan, tedarikçi XML\'inden ya da Excel/CSV dosyasından çek.'),
        href: '/products/import',
        action: k('Ürün çek'),
    },
    {
        key: 'stock',
        label: k('Stok'),
        done: k('Stoğun bir kanala ulaştı.'),
        todo: k('Ana depodaki stok sayılarını kontrol et. Stok bir kanala ulaşınca adım kapanır.'),
        href: '/products',
        action: k('Stoğu kontrol et'),
    },
    {
        key: 'invoice',
        label: k('Fatura'),
        done: k('E-fatura hesabın bağlı.'),
        todo: k('e-Fatura entegratörünü (Nilvera) bağla, siparişlerin e-faturası buradan kesilsin.'),
        href: '/settings/invoicing',
        action: k('Faturayı bağla'),
    },
    {
        key: 'order',
        label: k('İlk sipariş'),
        done: k('İlk siparişin 34Pazar\'da.'),
        todo: k('Kanalından ilk sipariş gelince burada görünür; stok diğer kanallarda kendiliğinden düşer.'),
        href: '/orders',
        action: k('Siparişlere git'),
    },
];

/* Adım durumu + "sıradaki" işareti tek yerde birleşir. */
const steps = computed(() =>
    onboardingSteps.map((step) => ({
        ...step,
        isDone: onboarding.value?.steps?.[step.key] === true,
        isNext: onboarding.value?.next === step.key,
        isOptional: (onboarding.value?.optional ?? []).includes(step.key),
    })),
);

const doneCount = computed(() => steps.value.filter((s) => s.isDone).length);

/* Sıradaki adım — şeridin çağrı düğmesi ondan gelir. */
const nextStep = computed(() => steps.value.find((s) => s.isNext) ?? null);

/*
 * MASAÜSTÜ İKON RAYI (ERP görünümü, 17 Kas 2026 kullanıcı kararı).
 *
 * Günlük ekranlar tek tık ikondur; seyrek gruplar (Katalog, Finans,
 * Gelişmiş, Hesap) ikonla AÇILIR PANEL olarak gelir. Panel gezinmede,
 * ESC'de ve dışarı tıklanınca kapanır. Telefon çekmecesi ve alt menü
 * DEĞİŞMEDİ: dar ekranda 60px'lik ray içerikten yer çalardı.
 */
const visibleItems = (group) => group.items.filter((i) => (!i.feature || page.props.features?.[i.feature]) && allowed(i));
const dailyGroup = computed(() => navGroups[0]);
const flyoutGroups = computed(() => navGroups.slice(1).filter((g) => visibleItems(g).length > 0));
const openFlyout = ref(null);
const rail = ref(null);

/*
 * DARALTILABİLİR MENÜ (17 Kas 2026 kullanıcı kararı: "açılır kapanır
 * olsun, siyah olmasın"). Varsayılan TAM menü; daraltınca 60px'lik
 * beyaz ikon ray. Tercih tarayıcıda saklanır (görünüm tercihi).
 */
const collapsed = ref(false);

onMounted(() => {
    try {
        collapsed.value = window.localStorage.getItem('34p:menu-dar') === '1';
    } catch {
        collapsed.value = false;
    }
});

function toggleCollapsed() {
    collapsed.value = !collapsed.value;
    openFlyout.value = null;
    try {
        window.localStorage.setItem('34p:menu-dar', collapsed.value ? '1' : '0');
    } catch {
        /* Gizli pencere: tercih yalnız bu sayfada geçerli. */
    }
}

function toggleFlyout(key) {
    openFlyout.value = openFlyout.value === key ? null : key;
}

function groupActive(group) {
    return visibleItems(group).some((i) => i.href && isActive(i.href));
}

function onDocumentClick(event) {
    if (openFlyout.value && rail.value && !rail.value.contains(event.target)) {
        openFlyout.value = null;
    }
}

watch(currentPath, () => {
    openFlyout.value = null;
});

onMounted(() => document.addEventListener('click', onDocumentClick));
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick));

function isActive(href) {
    return href === '/panel' ? currentPath.value === '/panel' : currentPath.value.startsWith(href);
}

function logout() {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-screen bg-stone-50">
        <!--
            İçeriğe atlama bağlantısı. Olmasaydı klavye kullanıcısı HER
            sayfa yüklemesinde on üç gezinme bağlantısını tek tek geçmek
            zorunda kalırdı.
        -->
        <a
            href="#main"
            class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-60 focus:rounded focus:bg-stone-900 focus:px-3 focus:py-2 focus:text-sm focus:text-white"
        >
            {{ t('İçeriğe geç') }}
        </a>

        <!--
            Dar ekranda çekmecenin arkasını karartan örtü. Tıklanınca
            kapanır; `lg` ve üstünde sidebar sabit olduğu için hiç yoktur.
        -->
        <div
            v-if="mobileMenuOpen"
            class="fixed inset-0 z-40 bg-stone-900/40 lg:hidden"
            aria-hidden="true"
            @click="mobileMenuOpen = false"
        />

        <!--
            SIDEBAR TEK KEZ RENDER EDİLİR — masaüstünde sabit, dar ekranda
            çekmece. İki ayrı liste yazılsaydı on bir öğe iki yerde yaşar
            ve zamanla ayrışırdı.
        -->
        <aside
            id="panel-sidebar"
            class="fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r border-stone-200 bg-white transition-transform duration-200 ease-out"
            :class="[mobileMenuOpen ? 'translate-x-0' : '-translate-x-full', collapsed ? 'lg:hidden' : 'lg:z-40 lg:translate-x-0']"
        >
            <div class="flex items-start justify-between gap-2 border-b border-stone-200 px-5 py-4">
                <div class="min-w-0">
                    <p>
                        <BrandMark size="md" />
                    </p>
                    <select
                        v-if="memberships.length > 1"
                        :value="page.props.tenant?.id"
                        :aria-label="t('Firma')"
                        class="mt-1 w-full truncate rounded-[14px] border border-stone-200 bg-white px-1.5 py-0.5 text-xs font-medium text-stone-600"
                        @change="switchTenant"
                    >
                        <option v-for="m in memberships" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                    <p v-else class="mt-0.5 truncate text-xs font-medium text-stone-500">
                        {{ tenantName }}
                    </p>
                </div>

                <button
                    type="button"
                    class="-mr-1 hidden shrink-0 rounded-lg p-1.5 text-stone-500 transition hover:bg-stone-100 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring lg:block"
                    :aria-label="t('Menüyü daralt')"
                    :title="t('Menüyü daralt')"
                    @click="toggleCollapsed"
                >
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z M9 3v18 M16 10l-2 2 2 2" />
                    </svg>
                </button>

                <!--
                    Çekmeceyi kapatan düğme — yalnızca dar ekranda. Örtüye
                    dokunmak tek yol olsaydı klavye kullanıcısı çekmeceyi
                    kapatamazdı.
                -->
                <button
                    type="button"
                    class="-mr-1 shrink-0 rounded p-1 text-stone-500 transition hover:bg-stone-100 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring lg:hidden"
                    :aria-label="t('Menüyü kapat')"
                    @click="mobileMenuOpen = false"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                        <path d="M5 5l10 10M15 5L5 15" stroke-linecap="round" />
                    </svg>
                </button>
            </div>

            <nav class="flex-1 overflow-y-auto px-3 py-3" :aria-label="t('Ana menü')">
                <div v-for="(group, groupIndex) in navGroups.filter((g) => g.items.some(allowed))" :key="group.heading ?? 'ana'">
                    <button
                        v-if="group.collapsible"
                        type="button"
                        class="mt-5 flex w-full items-center justify-between px-2.5 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-stone-600 transition hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                        :aria-expanded="advancedOpen"
                        @click="advancedOpen = !advancedOpen"
                    >
                        {{ t(group.heading) }}
                        <span class="transition" :class="advancedOpen ? 'rotate-90' : ''" aria-hidden="true">›</span>
                    </button>
                    <p
                        v-else-if="group.heading"
                        class="px-2.5 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-stone-600"
                        :class="groupIndex === 0 ? 'pt-2' : 'mt-5'"
                    >
                        {{ t(group.heading) }}
                    </p>

                    <ul v-show="!group.collapsible || advancedOpen" class="space-y-0.5">
                        <li v-for="item in group.items.filter((i) => (!i.feature || page.props.features?.[i.feature]) && allowed(i))" :key="item.href ?? item.label">
                            <span
                                v-if="item.soon"
                                class="flex items-center justify-between rounded px-3 py-2 text-sm text-stone-400"
                                aria-disabled="true"
                            >
                                {{ t(item.label) }}
                                <span class="rounded-full border border-stone-200 px-2 py-0.5 text-[11px] text-stone-500">{{ t('Yakında') }}</span>
                            </span>
                            <!--
                                AKTİF İŞARET 3px'LİK SOL ÇUBUKTUR, DOLGU
                                DEĞİL. Marka turuncusu dolgu olarak
                                kullanılsaydı ~200×36px'lik turuncu bir
                                yüzey olur ve panelde ZATEN uyarı rengi
                                olan amber ile karışırdı (bekleyen
                                rozetler, eşleşmemiş SKU satırları,
                                onboarding şeridi). 3px'lik bir çubuk
                                KONUM işaretidir, durum tonu değil.

                                Üç sinyal var ve yalnızca biri renkli:
                                çubuk (konum) · `font-medium` (ağırlık) ·
                                `bg-stone-100` (zemin). Renk körlüğünde
                                turuncu sarımsıya kayar; diğer iki sinyal
                                renksiz de okunur.
                            -->
                            <Link
                                v-else
                                :href="item.href"
                                :aria-current="isActive(item.href) ? 'page' : undefined"
                                class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                :class="isActive(item.href)
                                    ? 'bg-stone-100 font-semibold text-stone-900'
                                    : 'text-stone-700 hover:bg-stone-100 hover:text-stone-900'"
                            >
                                <svg v-if="item.icon" class="h-[18px] w-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path :d="item.icon" />
                                </svg>
                                <span class="min-w-0 flex-1 truncate">{{ t(item.label) }}</span>
                                <span
                                    v-if="badgeCount(item) > 0"
                                    class="shrink-0 rounded-full px-2 py-px text-xs font-semibold tabular-nums"
                                    :class="item.badge === 'brand' ? 'bg-brand-100 text-brand-700' : 'bg-stone-100 text-stone-700'"
                                >
                                    {{ badgeCount(item) > 99 ? '99+' : badgeCount(item) }}
                                    <span class="sr-only">{{ t('bekleyen') }}</span>
                                </span>
                            </Link>
                        </li>
                    </ul>
                </div>
            </nav>

            <!-- Hesap öğeleri ve çıkış — gezinme listesinin DIŞINDA. -->
            <div class="border-t border-stone-200 px-3 py-3">
                <ul>
                    <li v-for="item in accountNav" :key="item.href">
                        <Link
                            :href="item.href"
                            :aria-current="isActive(item.href) ? 'page' : undefined"
                            class="flex items-center rounded-lg px-2.5 py-2 text-sm transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                            :class="isActive(item.href)
                                ? 'bg-stone-100 font-semibold text-stone-900'
                                : 'text-stone-700 hover:bg-stone-100 hover:text-stone-900'"
                        >
                            {{ t(item.label) }}
                        </Link>
                    </li>
                </ul>

                <!--
                    DİL ANAHTARI — iki seçenek, ikisi de görünür. Açılır liste
                    olsaydı İngilizce bilmeyen satıcı "Language"i, Türkçe
                    bilmeyen inceleyici "Dil"i aramak zorunda kalırdı.
                -->
                <div v-if="page.props.localeSwitch" class="mt-1 flex items-center gap-1 px-3 py-1.5" role="group" :aria-label="t('Panel dili')">
                    <button
                        v-for="option in languages"
                        :key="option.code"
                        type="button"
                        class="rounded px-2 py-0.5 text-xs font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                        :class="locale() === option.code ? 'bg-stone-900 text-white' : 'text-stone-500 hover:bg-stone-100 hover:text-stone-900'"
                        :aria-pressed="locale() === option.code"
                        :lang="option.code"
                        @click="locale() !== option.code && switchLocale(option.code)"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <!--
                    Çıkış gezinme listesine KONMAZ: sık tıklanan on bir
                    hedefin arasında duran bir oturum kapatma düğmesi
                    yanlış tıklamayı davet eder. Sidebar'ın en sessiz
                    öğesidir.
                -->
                <button
                    type="button"
                    class="mt-1 w-full rounded px-3 py-2 text-left text-sm text-stone-500 transition hover:bg-stone-100 hover:text-stone-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    @click="logout"
                >
                    {{ t('Çıkış') }}
                </button>
            </div>
        </aside>


        <!--
            MASAÜSTÜ İKON RAYI — 60px, koyu. Günlük ekranlar tek tık; gruplar
            açılır panel. Etiket fareyle/klavyeyle odakta görünür; ikonun
            yanında her zaman `aria-label` vardır (ekran okuyucu etiketi okur).
        -->
        <div v-if="collapsed" ref="rail" class="hidden lg:block">
            <nav
                class="fixed inset-y-0 left-0 z-40 flex w-[60px] flex-col items-center gap-1 border-r border-stone-200 bg-white py-3"
                :aria-label="t('Ana menü')"
            >
                <Link
                    href="/panel"
                    class="mb-3 flex size-9 items-center justify-center rounded-[10px] bg-brand-600 text-sm font-extrabold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :aria-label="t('Ana sayfa')"
                >34</Link>

                <Link
                    v-for="item in visibleItems(dailyGroup)"
                    :key="item.href"
                    :href="item.href"
                    :aria-label="t(item.label)"
                    :aria-current="isActive(item.href) ? 'page' : undefined"
                    class="group relative flex size-11 items-center justify-center rounded-[10px] transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :class="isActive(item.href) ? 'bg-stone-100 text-stone-900' : 'text-stone-500 hover:bg-stone-100 hover:text-stone-900'"
                >
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path :d="item.icon" />
                    </svg>
                    <span
                        v-if="badgeCount(item) > 0"
                        class="absolute -right-0.5 -top-0.5 min-w-[18px] rounded-full px-1 text-center text-[10px] font-bold leading-[18px] tabular-nums"
                        :class="item.badge === 'brand' ? 'bg-brand-600 text-white' : 'bg-stone-600 text-white'"
                        aria-hidden="true"
                    >{{ badgeCount(item) > 99 ? '99+' : badgeCount(item) }}</span>
                    <span class="pointer-events-none absolute left-full z-50 ml-3 hidden whitespace-nowrap rounded-md bg-stone-900 px-2 py-1 text-xs font-medium text-white group-hover:block group-focus-visible:block" aria-hidden="true">{{ t(item.label) }}</span>
                </Link>

                <span class="my-2 h-px w-8 bg-stone-200" aria-hidden="true" />

                <button
                    v-for="group in flyoutGroups"
                    :key="group.heading"
                    type="button"
                    :aria-label="t(group.heading)"
                    :aria-expanded="openFlyout === group.heading"
                    aria-controls="panel-flyout"
                    class="group relative flex size-11 items-center justify-center rounded-[10px] transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :class="openFlyout === group.heading || groupActive(group) ? 'bg-stone-100 text-stone-900' : 'text-stone-500 hover:bg-stone-100 hover:text-stone-900'"
                    @click="toggleFlyout(group.heading)"
                >
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path :d="group.icon" />
                    </svg>
                    <span v-if="openFlyout !== group.heading" class="pointer-events-none absolute left-full z-50 ml-3 hidden whitespace-nowrap rounded-md bg-stone-900 px-2 py-1 text-xs font-medium text-white group-hover:block group-focus-visible:block" aria-hidden="true">{{ t(group.heading) }}</span>
                </button>

                <span class="flex-1" />

                <button
                    type="button"
                    :aria-label="t('Menüyü genişlet')"
                    :title="t('Menüyü genişlet')"
                    class="flex size-11 items-center justify-center rounded-[10px] text-stone-500 transition hover:bg-stone-100 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    @click="toggleCollapsed"
                >
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z M9 3v18 M14 10l2 2-2 2" />
                    </svg>
                </button>

                <button
                    type="button"
                    :aria-label="t('Hesap')"
                    :aria-expanded="openFlyout === 'account'"
                    aria-controls="panel-flyout"
                    class="group relative flex size-11 items-center justify-center rounded-[10px] transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :class="openFlyout === 'account' || accountNav.some((i) => isActive(i.href)) ? 'bg-stone-100 text-stone-900' : 'text-stone-500 hover:bg-stone-100 hover:text-stone-900'"
                    @click="toggleFlyout('account')"
                >
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path :d="ICONS.account" />
                    </svg>
                </button>
            </nav>

            <!-- Açılır panel: grubun ekranları ya da hesap öğeleri. -->
            <div
                v-if="openFlyout"
                id="panel-flyout"
                class="fixed inset-y-0 left-[60px] z-40 flex w-64 flex-col border-r border-stone-200 bg-white shadow-[8px_0_24px_-12px_rgba(28,25,23,0.12)]"
            >
                <template v-for="group in flyoutGroups" :key="group.heading">
                    <div v-if="openFlyout === group.heading" class="flex-1 overflow-y-auto px-3 py-4">
                        <p class="px-2.5 pb-2 text-[11px] font-semibold uppercase tracking-wider text-stone-600">{{ t(group.heading) }}</p>
                        <ul class="space-y-0.5">
                            <li v-for="item in visibleItems(group)" :key="item.href">
                                <Link
                                    :href="item.href"
                                    :aria-current="isActive(item.href) ? 'page' : undefined"
                                    class="flex items-center rounded-lg px-2.5 py-2 text-sm transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    :class="isActive(item.href) ? 'bg-stone-100 font-semibold text-stone-900' : 'text-stone-700 hover:bg-stone-100 hover:text-stone-900'"
                                >
                                    {{ t(item.label) }}
                                </Link>
                            </li>
                        </ul>
                    </div>
                </template>

                <div v-if="openFlyout === 'account'" class="flex flex-1 flex-col px-3 py-4">
                    <div class="px-2.5 pb-3">
                        <BrandMark size="md" />
                        <select
                            v-if="memberships.length > 1"
                            :value="page.props.tenant?.id"
                            :aria-label="t('Firma')"
                            class="mt-1 w-full truncate rounded-[14px] border border-stone-200 bg-white px-1.5 py-0.5 text-xs font-medium text-stone-600"
                            @change="switchTenant"
                        >
                            <option v-for="m in memberships" :key="m.id" :value="m.id">{{ m.name }}</option>
                        </select>
                        <p v-else class="mt-0.5 truncate text-xs font-medium text-stone-500">{{ tenantName }}</p>
                    </div>
                    <ul class="space-y-0.5 border-t border-stone-200 pt-2">
                        <li v-for="item in accountNav" :key="item.href">
                            <Link
                                :href="item.href"
                                :aria-current="isActive(item.href) ? 'page' : undefined"
                                class="flex items-center rounded-lg px-2.5 py-2 text-sm transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                :class="isActive(item.href) ? 'bg-stone-100 font-semibold text-stone-900' : 'text-stone-700 hover:bg-stone-100 hover:text-stone-900'"
                            >
                                {{ t(item.label) }}
                            </Link>
                        </li>
                    </ul>
                    <div v-if="page.props.localeSwitch" class="mt-2 flex items-center gap-1 px-2.5 py-1.5" role="group" :aria-label="t('Panel dili')">
                        <button
                            v-for="option in languages"
                            :key="option.code"
                            type="button"
                            class="rounded px-2 py-0.5 text-xs font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                            :class="locale() === option.code ? 'bg-stone-900 text-white' : 'text-stone-500 hover:bg-stone-100 hover:text-stone-900'"
                            :aria-pressed="locale() === option.code"
                            :lang="option.code"
                            @click="locale() !== option.code && switchLocale(option.code)"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                    <span class="flex-1" />
                    <button
                        type="button"
                        class="w-full rounded px-2.5 py-2 text-left text-sm text-stone-500 transition hover:bg-stone-100 hover:text-stone-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                        @click="logout"
                    >
                        {{ t('Çıkış') }}
                    </button>
                </div>
            </div>
        </div>

        <div :class="collapsed ? 'lg:pl-[60px]' : 'lg:pl-64'">
            <!-- Dar ekranda çekmeceyi açan başlık. `lg` ve üstünde YOKTUR. -->
            <header
                class="sticky top-0 z-30 flex items-center gap-3 border-b border-stone-200 bg-white px-4 py-3 lg:hidden"
            >
                <button
                    type="button"
                    class="rounded-[10px] border border-stone-300 p-2 text-stone-700 transition hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    aria-controls="panel-sidebar"
                    :aria-expanded="mobileMenuOpen"
                    :aria-label="t('Menüyü aç')"
                    @click="mobileMenuOpen = true"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                        <path d="M3 5h14M3 10h14M3 15h14" stroke-linecap="round" />
                    </svg>
                </button>

                <div class="min-w-0">
                    <p>
                        <BrandMark size="sm" />
                    </p>
                    <p class="truncate text-xs text-stone-500">{{ tenantName }}</p>
                </div>
            </header>

            <!--
                Onboarding şeridi — dört adım bitince KAYBOLUR.
                Kapatma butonu yoktur: ilerleme veriden türer ve saklanan bir
                tercih ikinci bir gerçek kaynağı olurdu.

                SIDEBAR'A TAŞINMAZ: 256px'lik bir rayda dört adımın açıklama
                metinleri kırpılırdı ve kalıcı bir yan panel öğesi "krom"
                sayılıp GÖRMEZDEN gelinirdi. Şerit içerik sütununun en
                üstünde, okuma akışının ilk yatay taramasında durur.
            -->
            <section
                v-if="showOnboarding"
                class="border-b border-amber-200 bg-amber-50"
                :aria-label="t('Kurulum adımları')"
            >
                <div class="mx-auto px-4 sm:px-6" :class="[onboardingCollapsed ? 'py-3' : 'py-5', props.wide ? 'max-w-none lg:px-6' : 'max-w-6xl lg:px-10']">
                    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <h2 class="text-sm font-semibold text-amber-900">
                            {{ t('Kurulumu tamamla') }}
                        </h2>
                        <div class="flex items-center gap-3">
                            <p class="text-sm tabular-nums text-amber-800">
                                {{ t(':done/:total adım', { done: doneCount, total: steps.length }) }}
                            </p>
                            <button
                                type="button"
                                class="rounded text-sm font-medium text-amber-900 underline underline-offset-2 hover:text-amber-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-700"
                                :aria-expanded="onboardingCollapsed ? 'false' : 'true'"
                                @click="toggleOnboarding"
                            >
                                {{ onboardingCollapsed ? t('Adımları göster') : t('Şimdilik gizle') }}
                            </button>
                        </div>
                    </div>

                    <!-- İlerleme çubuğu: katlıyken de görünür, kurulum unutulmaz. -->
                    <div
                        class="mt-3 h-1.5 overflow-hidden rounded-full bg-amber-200"
                        role="progressbar"
                        :aria-valuenow="doneCount"
                        aria-valuemin="0"
                        :aria-valuemax="steps.length"
                        :aria-label="t('Kurulum ilerlemesi')"
                    >
                        <div class="h-full rounded-full bg-amber-600 transition-[width]" :style="{ width: `${(doneCount / steps.length) * 100}%` }" />
                    </div>

                    <template v-if="!onboardingCollapsed">
                        <ol class="mt-4 grid gap-px overflow-hidden rounded-[14px] border border-amber-200 bg-amber-200 sm:grid-cols-3 lg:grid-cols-5">
                            <li
                                v-for="(step, index) in steps"
                                :key="step.key"
                                class="bg-white p-3"
                                :class="step.isNext ? 'ring-1 ring-inset ring-amber-500' : ''"
                            >
                                <div class="flex items-center gap-2">
                                    <span
                                        class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full font-mono text-[10px] tabular-nums"
                                        :class="step.isDone
                                            ? 'bg-emerald-600 text-white'
                                            : step.isNext
                                                ? 'bg-amber-500 text-white'
                                                : 'bg-stone-200 text-stone-600'"
                                    >
                                        <span v-if="step.isDone" aria-hidden="true">✓</span>
                                        <span v-else>{{ index + 1 }}</span>
                                    </span>

                                    <p
                                        class="text-sm font-medium"
                                        :class="step.isDone ? 'text-stone-500' : 'text-stone-900'"
                                    >
                                        {{ t(step.label) }}
                                        <span v-if="step.isOptional && !step.isDone" class="font-normal text-stone-500">· {{ t('isteğe bağlı') }}</span>
                                    </p>
                                </div>

                                <p class="mt-1.5 text-xs leading-relaxed text-stone-600">
                                    {{ t(step.isDone ? step.done : step.todo) }}
                                </p>

                                <!-- İsteğe bağlı adımın kendi bağlantısı: sıradaki düğme ona hiç gelmez. -->
                                <Link
                                    v-if="step.isOptional && !step.isDone"
                                    :href="step.href"
                                    class="mt-2 inline-block text-xs font-medium text-amber-800 underline underline-offset-2 hover:text-amber-900"
                                >
                                    {{ t(step.action) }}
                                </Link>
                            </li>
                        </ol>

                        <!--
                            Tek çağrı düğmesi: SIRADAKİ zorunlu adım. Beş düğme
                            birden göstermek kullanıcıya hangisinden başlayacağını
                            sordurur; onboarding'in işi tam olarak bunu söylemektir.
                        -->
                        <div v-if="nextStep?.href" class="mt-4">
                            <Link
                                :href="nextStep.href"
                                class="inline-block rounded-[10px] bg-amber-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-amber-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-700"
                            >
                                {{ t(nextStep.action) }} →
                            </Link>
                        </div>
                    </template>
                </div>
            </section>

            <!-- S12 · demo hesabı: veri örnektir, değişiklik kaydedilmez. -->
            <div v-if="page.props.demo" class="border-b border-sky-200 bg-sky-50 px-6 py-2.5 text-sm text-sky-900 lg:px-8" role="note">
                {{ t('Demo hesabı: ürünler, siparişler ve kanallar örnektir; hiçbir mağazaya bağlı değildir ve değişiklik kaydedilmez.') }}
                <a href="/register" class="ml-1 font-medium underline underline-offset-2 hover:text-sky-950">{{ t('Kendi verinle ücretsiz dene') }} →</a>
            </div>

            <!-- Alt menü yüksekliği kadar boşluk: son satır menünün altında kalmasın. -->
            <main
                id="main"
                tabindex="-1"
                class="mx-auto px-4 pb-28 pt-6 sm:px-6 lg:pb-12"
                :class="props.wide ? 'max-w-none lg:px-6 lg:pt-5' : 'max-w-6xl lg:px-10 lg:pt-8'"
            >
                <slot />
            </main>

            <!--
                TELEFON ALT MENÜSÜ — en sık dört ekran başparmak altında.
                Çekmece tek yol olsaydı siparişten stoğa geçmek iki dokunuş
                ve bir kaydırma isterdi. "Menü" çekmeceyi açar; seyrek
                ekranlar (Gelişmiş, Abonelik) orada kalır.
            -->
            <nav
                class="fixed inset-x-0 bottom-0 z-30 grid grid-cols-5 border-t border-stone-200 bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur lg:hidden"
                :aria-label="t('Hızlı menü')"
            >
                <Link
                    v-for="item in tabItems.filter(allowed)"
                    :key="item.href"
                    :href="item.href"
                    :aria-current="isActive(item.href) ? 'page' : undefined"
                    class="flex flex-col items-center gap-1 py-2 text-[11px] transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                    :class="isActive(item.href) ? 'font-semibold text-brand-700' : 'text-stone-500'"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                        <path :d="item.icon" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                    {{ t(item.label) }}
                </Link>
                <button
                    type="button"
                    class="flex flex-col items-center gap-1 py-2 text-[11px] text-stone-500 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                    aria-controls="panel-sidebar"
                    :aria-expanded="mobileMenuOpen"
                    @click="mobileMenuOpen = true"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                        <path d="M3 5h14M3 10h14M3 15h14" stroke-linecap="round" />
                    </svg>
                    {{ t('Menü') }}
                </button>
            </nav>
        </div>
    </div>
</template>
