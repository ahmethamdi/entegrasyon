<?php

declare(strict_types=1);

namespace App\Domain\Shipping\Providers\Geliver;

/**
 * Geliver servis kodları (docs.geliver.io · provider_service_codes, 2 Oca 2027).
 *
 * Kapıda ödeme servisi listede YOK: gönderi isteği tahsilat tutarı
 * taşımıyor; seçilebilseydi müşteriden para alınmadan teslim edilirdi.
 */
final class GeliverServices
{
    /** Yalnız test gönderisinde kullanılan servis. */
    public const TEST = 'GELIVER_STANDART';

    /** servis kodu → paketi GERÇEKTEN taşıyan firma (kanala bu ad bildirilir) */
    public const ALL = [
        'SURAT_STANDART' => 'Sürat Kargo',
        'YURTICI_STANDART' => 'Yurtiçi Kargo',
        'ARAS_STANDART' => 'Aras Kargo',
        'PTT_STANDART' => 'PTT Kargo',
        'DHL_STANDART' => 'DHL eCommerce',
        'HEPSIJET_STANDART' => 'HepsiJet',
        'KOLAYGELSIN_STANDART' => 'Kolay Gelsin',
        'PAKETTAXI_STANDART' => 'Paket Taxi',
    ];

    public static function carrierName(?string $serviceCode): ?string
    {
        return self::ALL[(string) $serviceCode] ?? null;
    }
}
