<?php

declare(strict_types=1);

namespace App\Domain\Orders\Enums;

/**
 * Yurt dışı siparişin türü — kanaldan bağımsız.
 *
 * Adapter kendi alanlarından eşler; çekirdek yalnız "bu siparişe yurt içi
 * faturası kesilmez" bilgisini okur ve kanal adı sormaz.
 *
 * FATURA KESİLMEZ: taslağımız KDV istisna kodu ve ihracat senaryosu
 * taşımaz. Yurt içi faturası gibi kesilseydi KDV'li, yanlış alıcılı resmî
 * bir belge çıkardı; iptali ayrı bir süreçtir.
 */
enum ExportType: string
{
    /** Satıcı adına ihracat (ETGB); fatura yurt dışındaki müşteriye. */
    case MICRO_EXPORT = 'micro_export';

    /** Kanalın aracı şirketi alıp ihraç eder; fatura o şirkete. */
    case CHANNEL_INTERMEDIARY = 'channel_intermediary';

    /** Kanalın ihracat ortaklığı; fatura, kanalın verdiği şirkete. */
    case EXPORT_PARTNER = 'export_partner';

    /** Bağlantı başka bir ülkenin mağazasıdır; o ülkenin faturası gerekir. */
    case FOREIGN_STOREFRONT = 'foreign_storefront';

    public function label(): string
    {
        return match ($this) {
            self::MICRO_EXPORT => __('Mikro ihracat'),
            self::CHANNEL_INTERMEDIARY => __('Yurt dışı aracılığı'),
            self::EXPORT_PARTNER => __('İhracat ortaklığı'),
            self::FOREIGN_STOREFRONT => __('Yurt dışı mağaza'),
        };
    }

    /** Satıcıya ne yapacağını söyleyen fatura uyarısı. */
    public function invoiceNotice(): string
    {
        return match ($this) {
            self::MICRO_EXPORT => __('Mikro ihracat faturası KDV istisnalı (%0, istisna kodu 301) kesilir. 34Pazar bu faturayı kesmiyor; muhasebe programınızdan kesip numarası ve tarihiyle kanal paneline yükleyin.'),
            self::CHANNEL_INTERMEDIARY => __('Bu siparişin faturası müşteriye değil, siparişteki fatura adresinde yazan aracı şirkete e-Fatura olarak kesilir; e-Arşiv kabul edilmez. 34Pazar bu faturayı kesmiyor; muhasebe programınızdan kesin.'),
            self::EXPORT_PARTNER => __('Bu siparişin faturası müşteriye değil, siparişteki fatura adresinde yazan şirkete kesilir. 34Pazar bu faturayı kesmiyor; muhasebe programınızdan kesin.'),
            self::FOREIGN_STOREFRONT => __('Bu sipariş yurt dışı mağazanızdan geldi; faturası satış yapılan ülkenin kurallarına göre kesilir. 34Pazar bu faturayı kesmiyor.'),
        };
    }
}
