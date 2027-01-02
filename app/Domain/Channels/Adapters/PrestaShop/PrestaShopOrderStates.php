<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\PrestaShop;

/**
 * Sipariş durumu kimliklerinin ANLAMI — mağazanın kendi yapılandırmasından.
 *
 * ⚠️ KİMLİK SABİT YAZILMAZ, ADA DA BAKILMAZ. PrestaShop durumları kayıttır:
 * satıcı siler, ekler, adını değiştirir. Kurulumda "6 = iptal" olması hiçbir
 * şeyi garanti etmez. Çekirdek durumların kimliği `configurations`
 * kaynağındaki `PS_OS_*` anahtarlarında durur; PrestaShop'un kendi kodu da
 * stoğu oradan karar verir.
 *
 * ⚠️ DURUM KAYDINDA "İPTAL/İADE" BAYRAĞI YOKTUR (`paid`, `shipped`,
 * `delivery`, `logable` var). Bu yüzden satıcının eklediği "Müşteri vazgeçti"
 * gibi bir durum kendiliğinden tanınmaz: bilinmeyen durum `updated` sayılır
 * ve stok oynamaz. Satıcı bağlanırken bu kimlikleri kendisi yazabilir.
 */
final readonly class PrestaShopOrderStates
{
    public const CONFIG_KEYS = [
        'PS_OS_CANCELED', 'PS_OS_ERROR', 'PS_OS_REFUND', 'PS_OS_SHIPPING', 'PS_OS_DELIVERED',
        'PS_OS_PREPARATION', 'PS_OS_PAYMENT', 'PS_OS_BANKWIRE', 'PS_OS_CHEQUE', 'PS_OS_COD_VALIDATION',
    ];

    /**
     * @param  array<string, string>  $config  `PS_OS_*` => durum kimliği
     * @param  array<int, array<string, mixed>>  $states  kimlik => durum kaydı
     * @param  list<int>  $extraCancelled  satıcının yazdığı ek iptal durumları
     * @param  list<int>  $extraReturned  satıcının yazdığı ek iade durumları
     */
    public function __construct(
        private array $config,
        private array $states,
        private array $extraCancelled = [],
        private array $extraReturned = [],
    ) {}

    /**
     * Stoğu geri döndüren durum mu?
     *
     * `PS_OS_ERROR` (ödeme hatası) iptalle aynı gruptadır: PrestaShop da bu
     * iki durumda kalemleri stoğa kendisi geri ekler.
     *
     * @return 'cancelled'|'returned'|null
     */
    public function stockReturn(int $state): ?string
    {
        return match (true) {
            $state <= 0 => null,
            $this->is($state, 'PS_OS_CANCELED', 'PS_OS_ERROR'), in_array($state, $this->extraCancelled, true) => 'cancelled',
            $this->is($state, 'PS_OS_REFUND'), in_array($state, $this->extraReturned, true) => 'returned',
            default => null,
        };
    }

    /** Kanonik durum anahtarı; bilinmeyen durum ve iade null (değişmez). */
    public function canonical(int $state): ?string
    {
        $flags = $this->states[$state] ?? [];

        return match (true) {
            $this->stockReturn($state) === 'cancelled' => 'cancelled',
            $this->stockReturn($state) === 'returned' => null,
            $this->is($state, 'PS_OS_DELIVERED') => 'delivered',
            $this->is($state, 'PS_OS_SHIPPING'), self::flag($flags, 'shipped') => 'shipped',
            // Kapıda ödemede `paid` bayrağı yoktur ama ürün ödeme gelmeden
            // yola çıkar.
            $this->is($state, 'PS_OS_COD_VALIDATION', 'PS_OS_PAYMENT', 'PS_OS_PREPARATION'), self::flag($flags, 'paid') => 'awaiting_shipment',
            $this->is($state, 'PS_OS_BANKWIRE', 'PS_OS_CHEQUE') => 'awaiting_payment',
            default => null,
        };
    }

    public function isShipped(int $state): bool
    {
        return in_array($this->canonical($state), ['shipped', 'delivered'], true);
    }

    public function shippingState(): ?int
    {
        $id = (int) ($this->config['PS_OS_SHIPPING'] ?? 0);

        return $id > 0 ? $id : null;
    }

    private function is(int $state, string ...$keys): bool
    {
        foreach ($keys as $key) {
            if ($state > 0 && $state === (int) ($this->config[$key] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $flags */
    private static function flag(array $flags, string $name): bool
    {
        return in_array($flags[$name] ?? null, [1, '1', true, 'true'], true);
    }
}
