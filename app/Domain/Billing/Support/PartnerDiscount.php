<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use App\Domain\Billing\Models\Plan;
use App\Domain\Identity\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Ortaklık indirimi — hesabı getiren platformun (`tenants.referral_partner`)
 * plan fiyatındaki yüzdesi. İlk ortak Peaksite: Peaksite'tan kurulan hesap
 * bütün ücretli planlarda `services.peaksite.discount_percent` (vars. %20)
 * daha az öder.
 *
 * TEK HESAP YERİ: Stripe'a giden tutar (`StripePaymentGateway::priceData`)
 * ve panelde gösterilen fiyat (`BillingController`) AYNI fonksiyondan
 * geçer; ikisi ayrı hesaplasaydı satıcı ekranda bir fiyat görür, kartından
 * başka bir tutar çekilirdi.
 *
 * İndirim Stripe kuponu DEĞİL, satır fiyatıdır (`price_data.unit_amount`):
 * gateway zaten her abonelikte satır içi fiyat kullanıyor; kupon ayrı bir
 * Stripe nesnesi ve plan değişikliğinde ayrıca taşınması gereken bir durum
 * olurdu.
 */
final class PartnerDiscount
{
    /** Yanlış ayarla bedava plan dağıtılmasın: üst sınır. */
    private const MAX_PERCENT = 90;

    /** Ortağın yüzdesi; tanımsız ortak ya da ayar → 0. */
    public static function percentFor(?string $partner): int
    {
        if ($partner === null || preg_match('/^[a-z0-9_-]+$/', $partner) !== 1) {
            return 0;
        }

        $percent = config("services.{$partner}.discount_percent");

        return is_numeric($percent) ? max(0, min(self::MAX_PERCENT, (int) $percent)) : 0;
    }

    public static function percentForTenant(?string $tenantId): int
    {
        // Kimlik UUID değilse sorgu atılmaz: PostgreSQL uuid kolonunda
        // geçersiz metin sorguyu HATAYLA keser (ödeme akışı çökerdi).
        if ($tenantId === null || ! Str::isUuid($tenantId)) {
            return 0;
        }

        $partner = Tenant::query()->whereKey($tenantId)->value('referral_partner');

        return self::percentFor(is_string($partner) ? $partner : null);
    }

    /** Kuruş cinsinden indirimli tutar — yuvarlama tek yerde. */
    public static function applyToMinor(int $minor, int $percent): int
    {
        if ($percent <= 0 || $minor <= 0) {
            return $minor;
        }

        return (int) round($minor * (100 - $percent) / 100);
    }

    /** Planın indirimli aylık fiyatı, kuruş. */
    public static function minorPrice(Plan $plan, int $percent): int
    {
        return self::applyToMinor($plan->priceInMinorUnits(), $percent);
    }

    /** Panelde gösterilecek indirimli fiyat — `price_monthly` gibi "500.00" biçiminde. */
    public static function displayPrice(Plan $plan, int $percent): string
    {
        return number_format(self::minorPrice($plan, $percent) / 100, 2, '.', '');
    }
}
