<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Ebay\EbayAdapter;
use App\Domain\Channels\Contracts\SupportsApprovalWorkflow;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOfferLifecycle;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsTaxonomy;
use App\Domain\Channels\Models\ChannelType;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Seeder elle açılmış kanalı KAPATMAZ.
 *
 * V3.0 · §16 · DB Delta 4 · P1-3 · T-V3-23.
 *
 * BU BİR HATA DÜZELTMESİDİR VE KANITI VAR: `356a662`'de
 * `db:seed --class=ChannelTypeSeeder` çalıştırıldığında **Trendyol
 * kapandı** ve elle SQL ile geri açıldı. Sebep `updateOrCreate`'in
 * güncelleme kümesinde `is_active` bulunmasıydı — seeder her koşuşta
 * kanalın operasyonel durumunu tohum değerine geri sarıyordu.
 *
 * V3'te bu tuzak ALTI KANALDA ALTI KEZ ısırır: §05'in 12 adımlı
 * listesi kanalı `is_active = false` doğurur (adım 1) ve gerçek hesapla
 * sağlık kontrolü geçtikten SONRA elle açar (adım 12). Adım 12'yi
 * geri alan bir seeder, o listenin tamamını anlamsız kılar.
 *
 * NEDEN AYRI BİR TEST GEREKİYOR: seeder'ın kendisi hatasız çalışır ve
 * diğer bütün alanları doğru yazar. Kod incelemesinde kusursuz görünür;
 * yalnızca "dün açtığım kanal bu sabah neden kapalı" sorusuyla anlaşılır.
 *
 * `is_active` DIŞINDAKİ ALANLAR GÜNCELLENMEYE DEVAM EDER — seeder
 * tanımların tek kaynağıdır ve bir hız sınırı düzeltmesi ya da yeni
 * yetenek bayrağı `db:seed` ile yayılabilmelidir. Korunan tek şey
 * kanalın AÇIK/KAPALI durumudur, çünkü o karar seeder'ın değil
 * operatörün kararıdır.
 */
