/**
 * Hesaplama araçları (/araclar). Site betiğinden ayrı dosyadır, yalnız araç
 * sayfasında yüklenir. Ağ isteği ve saklama YOK: rakamlar sayfada kalır.
 */
const tl = new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY' });
const yuzde = new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 1 });

/** "1.299,90" → 1299.9 · "1.299" → 1299 · "12.5" → 12.5 · boş/bozuk → null */
export function sayi(metin) {
    let s = String(metin ?? '').replace(/[\s₺%]|TL/gi, '');
    if (s === '') return null;
    if (s.includes(',')) s = s.replaceAll('.', '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replaceAll('.', '');
    return /^\d+(\.\d+)?$/.test(s) ? Number(s) : null;
}

/** KDV dahil fiyatın ne kadarı KDV hariç komisyona gider. */
const komisyonPayi = (g) => (g.komisyon / 100) / (g.komisyonKdv === 'dahil' ? 1 + g.hizmetKdv / 100 : 1);

export function karHesapla(g) {
    const net = g.satis / (1 + g.kdv / 100);
    const komisyon = g.satis * komisyonPayi(g);
    const gider = g.maliyet + g.kargo + g.diger;
    return { net, komisyon, gider, kar: net - komisyon - gider };
}

/** Hedefi tutturan en düşük fiyat; hiçbir fiyat yetmiyorsa null. */
export function fiyatHesapla(g, hedefTur, hedef) {
    const kdvsiz = 1 / (1 + g.kdv / 100);
    const pay = kdvsiz - komisyonPayi(g) - (hedefTur === 'satis' ? (hedef / 100) * kdvsiz : 0);
    const ek = hedefTur === 'tutar' ? hedef : hedefTur === 'maliyet' ? (g.maliyet * hedef) / 100 : 0;
    if (pay <= 1e-9) return null;
    // 1e-6: 400,00000001 gibi kayan nokta artığı bir kuruş eklemesin.
    return Math.ceil(((g.maliyet + g.kargo + g.diger + ek) / pay) * 100 - 1e-6) / 100;
}

/** Bir üst ,90 (400 → 400,90 · 412,95 → 413,90). */
export const doksan = (f) => (Math.ceil(f - 0.9 - 1e-9) * 100 + 90) / 100;

/** GTIN kontrol rakamı: sağdan başlayarak 3,1,3,1… (8, 12, 13, 14 hanede aynı). */
export function kontrolRakami(govde) {
    const toplam = [...govde].reverse().reduce((t, r, i) => t + Number(r) * (i % 2 === 0 ? 3 : 1), 0);
    return (10 - (toplam % 10)) % 10;
}

/** @returns {{kod: string, durum: 'ok'|'eksik'|'hata', aciklama: string}} */
export function barkodDenetle(ham) {
    const kod = ham.replace(/[\s\u00a0-]/g, '');
    const hata = (aciklama) => ({ kod: ham.trim(), durum: 'hata', aciklama });
    if (/e\+?\d+$/i.test(kod) || /[.,]/.test(kod)) return hata('Excel sayıya çevirmiş. Hücreyi metin yapıp kodu yeniden al.');
    if (!/^\d+$/.test(kod)) return hata('Rakam dışında karakter var.');
    const adlar = { 8: 'EAN-8', 12: 'UPC-A', 13: 'EAN-13', 14: 'GTIN-14' };
    const ad = adlar[kod.length];
    const beklenen = ad ? kontrolRakami(kod.slice(0, -1)) : null;
    if (kod.length === 12) {
        const tam = kod + kontrolRakami(kod);
        return String(beklenen) === kod[11]
            ? { kod, durum: 'ok', aciklama: `Geçerli UPC-A, EAN-13 yazımı 0${kod}. Kod eksik bir EAN-13 ise tam hâli ${tam}.` }
            : { kod, durum: 'eksik', aciklama: `Kontrol rakamı eksik görünüyor. EAN-13 hâli ${tam}.` };
    }
    if (!ad) return hata(`${kod.length} hane. Barkod 8, 12, 13 ya da 14 hane olur.`);
    return String(beklenen) === kod.at(-1)
        ? { kod, durum: 'ok', aciklama: `Geçerli ${ad}.` }
        : hata(`Son rakam ${kod.at(-1)}, hesaba göre ${beklenen} olmalı.`);
}

function kur(kok) {
    const yaz = (ad, deger) => { const el = kok.querySelector(`[data-sonuc="${ad}"]`); if (el) el.textContent = deger; };
    const deger = (ad) => kok.querySelector(`[name="${ad}"]`)?.value ?? '';
    const temizle = (not) => {
        kok.querySelectorAll('[data-sonuc]').forEach((el) => { el.textContent = '–'; });
        yaz('not', not);
        kok.querySelector('.arac__sonuc').dataset.durum = '';
    };
    const sonuc = kok.querySelector('.arac__sonuc');

    /** Zorunlu alan boşsa null; isteğe bağlı gider boşsa 0. Bozuk yazım hesaba girmez. */
    const giderler = () => {
        const bozuk = [...kok.querySelectorAll('input')].filter((i) => i.value.trim() !== '' && sayi(i.value) === null);
        kok.querySelectorAll('input').forEach((i) => i.setAttribute('aria-invalid', String(bozuk.includes(i))));
        if (bozuk.length) return 'İşaretli alana yalnız sayı yaz, örneğin 1.299,90.';
        const g = { maliyet: sayi(deger('maliyet')), komisyon: sayi(deger('komisyon')), komisyonKdv: deger('komisyonKdv'), kdv: Number(deger('kdv')), hizmetKdv: sayi(deger('hizmetKdv')) ?? 0, kargo: sayi(deger('kargo')) ?? 0, diger: sayi(deger('diger')) ?? 0 };
        return g.maliyet === null || g.komisyon === null ? null : g;
    };

    const hesapla = {
        kar() {
            const g = giderler();
            const satis = sayi(deger('satis'));
            if (typeof g === 'string') return temizle(g);
            if (!g || !satis) return temizle('Satış fiyatı, maliyet ve komisyon oranını gir.');
            const s = karHesapla({ ...g, satis });
            yaz('kar', tl.format(s.kar));
            yaz('net', tl.format(s.net));
            yaz('komisyon', tl.format(-s.komisyon));
            yaz('gider', tl.format(-s.gider));
            yaz('marj', `%${yuzde.format((s.kar / s.net) * 100)}`);
            yaz('getiri', g.maliyet > 0 ? `%${yuzde.format((s.kar / g.maliyet) * 100)}` : '–');
            yaz('not', s.kar < 0 ? 'Bu fiyattan her satış zarar yazıyor.' : 'Gelir vergisi ve aylık giderler hariç.');
            sonuc.dataset.durum = s.kar < 0 ? 'zarar' : 'kar';
        },
        fiyat() {
            const g = giderler();
            const hedef = sayi(deger('hedef'));
            if (typeof g === 'string') return temizle(g);
            if (!g || hedef === null) return temizle('Maliyet, komisyon oranı ve kâr hedefini gir.');
            const fiyat = fiyatHesapla(g, deger('hedefTur'), hedef);
            if (fiyat === null) return temizle('Bu hedefe hiçbir fiyatla ulaşılamaz. Hedefi düşür ya da tutar olarak gir.');
            yaz('fiyat', tl.format(fiyat));
            yaz('yuvarlak', tl.format(doksan(fiyat)));
            yaz('kar', tl.format(karHesapla({ ...g, satis: fiyat }).kar));
            yaz('basabas', tl.format(fiyatHesapla(g, 'tutar', 0)));
            yaz('not', 'Başabaş fiyatının altındaki satış zarar yazar.');
            sonuc.dataset.durum = 'kar';
        },
        barkod() {
            const satirlar = deger('kodlar').split(/\r?\n/).filter((s) => s.trim() !== '');
            const liste = kok.querySelector('.arac__liste');
            liste.hidden = satirlar.length === 0;
            if (!satirlar.length) return temizle('Kodları yapıştırınca sonuç burada görünür.');
            const sonuclar = satirlar.slice(0, 1000).map(barkodDenetle);
            const gecerli = sonuclar.filter((s) => s.durum === 'ok').length;
            const tekrar = sonuclar.length - new Set(sonuclar.map((s) => s.kod)).size;
            liste.querySelector('tbody').replaceChildren(...sonuclar.map((s) => {
                const tr = document.createElement('tr');
                tr.dataset.durum = s.durum;
                for (const metin of [s.kod, { ok: 'Geçerli', eksik: 'Eksik', hata: 'Hatalı' }[s.durum], s.aciklama]) {
                    tr.append(Object.assign(document.createElement('td'), { textContent: metin }));
                }
                return tr;
            }));
            yaz('ozet', `${gecerli} / ${sonuclar.length} geçerli`);
            yaz('not', [tekrar ? `${tekrar} kod birden çok kez yazılmış.` : '', satirlar.length > 1000 ? 'İlk 1.000 satır denetlendi.' : ''].join(' ').trim() || 'Denetim biçim içindir, kodun kime ait olduğunu göstermez.');
            sonuc.dataset.durum = gecerli === sonuclar.length ? 'kar' : 'zarar';
        },
    }[kok.dataset.arac];

    kok.addEventListener('input', hesapla);
    hesapla(); // tarayıcı geri tuşunda alanları dolu getirebilir
}

if (typeof document !== 'undefined') document.querySelectorAll('[data-arac]').forEach(kur);
