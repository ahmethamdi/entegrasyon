<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Sync\Actions\OpenSyncOperation;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\BuildsPrestaShopConnection;
use Tests\TestCase;

/** PrestaShop adapter'ı: sağlık, stok, fiyat, içe aktarma. Sahte mağaza durumludur. */
final class PrestaShopAdapterTest extends TestCase
{
    use BuildsPrestaShopConnection;
    use RefreshDatabase;

    private int $version = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrestaShop();
    }

    // ---------------------------------------------------------- kayıt, sağlık

    /** Kanal KAPALI doğar; açma kararı kullanıcınındır. */
    #[Test]
    public function the_channel_is_born_closed_and_declares_only_what_is_written(): void
    {
        $type = $this->asSystem(fn () => ChannelType::query()->findOrFail('prestashop'));

        $this->assertFalse((bool) $type->is_active);
        $this->assertNotContains('prestashop', ChannelType::UNVERIFIED_CODES);
        $this->assertFalse($type->supports_webhooks);
        $this->assertNotInstanceOf(SupportsCatalog::class, $this->adapter());
        $this->assertFalse($this->adapter()->verifyWebhookSignature('{}', []));
    }

    #[Test]
    public function a_working_key_is_healthy_and_travels_as_basic_auth_with_an_empty_password(): void
    {
        $result = $this->adapter()->healthCheck();

        $this->assertTrue($result->healthy, (string) $result->message);
        $this->assertSame('TRY', $this->adapter()->channelCurrency());
        Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Basic '.base64_encode('ABCDEFGHIJKLMNOPQRSTUVWXYZ123456:'))
            && ! str_contains($r->url(), 'ABCDEFGHIJ'));
    }

    /** Anahtar doğru, izin eksik: bağlantı sağlıklı sayılmaz ve eksik ADIYLA söylenir. */
    #[Test]
    public function a_missing_permission_is_named(): void
    {
        $this->shop->permissions['stock_availables'] = 'get="true" put="false" head="true"';

        $result = $this->adapter()->healthCheck();

        $this->assertFalse($result->healthy);
        $this->assertStringContainsString('stock_availables (PUT)', (string) $result->message);
        $this->assertStringNotContainsString('products', (string) $result->message);
    }

    /** İptal durumu ya da saat dilimi okunamıyorsa sipariş güvenle alınamaz. */
    #[Test]
    public function unreadable_store_settings_are_unhealthy(): void
    {
        foreach (['PS_OS_CANCELED', 'PS_TIMEZONE', 'PS_CURRENCY_DEFAULT'] as $name) {
            $saved = $this->shop->tables['configurations'];
            $this->shop->tables['configurations'] = array_filter($saved, static fn (array $c): bool => $c['name'] !== $name);

            $this->assertFalse($this->adapter()->healthCheck()->healthy, $name);
            $this->shop->tables['configurations'] = $saved;
        }
    }

    #[Test]
    public function without_a_key_no_request_is_sent(): void
    {
        $this->asTenant($this->tenant, fn () => app(CredentialVault::class)->store($this->connection, ['baska' => 'x']));

        $this->assertFalse($this->adapter()->healthCheck()->healthy);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ stok

    /**
     * Ürün 34 ve kombinasyon 34 AYRI şeylerdir; her biri kendi stok satırına
     * yazılır ve satırın öteki alanları korunur.
     */
    #[Test]
    public function stock_goes_to_the_matching_row_and_keeps_its_other_fields(): void
    {
        $this->shop->product(12, 'TSH', 50);
        $this->shop->combination(34, 12, 'TSH-M', 0, 5);
        $this->shop->product(34, 'KUPA', 50, 9);

        $result = $this->adapter()->pushInventory($this->stockBatch(['12-34' => 7, '34' => 3]));

        $this->assertTrue($result->successful);
        $this->assertSame([], $result->failedOperations);
        $this->assertSame('7', $this->shop->tables['stock_availables'][2034]['quantity']);
        $this->assertSame('3', $this->shop->tables['stock_availables'][1034]['quantity']);
        $this->assertSame('0', $this->shop->tables['stock_availables'][1012]['quantity'], 'ürün toplamına yazıldı');
        $this->assertSame('Raf A & B', $this->shop->tables['stock_availables'][2034]['location']);
        $this->assertSame('2', $this->shop->tables['stock_availables'][2034]['out_of_stock']);
    }

    /** Bulunamayan kalem tek başına düşer; öteki gider. */
    #[Test]
    public function a_missing_or_restructured_product_fails_alone(): void
    {
        $this->shop->product(12, 'TSH', 50);
        $this->shop->combination(34, 12, 'TSH-M', 0, 5);
        $this->shop->product(20, 'KUPA', 50, 9);

        $batch = $this->stockBatch(['12' => 1, '99' => 1, '12-77' => 1, '20' => 4]);
        $result = $this->adapter()->pushInventory($batch);

        $this->assertTrue($result->successful);
        $this->assertCount(3, $result->failedOperations);
        $this->assertStringContainsString('kombinasyonlu', $result->failedOperations[$batch->operations()[0]->id]);
        $this->assertArrayNotHasKey($batch->operations()[3]->id, $result->failedOperations);
        $this->assertSame('4', $this->shop->tables['stock_availables'][1020]['quantity']);
        $this->assertSame(1, $this->shop->called('PUT'));
    }

    /** Okuma başarısızsa YAZMA YOK. */
    #[Test]
    public function a_failed_read_writes_nothing(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->failures['GET stock_availables'] = [500, ['errors' => [['code' => 2, 'message' => 'PHP']]]];

        try {
            $this->adapter()->pushInventory($this->stockBatch(['20' => 4]));
            $this->fail('istisna bekleniyordu');
        } catch (RequestException) {
        }

        $this->assertSame([], $this->shop->writes);
    }

    /** 200 ile gelen bakım sayfası "stok yok" sayılmaz. */
    #[Test]
    public function an_unexpected_success_body_is_not_an_empty_list(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('<html>Bakım</html>', 200)]);

        $this->expectException(RuntimeException::class);
        $this->adapter()->fetchInventory([$this->listing($this->variant('KUPA'), '20')]);
    }

    /** Depolardan hesaplanan stok (1.7, kod 133) kalıcı kalem hatasıdır; gerçek 500 fırlatır. */
    #[Test]
    public function a_warehouse_managed_stock_fails_the_item_but_a_server_error_throws(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->failures['PUT stock_availables'] = [500, ['errors' => [['code' => 133, 'message' => 'depends']]]];

        $result = $this->adapter()->pushInventory($this->stockBatch(['20' => 4]));
        $this->assertStringContainsString('gelişmiş stok yönetimi', (string) array_values($result->failedOperations)[0]);

        $this->shop->failures['PUT stock_availables'] = [500, ['errors' => [['code' => 46, 'message' => 'Unable to save']]]];
        $this->expectException(RequestException::class);
        $this->adapter()->pushInventory($this->stockBatch(['20' => 4]));
    }

    /** İki mağaza satırı: kimlik verilmeden tahmin yapılmaz, verilince doğru satır. */
    #[Test]
    public function multistore_rows_are_never_guessed(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->stock(5020, 20, 0, 9, shop: 2);

        $result = $this->adapter()->pushInventory($this->stockBatch(['20' => 4]));
        $this->assertStringContainsString('mağaza kimliğini', (string) array_values($result->failedOperations)[0]);

        $this->asTenant($this->tenant, fn () => $this->connection->update(['settings' => [...$this->connection->settings, 'prestashop_shop_id' => '2']]));
        $this->adapter()->pushInventory($this->stockBatch(['20' => 4]));

        $this->assertSame('9', $this->shop->tables['stock_availables'][1020]['quantity']);
        $this->assertSame('4', $this->shop->tables['stock_availables'][5020]['quantity']);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && str_contains($r->url(), 'id_shop=2'));
    }

    #[Test]
    public function remote_stock_is_read_per_unit_and_missing_units_are_absent(): void
    {
        $this->shop->product(12, 'TSH', 50);
        $this->shop->combination(34, 12, 'TSH-M', 0, 5);
        $this->shop->product(20, 'KUPA', 50, -2);

        $snapshot = $this->adapter()->fetchInventory([
            $this->listing($this->variant('A'), '12-34'), $this->listing($this->variant('B'), '20'), $this->listing($this->variant('C'), '99'),
        ]);

        $this->assertSame(5, $snapshot->quantityFor('12-34'));
        $this->assertSame(-2, $snapshot->quantityFor('20'));
        $this->assertNull($snapshot->quantityFor('99'));
    }

    // ----------------------------------------------------------------- fiyat

    /** KDV dahil 119,90 → KDV hariç yazılır; PATCH yalnız fiyatı taşır. */
    #[Test]
    public function a_simple_price_is_written_without_vat_via_patch(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);

        $result = $this->adapter()->pushPrices($this->priceBatch(['20' => '119.90']));

        $this->assertSame([], $result->failedOperations);
        $this->assertSame('99.916667', $this->shop->tables['products'][20]['price']);
        $this->assertSame('PATCH products/20', $this->shop->writes[0][0]);
        $this->assertSame('119.90', $this->adapter()->fetchPrices([$this->listing($this->variant('K'), '20')])->priceFor('20'));
    }

    /** Kombinasyon fiyatı FARKTIR; ürün tabanına ve kardeşe dokunulmaz. */
    #[Test]
    public function a_combination_price_changes_only_its_own_impact(): void
    {
        $this->shop->product(12, 'TSH', 100);
        $this->shop->combination(34, 12, 'TSH-M', 0);
        $this->shop->combination(35, 12, 'TSH-L', 10);

        $result = $this->adapter()->pushPrices($this->priceBatch(['12-34' => '108.00', '12-35' => '150.00']));

        $this->assertSame([], $result->failedOperations);
        $this->assertSame('100.000000', $this->shop->tables['products'][12]['price']);
        $this->assertSame('-10.000000', $this->shop->tables['combinations'][34]['price']);
        $this->assertSame('25.000000', $this->shop->tables['combinations'][35]['price']);

        $prices = $this->adapter()->fetchPrices([$this->listing($this->variant('M'), '12-34'), $this->listing($this->variant('L'), '12-35')]);
        $this->assertSame('108.00', $prices->priceFor('12-34'));
        $this->assertSame('150.00', $prices->priceFor('12-35'));
    }

    /** Çevre vergisi fiyatın içindedir; iki kez eklenmez. */
    #[Test]
    public function ecotax_is_taken_out_before_the_net_price(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9, ['ecotax' => '6.000000']);

        $this->adapter()->pushPrices($this->priceBatch(['20' => '126.00']));

        $this->assertSame('100.000000', $this->shop->tables['products'][20]['price']);
        $this->assertSame('126.00', $this->adapter()->fetchPrices([$this->listing($this->variant('K'), '20')])->priceFor('20'));
    }

    /** 1.7'de PATCH yok: kayıt okunur, yalnız fiyat değişir, GERİSİ KORUNUR. */
    #[Test]
    public function on_1_7_the_product_is_read_merged_and_put_back_whole(): void
    {
        $this->shop->version = '1.7.8.9';
        $this->shop->product(20, 'KUPA', 50, 9, ['name' => [['id' => '1', 'value' => 'Cup'], ['id' => '2', 'value' => 'Kupa & Çay']]]);
        $before = $this->shop->tables['products'][20];

        $result = $this->adapter()->pushPrices($this->priceBatch(['20' => '119.90']));

        $this->assertSame([], $result->failedOperations);
        $this->assertSame(0, $this->shop->called('PATCH'));
        $after = $this->shop->tables['products'][20];
        $this->assertSame('99.916667', $after['price']);

        foreach (['reference', 'name', 'description', 'active', 'id_category_default', 'ecotax', 'associations'] as $field) {
            $this->assertEquals($before[$field], $after[$field], $field);
        }

        // Boş eşik 0'a dönmez.
        $this->assertNull($after['low_stock_threshold']);
    }

    /** Anahtarda PATCH kutusu kapalıysa aynı yol; her kalemde yeniden denenmez. */
    #[Test]
    public function a_denied_patch_falls_back_to_put_once(): void
    {
        $this->shop->patchAllowed = false;
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->product(21, 'TABAK', 50, 9);

        $this->adapter()->pushPrices($this->priceBatch(['20' => '119.90', '21' => '60.00']));

        $this->assertSame('99.916667', $this->shop->tables['products'][20]['price']);
        $this->assertSame('50.000000', $this->shop->tables['products'][21]['price']);
        $this->assertSame('TABAK', $this->shop->tables['products'][21]['reference']);
        $this->assertSame(1, $this->shop->called('PATCH'));
    }

    /** Oran bilinmiyorsa yanlış fiyat yazılmaz, açık hata döner. */
    #[Test]
    public function an_unknown_vat_rate_blocks_the_write(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->pricesUnavailable = true;

        $result = $this->adapter()->pushPrices($this->priceBatch(['20' => '119.90']));

        $this->assertStringContainsString('KDV oranını', (string) array_values($result->failedOperations)[0]);
        $this->assertSame([], $this->shop->writes);
        $this->assertNull($this->adapter()->fetchPrices([$this->listing($this->variant('K'), '20')])->priceFor('20'));
    }

    /** Sonradan kombinasyonlu olan ürünün tabanına yazılsaydı bütün kardeşler kayardı. */
    #[Test]
    public function a_product_that_became_combined_is_not_repriced(): void
    {
        $this->shop->product(12, 'TSH', 100);
        $this->shop->combination(34, 12, 'TSH-M', 0);
        $this->shop->product(13, 'BASKA', 100);

        // 13-34: kombinasyon 34 başka ürünün.
        $result = $this->adapter()->pushPrices($this->priceBatch(['12' => '60.00', '13-34' => '60.00']));

        $this->assertCount(2, $result->failedOperations);
        $this->assertSame([], $this->shop->writes);
    }

    // ------------------------------------------------------------ içe aktarma

    #[Test]
    public function products_and_combinations_are_imported_as_sellable_units(): void
    {
        $this->shop->product(12, 'TSH', 100, 0, [
            'name' => [['id' => '1', 'value' => 'T-Shirt'], ['id' => '2', 'value' => 'Tişört']],
            'id_default_image' => '15', 'associations' => ['images' => [['id' => '15'], ['id' => '123']]],
        ]);
        $this->shop->combination(34, 12, 'TSH-M', 10, 5, ['ean13' => '8690000000012', 'associations' => ['product_option_values' => [['id' => '7']], 'images' => [['id' => '123']]]]);
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->product(21, 'TASLAK', 50, 9, ['state' => '0']);
        $this->shop->tables['product_options'][3] = ['id' => 3, 'name' => 'size', 'public_name' => [['id' => '2', 'value' => 'Beden']]];
        $this->shop->tables['product_option_values'][7] = ['id' => 7, 'id_attribute_group' => '3', 'name' => [['id' => '1', 'value' => 'Medium'], ['id' => '2', 'value' => 'Orta']]];

        $page = $this->adapter()->fetchProductPage();

        $this->assertFalse($page->hasMore);
        $this->assertSame(['12-34', '20'], array_column($page->products, 'externalId'));
        [$shirt, $cup] = $page->products;

        $this->assertSame(['TSH-M', 'Tişört', '132.00', 5, '8690000000012', 'Marka', 'TRY'],
            [$shirt->sku, $shirt->title, $shirt->price, $shirt->quantity, $shirt->barcode, $shirt->brand, $shirt->currency]);
        $this->assertSame(['Beden' => 'Orta'], $shirt->options);
        $this->assertSame(['external_id' => '12-34', 'external_parent_id' => '12'], $shirt->listingIdentity);
        $this->assertSame(['https://magaza.ornek.com/img/p/1/2/3/123.jpg', 'https://magaza.ornek.com/img/p/1/5/15.jpg'], $shirt->images);
        $this->assertSame(['KUPA', '60.00', 9], [$cup->sku, $cup->price, $cup->quantity]);
    }

    /** Boş ya da tekrar eden referans SKU olmaz; ikiz başka sayfada olsa da. */
    #[Test]
    public function empty_and_duplicate_references_never_become_a_shared_sku(): void
    {
        $this->shop->product(1, 'IKIZ', 10);
        $this->shop->product(2, '', 10);
        $this->shop->product(3, 'TEK', 10);
        // Ana ürünün referansı kombinasyonuyla aynı: tekrar SAYILMAZ.
        $this->shop->product(4, 'ANA', 10);
        $this->shop->combination(40, 4, 'ANA', 0);

        foreach (range(5, 60) as $id) {
            $this->shop->product($id, $id === 60 ? 'ikiz' : 'R-'.$id, 10);
        }

        $first = $this->adapter()->fetchProductPage();
        $second = $this->adapter()->fetchProductPage($first->nextCursor);
        $sku = array_column(array_map(static fn (RemoteProduct $p): array => [$p->externalId, $p->sku], [...$first->products, ...$second->products]), 1, 0);

        $this->assertTrue($first->hasMore);
        $this->assertFalse($second->hasMore);
        $this->assertSame('PRE-U1', $sku['1']);
        $this->assertSame('PRE-U60', $sku['60']);
        $this->assertSame('PRE-U2', $sku['2']);
        $this->assertSame('TEK', $sku['3']);
        $this->assertSame('ANA', $sku['4-40']);
    }

    /** KDV'si bilinmeyen ürünün KDV hariç tutarı fiyat diye gelmez. */
    #[Test]
    public function an_unknown_rate_imports_no_price(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->pricesUnavailable = true;

        $this->assertNull($this->adapter()->fetchProductPage()->products[0]->price);
    }

    /** Tek kaydın okuması düşerse PUT atılmaz ve sebep HTTP hatası olarak kalır (geçici). */
    #[Test]
    public function a_failed_record_read_is_reported_as_the_http_error(): void
    {
        $this->shop->version = '1.7.8.9';
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->failures['GET products/20'] = [500, ['errors' => [['code' => 2, 'message' => 'PHP']]]];

        try {
            $this->adapter()->pushPrices($this->priceBatch(['20' => '120.00']));
            $this->fail('Okuma hatası yutuldu.');
        } catch (RequestException $e) {
            $this->assertSame(ErrorClass::SERVER_ERROR, $this->adapter()->classifyError($e));
        }

        $this->assertSame([], $this->shop->writes);
    }

    /** İptal edilmiş anahtar kalem hatası değildir; bağlantının hatasıdır. */
    #[Test]
    public function a_revoked_key_fails_the_connection_not_the_item(): void
    {
        $this->shop->product(20, 'KUPA', 50, 9);
        $this->shop->failures['PUT stock_availables'] = [401, ['errors' => []]];

        try {
            $this->adapter()->pushInventory($this->stockBatch(['20' => 5]));
            $this->fail('401 kalem hatası sayıldı.');
        } catch (RequestException $e) {
            $this->assertSame(ErrorClass::AUTHENTICATION, $this->adapter()->classifyError($e));
        }
    }

    /** Anahtar düz HTTP ile ağa çıkmaz. */
    #[Test]
    public function a_plain_http_address_never_receives_the_key(): void
    {
        $this->asTenant($this->tenant, fn () => $this->connection->update(['settings' => [...$this->connection->settings, 'base_url' => 'http://magaza.ornek.com/api']]));

        $this->assertFalse($this->adapter()->healthCheck()->healthy);
        $this->assertSame([], $this->shop->calls);
    }

    // ------------------------------------------------------------ yardımcılar

    /** @param array<string|int, int> $quantities */
    private function stockBatch(array $quantities): InventoryPushBatch
    {
        $items = [];
        $operations = [];

        foreach ($quantities as $externalId => $quantity) {
            [$listing, $operation] = $this->operationFor((string) $externalId, SyncDomain::INVENTORY);
            $operations[] = $operation;
            $items[] = new InventoryPushItem($listing->id, (string) $externalId, 'SKU-'.$externalId, $quantity, 1);
        }

        return new InventoryPushBatch($this->connection->id, $items, $operations);
    }

    /** @param array<string|int, string> $prices */
    private function priceBatch(array $prices): PricePushBatch
    {
        $items = [];
        $operations = [];

        foreach ($prices as $externalId => $price) {
            [$listing, $operation] = $this->operationFor((string) $externalId, SyncDomain::PRICE);
            $operations[] = $operation;
            $items[] = ['listing_id' => $listing->id, 'external_id' => (string) $externalId, 'price' => $price, 'compare_at_price' => null, 'version' => 1];
        }

        return new PricePushBatch($this->connection->id, $items, $operations);
    }

    /** @return array{0: Listing, 1: SyncOperation} */
    private function operationFor(string $externalId, SyncDomain $domain): array
    {
        $listing = $this->listing($this->variant('SKU-'.$externalId.'-'.uniqid()), $externalId);
        $operation = $this->asTenant($this->tenant, fn (): SyncOperation => app(OpenSyncOperation::class)->run($listing, $domain, eventVersion: ++$this->version));

        return [$listing, $operation];
    }
}
