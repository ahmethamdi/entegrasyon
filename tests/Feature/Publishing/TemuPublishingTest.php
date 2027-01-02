<?php

declare(strict_types=1);

namespace Tests\Feature\Publishing;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Sync\Actions\TrackApprovalStatus;
use App\Domain\Sync\Enums\PublishReason;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\ListingSyncState;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FakesTemu;
use Tests\TestCase;

/**
 * Temu ürün açma: bütün varyantlar TEK istekte, kimlik iki adımda
 * (önce SKU + goodsId, sonra onay taramasıyla skuId).
 */
final class TemuPublishingTest extends TestCase
{
    use BuildsPublishingScenario;
    use FakesTemu;
    use RefreshDatabase;

    /** Belgenin örnek goodsId'si. */
    private const GOODS = '608573962731830';

    private const ADD = 'temu.local.goods.v3.add';

    /** @var list<array<string, mixed>> `temu.local.sku.list.retrieve` satırları */
    private array $skus = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPublishing();
        Cache::flush();
        $this->fakeTemu();

        $this->temu[self::ADD] = ['goodsId' => (int) self::GOODS, 'externalGoodsId' => 'TS-1'];
        $this->temu['temu.local.sku.list.retrieve'] = fn (array $b): array => ['skuList' => array_values(array_filter(
            $this->skus,
            static fn (array $r): bool => in_array($r['outSkuSn'], $b['outSkuSnList'] ?? [], true) || in_array($r['goodsId'], $b['goodsIdList'] ?? [], true),
        )), 'total' => 1];
        $this->temu['bg.local.goods.partial.update'] = ['goodsId' => (int) self::GOODS];
    }

    #[Test]
    public function one_request_creates_the_product_with_every_variant(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();

        foreach ($this->publish($tenant, $product, $connection) as $op) {
            $this->runPush($tenant, $op)->assertNotReleased();
            // Temu kardeş varyantları hemen listeler (inceleme sürüyor).
            $this->skus = [$this->sku('11', 'TS-RED-S', 'AUDIT_IN_PROCESS'), $this->sku('12', 'TS-RED-M', 'AUDIT_IN_PROCESS'), $this->sku('13', 'TS-BLU-S', 'AUDIT_IN_PROCESS')];
        }

        $calls = $this->temuCalls(self::ADD);
        $this->assertCount(1, $calls, 'İkinci istek aynı externalGoodsId ile reddedilirdi.');
        $this->assertSame([], $this->temuCalls('bg.local.goods.partial.update'), 'İncelemedeki ürün güncellenmez.');

        $basic = $calls[0]['goodsBasic'];
        $this->assertSame('TS-1', $basic['externalGoodsId']);
        $this->assertSame('Kanonik Pamuklu Basic Tişört', $basic['goodsName']);
        $this->assertSame('giyim/tisort', $basic['extCatName']);
        $this->assertSame([['name' => 'Brand', 'value' => ['Kanonik']]], $calls[0]['attributes']);

        $bySku = collect($calls[0]['skuList'])->keyBy('externalSkuId');
        $this->assertCount(3, $bySku);

        foreach (self::VARIANTS as $sku => [$color, $size, $price, $stock, $barcode]) {
            $item = $bySku[$sku];
            $this->assertSame(['amount' => number_format((float) $price, 2, '.', ''), 'currency' => 'TRY'], $item['price']['basePrice']);
            $this->assertSame($stock, $item['quantity']);
            $this->assertSame([['name' => 'Beden', 'value' => $size], ['name' => 'Renk', 'value' => $color]], $item['variations']);
            $this->assertSame("https://cdn.example.com/{$sku}.jpg", $item['images'][0]);
            $this->assertSame(['weight', 'length', 'width', 'height'], array_keys($item['packageInfo']));

            $listing = $this->listing($tenant, $variants[$sku], $connection);
            $this->assertSame($sku, $listing->external_id);
            $this->assertSame(self::GOODS, $listing->external_parent_id);
            $this->assertSame('pending_approval', $listing->lifecycle_status);
        }
    }

    /** Onay: geçici SKU gerçek skuId'ye döner; stok hedefi ancak o zaman doğrudur. */
    #[Test]
    public function approval_replaces_the_temporary_identity_with_the_real_sku_id(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->pushAll($tenant, $product, $connection);

        $this->skus = [
            // Başka ürünün satırı, kodu bizim varyantla aynı: karışmaz.
            $this->sku('99', 'TS-BLU-S', 'ACTIVE', '777'),
            $this->sku('11', 'TS-RED-S', 'ACTIVE'),
            $this->sku('12', 'TS-RED-M', 'PRICING_FAILURE'),
            $this->sku('13', 'TS-BLU-S', 'AUDIT_IN_PROCESS'),
        ];
        $this->temu['temu.local.sku.list.retrieve'] = fn (): array => ['skuList' => $this->skus, 'total' => 4];
        $this->track($tenant, $connection);

        $red = $this->listing($tenant, $variants['TS-RED-S'], $connection);
        $this->assertSame(['11', self::GOODS, 'live'], [$red->external_id, $red->external_parent_id, $red->lifecycle_status]);

        $failed = $this->listing($tenant, $variants['TS-RED-M'], $connection);
        $this->assertSame('rejected', $failed->lifecycle_status);
        $this->assertStringContainsString('fiyatı kabul etmedi', (string) $failed->approval_rejection_reason);

        $waiting = $this->listing($tenant, $variants['TS-BLU-S'], $connection);
        $this->assertSame('pending_approval', $waiting->lifecycle_status);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function subStatuses(): iterable
    {
        yield 'stoğu biten onaylıdır' => ['OUT_OF_STOCK', 'live'];
        yield 'risk altında aktif' => ['ACTIVE_AT_RISK', 'live'];
        yield 'küçük harf' => ['Active', 'live'];
        yield 'engelli' => ['BLOCK', 'rejected'];
        yield 'eksik bilgi' => ['PRODUCT_TO_BE_COMPLETE', 'rejected'];
        yield 'satıcı kapattı' => ['CLOSE', 'pending_approval'];
        yield 'fiyat incelemede' => ['PRICING_UNDER_ASSESSMENT', 'pending_approval'];
        yield 'yeni taslak' => ['DRAFT', 'pending_approval'];
        yield 'tanınmayan' => ['YENI_BIR_DURUM', 'pending_approval'];
    }

    #[Test]
    #[DataProvider('subStatuses')]
    public function temu_statuses_map_to_the_approval_state(string $subStatus, string $expected): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->pushAll($tenant, $product, $connection);

        $this->skus = [$this->sku('11', 'TS-RED-S', $subStatus)];
        $this->track($tenant, $connection);

        $this->assertSame($expected, $this->listing($tenant, $variants['TS-RED-S'], $connection)->lifecycle_status);
    }

    #[Test]
    public function a_product_stuck_in_draft_is_reported(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->pushAll($tenant, $product, $connection);
        $this->travel(31)->minutes();

        $this->skus = [$this->sku('11', 'TS-RED-S', 'DRAFT')];
        $this->track($tenant, $connection);

        $listing = $this->listing($tenant, $variants['TS-RED-S'], $connection);
        $this->assertSame('rejected', $listing->lifecycle_status);
        $this->assertStringContainsString('taslakta', (string) $listing->approval_rejection_reason);
    }

    /** Satıcının Temu'da zaten açtığı ürün: yeniden açılmaz, güncellenir. */
    #[Test]
    public function a_product_already_on_temu_is_adopted_and_updated(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->skus = [$this->sku('11', 'TS-RED-S', 'ACTIVE'), $this->sku('12', 'TS-RED-M', 'ACTIVE'), $this->sku('13', 'TS-BLU-S', 'DELETED_BY_MERCHANT')];

        $this->pushAll($tenant, $product, $connection);

        $this->assertSame([], $this->temuCalls(self::ADD));
        $update = $this->temuCalls('bg.local.goods.partial.update')[0];
        $this->assertSame((int) self::GOODS, $update['goodsId']);
        $this->assertSame('Kanonik Pamuklu Basic Tişört', $update['goodsBasic']['goodsName']);
        $this->assertArrayNotHasKey('skuList', $update, 'İçerik turu stok ve fiyata dokunmaz.');
        $this->assertSame('11', $this->listing($tenant, $variants['TS-RED-S'], $connection)->external_id);

        // Silinmiş satır "var" sayılmaz; var olan ürüne varyant da eklenmez.
        $blue = $this->listing($tenant, $variants['TS-BLU-S'], $connection);
        $this->assertNull($blue->external_id);
        $state = $this->contentState($tenant, $blue);
        $this->assertSame(PublishReason::INVALID_VARIANT->value, $state->reason_code);
        $this->assertStringContainsString('TS-BLU-S', (string) $state->last_error);
    }

    /** Sonucu bilinmeyen istek yinelenmez; kardeş varyant da yeni ürün açmaz. */
    #[Test]
    public function an_ambiguous_create_is_never_repeated(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->temu[self::ADD] = fn () => Http::response('', 504);
        $ops = $this->publish($tenant, $product, $connection);

        $this->runPush($tenant, $ops[0])->assertReleased();
        $this->runPush($tenant, $ops[1])->assertReleased(60);
        $this->runPush($tenant, $ops[0])->assertReleased();
        $this->assertCount(1, $this->temuCalls(self::ADD));

        // İstek işlenmiş: arama bulur, kimlik benimsenir, içerik yeniden gitmez.
        $this->skus = [$this->sku('11', 'TS-RED-S', 'AUDIT_IN_PROCESS'), $this->sku('12', 'TS-RED-M', 'AUDIT_IN_PROCESS'), $this->sku('13', 'TS-BLU-S', 'AUDIT_IN_PROCESS')];
        $this->runPush($tenant, $ops[0])->assertNotReleased();
        $this->assertCount(1, $this->temuCalls(self::ADD));
        $adopted = TenantContext::runFor($tenant->id, fn () => Listing::query()->where('channel_connection_id', $connection->id)->whereNotNull('external_id')->sole());
        $this->assertSame(self::GOODS, $adopted->external_parent_id);
        $this->assertSame([], $this->temuCalls('bg.local.goods.partial.update'));
    }

    /** Kesin ret kilidi bırakır: satıcı düzeltip hemen yeniden gönderebilir. */
    #[Test]
    public function a_refused_create_can_be_sent_again_after_a_fix(): void
    {
        [$tenant, $connection, $product] = $this->ready();
        $this->temu[self::ADD] = $this->temuError(150010003, 'goodsName invalid');
        $ops = $this->publish($tenant, $product, $connection);

        $this->runPush($tenant, $ops[0])->assertNotReleased();
        $state = TenantContext::runFor($tenant->id, fn () => ListingSyncState::query()->where('status', 'error_permanent')->sole());
        $this->assertStringContainsString('goodsName invalid', (string) $state->last_error);

        $this->temu[self::ADD] = ['goodsId' => (int) self::GOODS];
        $this->runPush($tenant, $ops[1])->assertNotReleased();
        $this->assertCount(2, $this->temuCalls(self::ADD));
    }

    /** Bir varyantın eksiği bütün ürünü durdurur: sonradan eklenemez. */
    #[Test]
    public function one_incomplete_variant_stops_the_whole_product(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        TenantContext::runFor($tenant->id, fn () => ProductImage::query()->where('product_id', $product->id)
            ->where(fn ($q) => $q->whereNull('variant_id')->orWhere('variant_id', $variants['TS-BLU-S']->id))->delete());

        $this->pushAll($tenant, $product, $connection);

        $this->assertSame([], $this->temuCalls(self::ADD));
        $state = $this->contentState($tenant, $this->listing($tenant, $variants['TS-RED-S'], $connection));
        $this->assertSame(PublishReason::IMAGE_REQUIRED->value, $state->reason_code);
        $this->assertStringContainsString('TS-BLU-S', (string) $state->last_error);
    }

    /** Para birimi mağazanınkinden farklıysa fiyat çevrilmeden GÖNDERİLMEZ. */
    #[Test]
    public function a_product_in_another_currency_is_not_sent(): void
    {
        [$tenant, $connection, $product] = $this->ready(['temu_country' => 'DE']);

        $this->pushAll($tenant, $product, $connection);

        $this->assertSame([], $this->temuCalls(self::ADD));
    }

    /** Kardeş varyantın birimi yanlışsa onu da taşıyan tek istek gönderilmez. */
    #[Test]
    public function a_sibling_in_another_currency_stops_the_whole_product(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        TenantContext::runFor($tenant->id, fn () => $variants['TS-BLU-S']->forceFill(['currency' => 'EUR'])->save());

        $this->pushAll($tenant, $product, $connection);

        $this->assertSame([], $this->temuCalls(self::ADD));
        $state = $this->contentState($tenant, $this->listing($tenant, $variants['TS-RED-S'], $connection));
        $this->assertSame(PublishReason::PRICE_INVALID->value, $state->reason_code);
        $this->assertStringContainsString('TS-BLU-S', (string) $state->last_error);
    }

    #[Test]
    public function delisting_closes_only_that_variant(): void
    {
        [$tenant, $connection, $product, $variants] = $this->ready();
        $this->pushAll($tenant, $product, $connection);
        $this->temu['bg.local.goods.sale.status.set'] = ['success' => true];
        $listing = $this->listing($tenant, $variants['TS-RED-S'], $connection);

        $this->assertFalse($this->temuAdapter($connection)->delist($listing)->successful, 'Geçici kimlikle istek atılmaz.');
        $this->assertSame([], $this->temuCalls('bg.local.goods.sale.status.set'));

        $listing->external_id = '11';
        $this->assertTrue($this->temuAdapter($connection)->delist($listing)->successful);
        $call = $this->temuCalls('bg.local.goods.sale.status.set')[0];
        $this->assertSame([(int) self::GOODS, [11], 0, 2], [$call['goodsId'], $call['skuIdList'], $call['onsale'], $call['operationType']]);
    }

    // ─── yardımcılar ────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $settings
     * @return array{0: Tenant, 1: ChannelConnection, 2: Product, 3: array<string, Variant>}
     */
    private function ready(array $settings = []): array
    {
        $tenant = $this->tenant();
        $connection = $this->temuConnection($tenant, $settings);
        [$product, $variants] = $this->tshirt($tenant);

        return [$tenant, $connection, $product, $variants];
    }

    private function pushAll(Tenant $tenant, Product $product, ChannelConnection $connection): void
    {
        foreach ($this->publish($tenant, $product, $connection) as $op) {
            $this->runPush($tenant, $op);
        }
    }

    private function track(Tenant $tenant, ChannelConnection $connection): void
    {
        TenantContext::runFor($tenant->id, fn () => app(TrackApprovalStatus::class)->run($connection->fresh(['channelType'])));
    }

    /** @return array<string, mixed> */
    private function sku(string $skuId, string $code, string $subStatus, string $goodsId = self::GOODS): array
    {
        return ['skuId' => $skuId, 'goodsId' => $goodsId, 'outSkuSn' => $code, 'goodsName' => 'x', 'skuSubStatus' => $subStatus, 'stock' => 1];
    }
}
