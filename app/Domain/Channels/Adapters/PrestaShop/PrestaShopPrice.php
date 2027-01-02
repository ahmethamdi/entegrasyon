<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\PrestaShop;

/**
 * KDV hariç ↔ KDV dahil çevirisi — ORAN KANALIN KENDİ HESABINDAN ÇIKAR.
 *
 * PrestaShop fiyatı KDV HARİÇ tutar; 34Pazar'ın fiyatı KDV DAHİLDİR. Vergi
 * grubu → kural → ülke → oran zincirini burada yeniden kurmak yerine
 * webservice'in hesaplanmış fiyat alanları sorulur (`price[ad][use_tax]`):
 * aynı ürünün vergisiz, vergili ve çevre vergili fiyatı. Oran ikisinin
 * bölümüdür ve mağazanın gerçekten uyguladığı orandır.
 *
 * ⚠️ ORAN ÇIKMIYORSA NESNE KURULMAZ (null) ve fiyat YAZILMAZ. Tahmini oranla
 * yazılan fiyat görünmez bir hatadır: ürün yanlış fiyattan satılır.
 */
final readonly class PrestaShopPrice
{
    public const NET = 'pazar_net';

    public const GROSS = 'pazar_brut';

    public const FULL = 'pazar_tam';

    /**
     * En küçük net fiyat. Alanlar 6 ondalıklıdır; çok küçük tutarda bölümün
     * yuvarlama payı oranı bozar.
     */
    private const MIN_NET = 0.2;

    private function __construct(
        /** KDV oranı, yüzde (20.0). */
        public float $ratePercent,
        /** Fiyata eklenen çevre vergisi, KDV dahil. */
        public float $ecotax,
    ) {}

    /**
     * Hesaplanmış fiyat alanlarını isteyen sorgu parçası.
     *
     * `use_reduction=0`: kampanya (specific_price) karışmaz. `decimals`
     * verilmezse değer 2 haneye yuvarlanır ve oran bozulur.
     *
     * @return array<string, array<string, int>>
     */
    public static function query(): array
    {
        $base = ['use_reduction' => 0, 'decimals' => 6];

        return [
            self::NET => [...$base, 'use_tax' => 0, 'use_ecotax' => 0],
            self::GROSS => [...$base, 'use_tax' => 1, 'use_ecotax' => 0],
            // Çevre vergisi verilmez → mağazanın kendi ayarı geçerli olur.
            self::FULL => [...$base, 'use_tax' => 1],
        ];
    }

    /** @param array<string, mixed> $record */
    public static function fromRecord(array $record): ?self
    {
        foreach ([self::NET, self::GROSS, self::FULL] as $field) {
            if (! is_numeric($record[$field] ?? null)) {
                return null;
            }
        }

        $net = (float) $record[self::NET];
        $gross = (float) $record[self::GROSS];
        $full = (float) $record[self::FULL];

        if ($net < self::MIN_NET) {
            return null;
        }

        $rate = round(($gross / $net - 1) * 100, 3);

        if ($rate < 0 || $rate > 100 || $full - $gross < -0.00001) {
            return null;
        }

        return new self($rate, max(0.0, round($full - $gross, 6)));
    }

    /** KDV dahil satış fiyatından 6 haneli KDV hariç fiyat; çıkmazsa null. */
    public function net(string $gross): ?float
    {
        $net = round(((float) $gross - $this->ecotax) / (1 + $this->ratePercent / 100), 6);

        return $net > 0 ? $net : null;
    }

    public function gross(float $net): string
    {
        return number_format(round($net * (1 + $this->ratePercent / 100) + $this->ecotax, 2), 2, '.', '');
    }
}