final class ChannelTypeSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const BORN_CLOSED = ['ideasoft', 'tsoft'];

    /**
     * ⚠️ TOHUMLANAN `capabilities` GERÇEK UYGULAMAYI İZLEMEK ZORUNDADIR.
     *
     * O kolon PANELE gider; yetenek bayrağı `true` ama arayüz
     * UYGULANMAMIŞSA panel çalışmayan bir sekme gösterir (§05). Tersi
     * daha sinsidir: arayüz YAZILMIŞ ama bayrak `false` kalmışsa satıcı
     * çalışan bir özelliği HİÇ GÖREMEZ ve kimse fark etmez.
     *
     * BU GERÇEKTEN YAŞANDI: slice 3.6 `SupportsPricing`'i, 3.7
     * `SupportsOrders`'ı yazdı ama tohumda `pricing`/`orders` `false`
     * kaldı. Davranış testleri yeşildi çünkü hepsi yeteneği
     * `instanceof` ile okuyor — kolonu OKUYAN kimse yoktu.
     *
     * Karşılaştırma `instanceof` yansımasıyla yapılır: iki taraf da aynı
     * enum'dan okusaydı mutasyon ikisini BİRLİKTE kaydırır ve test
     * sahte yeşil kalırdı (`SeededRateLimitContractTest`'in kuralı).
     */
    #[Test]
    public function seeded_capabilities_match_the_actual_adapter_interfaces(): void
    {
        (new ChannelTypeSeeder)->run();

        $interfaces = [
            'catalog' => SupportsCatalog::class,
            'catalog_import' => SupportsCatalogImport::class,
            // ⚠️ `catalog`'TAN AYRI ANAHTAR (§03 · Delta 1). eBay
            // `SupportsCatalog` UYGULAMAZ — yayını TEK ÇAĞRI varsayan o
            // arayüz üç adımlı zinciri taşıyamaz. `catalog` bayrağı
            // açılsaydı bu test KIRILIRDI; anahtar açılmasaydı satıcı
            // çalışan zinciri panelde HİÇ GÖREMEZDİ.
            'offer_lifecycle' => SupportsOfferLifecycle::class,
            'inventory' => SupportsInventory::class,
            'pricing' => SupportsPricing::class,
            'orders' => SupportsOrders::class,
            'taxonomy' => SupportsTaxonomy::class,
            'approval' => SupportsApprovalWorkflow::class,
            'fulfillment' => SupportsFulfillment::class,
        ];

        foreach (ChannelType::query()->get() as $type) {
            $adapter = (string) $type->adapter_class;

            if ($adapter === '' || ! class_exists($adapter)) {
                continue;
            }

            foreach ($interfaces as $flag => $interface) {
                $implemented = is_subclass_of($adapter, $interface);
                $seeded = (bool) ($type->capabilities[$flag] ?? false);

                $this->assertSame(
                    $implemented,
                    $seeded,
                    sprintf(
                        '%s kanalında `%s` bayrağı %s ama arayüz %s. '.
                        'Bayrak true+arayüz yok = panelde ÇALIŞMAYAN sekme; '.
                        'bayrak false+arayüz var = satıcı çalışan özelliği HİÇ GÖREMEZ.',
                        $type->code,
                        $flag,
                        $seeded ? 'true' : 'false',
                        $implemented ? 'UYGULANMIŞ' : 'uygulanmamış',
                    ),
                );
            }
        }
    }

    /**
     * Elle açılan kanal, seeder yeniden koşunca AÇIK KALIR.
     *
     * Kanıtlanan tuzağın birebir yeniden üretimi (o gün Trendyol'du; Trendyol
     * artık açık doğduğu için senaryo kapalı doğan Hepsiburada ile kurulur):
     * kanal tohumda kapalı doğar, operatör onu açar, seeder yeniden koşar.
     */
    #[Test]
    public function seeder_does_not_close_a_manually_activated_channel(): void
    {
        $this->seed(ChannelTypeSeeder::class);

        // §05 · adım 12 — gerçek hesapla sağlık kontrolü geçti, kanal açıldı.
        ChannelType::query()->where('code', 'hepsiburada')->update(['is_active' => true]);

        // Bir hafta sonra başka bir sebeple deploy: db:seed yeniden koşar.
        $this->seed(ChannelTypeSeeder::class);

        $this->assertTrue(
            (bool) ChannelType::query()->where('code', 'hepsiburada')->value('is_active'),
            'Seeder elle açılmış kanalı kapattı — `356a662`\'de yaşanan hata geri geldi.',
        );
    }

    /**
     * Elle KAPATILAN kanal da açılmaz — koruma iki yönlüdür.
     *
     * Tek yönlü olsaydı, sorun çıktığı için acilen kapatılan bir kanal
     * (§26 · geri alma tablosu: "kanal yanlış davranıyor → is_active =
     * false") ilk `db:seed` ile sessizce geri açılırdı.
     */
    #[Test]
    public function seeder_does_not_reopen_a_manually_closed_channel(): void
    {
        $this->seed(ChannelTypeSeeder::class);

        // WooCommerce tohumda AÇIK doğar; operatör onu acilen kapatıyor.
        ChannelType::query()->where('code', 'woocommerce')->update(['is_active' => false]);

        $this->seed(ChannelTypeSeeder::class);

        $this->assertFalse(
            (bool) ChannelType::query()->where('code', 'woocommerce')->value('is_active'),
            'Seeder acilen kapatılmış kanalı geri açtı.',
        );
    }

    /**
     * YENİ kanal tohum değeriyle doğar.
     *
     * Koruma yalnızca VAR OLAN satır içindir. Yaratılışta `is_active`
     * yazılmasaydı kolon varsayılanına düşerdi ve §05'in "kanal KAPALI
     * doğar" kuralı kolon varsayılanının insafına kalırdı.
     *
     * ⚠️ LİSTE AÇIKÇA YAZILIR ve kanal eklendikçe BÜYÜR — mutasyonla
     * bulundu. Test yalnızca `hepsiburada`'yı kontrol ediyordu ve eBay'i
     * `is_active = true` yapan mutasyon HAYATTA KALDI: yarım yazılmış
     * bir kanal panelde görünür, satıcı ona bağlanmaya çalışır ve
     * gönderdiği her ürün ölürdü.
     *
     * "Bugün kapalı olan her kanal kapalı kalsın" gibi TÜRETİLMİŞ bir
     * iddia YAZILMAZ: o, seeder ne yazarsa onu doğrular ve hiçbir şey
     * ölçmez (kendi kendini kanıtlayan test). Açık/kapalı bir KARARDIR
     * ve testte de karar olarak durmalıdır.
     */
    #[Test]
    public function newly_seeded_channels_are_born_open_and_none_is_beta(): void
    {
        // Canlıdaki eski durum: 21 Eki'de Beta işaretlenmiş bir kanal. Seeder
        // her koşuşta bayrağı söndürmeli (24 Eki kararı), yoksa canlı satır
        // rozetini sessizce korurdu.
        ChannelType::query()->create([
            'code' => 'ebay', 'name' => 'eBay', 'kind' => 'marketplace', 'adapter_class' => EbayAdapter::class,
            'supports_webhooks' => false, 'is_active' => true, 'is_beta' => true,
        ]);

        $this->seed(ChannelTypeSeeder::class);

        // 21 Eki 2026 kullanıcı kararı: doğrulanmamış kanal AÇIK doğar
        // (§05'in "kapalı doğar" kuralının yerine). Hiçbir kanal artık kapalı
        // doğmuyor; kapalılık operatörün sonraki kararıdır.
        foreach (ChannelType::UNVERIFIED_CODES as $code) {
            $this->assertTrue(
                (bool) ChannelType::query()->where('code', $code)->value('is_active'),
                "`{$code}` AÇIK doğmalıydı (21 Eki kararı).",
            );
        }

        // KAPALI doğanlar — her biri bir karar (2 Oca 2027): gerçek mağazada
        // denenmedi, açma kararını kullanıcı verir.
        foreach (self::BORN_CLOSED as $code) {
            $this->assertFalse(
                (bool) ChannelType::query()->where('code', $code)->firstOrFail()->is_active,
                "`{$code}` KAPALI doğmalıydı; gerçek hesapla denenmedi.",
            );
        }

        // 24 Eki 2026 kullanıcı kararı: Beta durumu YOK — hiçbir kanal.
        $this->assertSame(
            [],
            ChannelType::query()->where('is_beta', true)->pluck('code')->all(),
            'Beta kaldırıldı (24 Eki) — hiçbir kanal is_beta taşımamalı.',
        );

        // Yayına AÇIK çıkan kanallar — her biri bir karar.
        $open = [
            'woocommerce' => 'ilk kanal',
            'shopify' => 'slice 1.9',
            'trendyol' => 'kullanıcı kararı, 5 Ekim 2026',
        ];

        foreach ($open as $code => $reason) {
            $this->assertTrue(
                (bool) ChannelType::query()->where('code', $code)->value('is_active'),
                "`{$code}` açık doğmalıydı — {$reason}.",
            );
        }
    }

    /**
     * `is_active` DIŞINDAKİ alanlar güncellenmeye devam eder.
     *
     * Koruma "satır varsa hiç dokunma"ya dönüşseydi seeder tanımların
     * tek kaynağı olmaktan çıkardı: bir hız sınırı düzeltmesi veya yeni
     * yetenek bayrağı üretime ASLA ulaşmaz, kod ile veritabanı sessizce
     * ayrışırdı.
     */
    #[Test]
    public function seeder_still_updates_every_other_field(): void
    {
        $this->seed(ChannelTypeSeeder::class);

        ChannelType::query()->where('code', 'woocommerce')->update([
            'name' => 'BOZUK AD',
            'supports_webhooks' => false,
        ]);

        $this->seed(ChannelTypeSeeder::class);

        $row = ChannelType::query()->where('code', 'woocommerce')->firstOrFail();

        $this->assertSame('WooCommerce', $row->name);
        $this->assertTrue((bool) $row->supports_webhooks);
    }
}
