<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Trendyol;

/**
 * Trendyol ülke mağazaları — `storeFrontCode` başlığının değerleri.
 *
 * Kaynak: developers.trendyol.com/v3.0/docs/5-regions-and-store-front-codes.
 *
 * ⚠️ PARA BİRİMİ: belge "fiyatı mağazanın yerel para biriminde gönderin"
 * der; SAR, AED ve RON'u adıyla yazar. DE/GR/SK (EUR), CZ (CZK) ve KW (KWD)
 * bu kuraldan türetildi, gerçek hesapta doğrulanacak.
 *
 * BULGARİSTAN (BG) YOK: belgede kodu var ama para birimi yazmıyor ve ülke
 * avroya geçiş döneminde. Birim bilinmeden açılsaydı fiyat koruması
 * (`Listing::currencyMismatch`) denetim yapmaz, TL rakamı leva/avro diye
 * giderdi.
 */
enum TrendyolStorefront: string
{
    case SA = 'SA';
    case AE = 'AE';
    case KW = 'KW';
    case RO = 'RO';
    case DE = 'DE';
    case GR = 'GR';
    case SK = 'SK';
    case CZ = 'CZ';

    /** Form kuralı; sınıf sabitinde `cases()` çağrılamaz (test eşitler). */
    public const RULE = 'in:SA,AE,KW,RO,DE,GR,SK,CZ';

    public function currency(): string
    {
        return match ($this) {
            self::SA => 'SAR',
            self::AE => 'AED',
            self::KW => 'KWD',
            self::RO => 'RON',
            self::DE, self::GR, self::SK => 'EUR',
            self::CZ => 'CZK',
        };
    }
}
