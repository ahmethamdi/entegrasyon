/*
 * Panelin ortak biçimleri — para, kanal adı, sipariş durumu.
 *
 * Satıcının gördüğü her yerde AYNI dil konuşulsun diye tek dosya: "379.80
 * TRY" ile "379,80 ₺" farklı ekranlarda karışık görünseydi panel özensiz
 * dururdu.
 */

import { intlLocale, k } from './i18n';

const moneyFormatters = {};

/** "1098.00" + "TRY" → "1.098,00 ₺" (TR) / "₺1,098.00" (EN). Para birimi bilinmiyorsa kodu yazılır. */
export function money(value, currency = 'TRY') {
    if (value === null || value === undefined || value === '') return '—';
    const code = currency || 'TRY';
    try {
        const locale = intlLocale();
        moneyFormatters[`${locale}:${code}`] ??= new Intl.NumberFormat(locale, { style: 'currency', currency: code });
        return moneyFormatters[`${locale}:${code}`].format(Number(value));
    } catch {
        return `${value} ${code}`;
    }
}

/** "DE" → "Almanya" / "Germany". Tarayıcı tanımıyorsa kodun kendisi. */
export function countryName(code) {
    try {
        return new Intl.DisplayNames([intlLocale()], { type: 'region' }).of(code) ?? code;
    } catch {
        return code;
    }
}

const channelNames = {
    trendyol: 'Trendyol',
    hepsiburada: 'Hepsiburada',
    ikas: 'ikas',
    ticimax: 'Ticimax',
    prestashop: 'PrestaShop',
    wix: 'Wix',
    shopier: 'Shopier',
    ideasoft: 'IdeaSoft',
    tsoft: 'T-Soft',
    n11: 'N11',
    pazarama: 'Pazarama',
    idefix: 'İdefix',
    pttavm: 'PttAVM',
    temu: 'Temu',
    ciceksepeti: 'Çiçeksepeti',
    shopify: 'Shopify',
    woocommerce: 'WooCommerce',
    etsy: 'Etsy',
    ebay: 'eBay',
};

/** Kanal kodu → görünen ad ("woocommerce" → "WooCommerce"). */
/*
 * Firma kare ikonu — kanal, kargo, e-fatura/ERP. Dosyalar
 * `public/images/channels/icon/` altında (kaynaklar KAYNAKLAR.md'de).
 * Liste elle tutulur: tarayıcı olmayan dosyayı sormasın (404 yerine ikon yok).
 */
const brandIcons = {
    amazon: 'png', ciceksepeti: 'png', ebay: 'png', etsy: 'svg', hepsiburada: 'png', idefix: 'png',
    ideasoft: 'png', ikas: 'png', kaufland: 'svg', n11: 'png', otto: 'svg', pazarama: 'png', prestashop: 'svg', pttavm: 'png', shopier: 'png', shopify: 'svg', temu: 'png',
    trendyol: 'png', tsoft: 'png', woocommerce: 'svg', wix: 'png',
    yurtici: 'png', aras: 'png', hepsijet: 'png', mng: 'png', geliver: 'png',
    nilvera: 'png', uyumsoft: 'png', parasut: 'png', logo: 'png', mikro: 'png',
};

export function brandIcon(code) {
    const ext = brandIcons[code];
    return ext ? `/images/channels/icon/${code}.${ext}` : null;
}

export function channelName(code) {
    return channelNames[code] ?? code ?? '—';
}

/*
 * Sipariş durumu satıcının diliyle.
 *
 * Her kanal kendi kelimesini kullanır (Woo `processing`, Shopify `paid`,
 * Trendyol `Picking`); satıcı bunları ezberlemesin. Eşleme
 * `Order::awaitingShipment` izin listesiyle AYNIDIR — ana sayfadaki sayı
 * ile listedeki rozet aynı şeyi söylemeli. Tanınmayan durum olduğu gibi
 * yazılır: yanlış bir tercüme uydurmaktan iyidir.
 */
// 'open' = Hepsiburada'nın gönderime hazır paketi (adapter da awaiting_shipment'a eşler).
const awaiting = ['processing', 'paid', 'partially_paid', 'partial', 'created', 'picking', 'invoiced', 'open'];
const shipped = ['shipped', 'completed', 'fulfilled', 'intransit', 'atcollectionpoint'];
const delivered = ['delivered'];
const cancelled = ['cancelled', 'canceled', 'unpacked', 'voided', 'failed'];
const returned = ['refunded', 'returned', 'partially_refunded'];
const unpaid = ['pending', 'on-hold', 'authorized'];

/*
 * Kanonik durum (ADR-001) — sunucu adapter'dan eşler; rozet ÖNCE buna bakar.
 * Eşlenmemiş eski siparişte (state = null) aşağıdaki ham kelime eşlemesi
 * geçiş dönemi için kalır.
 */
const canonical = {
    awaiting_payment: { text: k('Ödeme bekleniyor'), tone: 'muted' },
    awaiting_shipment: { text: k('Kargo bekliyor'), tone: 'todo' },
    shipped: { text: k('Kargoda'), tone: 'done' },
    delivered: { text: k('Teslim edildi'), tone: 'done' },
    partially_returned: { text: k('Kısmi iade'), tone: 'muted' },
    cancelled: { text: k('İptal'), tone: 'muted' },
    returned: { text: k('İade'), tone: 'muted' },
    superseded: { text: k('Paket bölündü'), tone: 'muted' },
};

export function orderState(status, hasShipment = false, state = null) {
    if (state && canonical[state]) {
        // Kargo kaydı varsa "kargo bekliyor" gösterilmez — eski davranış.
        if (state === 'awaiting_shipment' && hasShipment) return canonical.shipped;

        return canonical[state];
    }

    const s = String(status ?? '').toLowerCase();

    if (cancelled.includes(s)) return { text: k('İptal'), tone: 'muted' };
    if (returned.includes(s)) return { text: k('İade'), tone: 'muted' };
    if (delivered.includes(s)) return { text: k('Teslim edildi'), tone: 'done' };
    if (shipped.includes(s) || hasShipment) return { text: k('Kargoda'), tone: 'done' };
    if (awaiting.includes(s)) return { text: k('Kargo bekliyor'), tone: 'todo' };
    if (unpaid.includes(s)) return { text: k('Ödeme bekleniyor'), tone: 'muted' };

    return { text: status ?? '—', tone: 'muted' };
}

export const toneClass = {
    todo: 'bg-amber-50 text-amber-900 border-amber-200',
    done: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    muted: 'bg-stone-50 text-stone-600 border-stone-200',
};
