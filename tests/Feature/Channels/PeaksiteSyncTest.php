<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteGraphqlException;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\PricePushBatch;
use App\Support\Logging\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Peaksite kanalı — stok (mutlak, konuma), fiyat (ürün başına, sayı),
 * toplu okuma (takma adlı varyant sorgusu), içe aktarma (varyant başına
 * satır, arşiv sayılır, 10'dan çok varyant ayrıca okunur) ve kargo.
 */
final class PeaksiteSyncTest extends TestCase
{
    use RefreshDatabase;

    private const LOCATION = 'gid://peaksite/Location/3';

    #[Test]
    public function inventory_is_set_absolutely_at_the_connection_location_with_a_fresh_idempotency_key(): void
    {
        $this->fakeGraphql(['inventorySetQuantities' => ['userErrors' => []]]);
        [$adapter, $listing] = $this->adapterWithListing();

        $batch = new InventoryPushBatch($listing->channel_connection_id, [
            new InventoryPushItem($listing->id, 'gid://peaksite/ProductVariant/50', 'SKU-1', 7, 1),
            new InventoryPushItem($listing->id, 'eski-kimlik', 'SKU-2', 3, 1),
        ]);

        $result = $adapter->pushInventory($batch);
        $adapter->pushInventory($batch);

        $this->assertTrue($result->successful);
        $this->assertSame(['SKU-2'], $result->data['skipped_without_variant']);

        $keys = [];
        Http::assertSent(function (Request $request) use (&$keys): bool {
            $query = (string) $request['query'];
            $keys[] = $request->header('Idempotency-Key')[0] ?? null;

            return str_contains($query, 'inventorySetQuantities')
                && ! str_contains($query, 'inventoryAdjustQuantities')
                && $request['variables']['input']['quantities'] === [['variantId' => 'gid://peaksite/ProductVariant/50', 'locationId' => self::LOCATION, 'quantity' => 7]]
                && $request->header('X-Peaksite-Access-Token')[0] === 'pk-erisim';
        });

        $this->assertCount(2, array_unique(array_filter($keys)), 'Her yazım kendi anahtarıyla gider.');
    }

    #[Test]
    public function prices_are_grouped_per_product_sent_as_numbers_and_never_touch_compare_at(): void
    {
        $this->fakeGraphql(['productVariantsBulkUpdate' => ['userErrors' => []]]);
        [$adapter, $listing] = $this->adapterWithListing();

        $result = $adapter->pushPrices(new PricePushBatch($listing->channel_connection_id, [
            ['listing_id' => $listing->id, 'external_id' => 'gid://peaksite/ProductVariant/50', 'price' => '249.90', 'compare_at_price' => '299.90', 'version' => 1],
        ]));

        $this->assertTrue($result->successful);
        Http::assertSent(fn (Request $r): bool => $r['variables']['productId'] === 'gid://peaksite/Product/5'
            && $r['variables']['variants'] === [['id' => 'gid://peaksite/ProductVariant/50', 'price' => 249.9]]);
    }

    #[Test]
    public function remote_stock_and_price_are_read_in_one_aliased_query(): void
    {
        [$adapter, $listing] = $this->adapterWithListing();

        Http::fake(fn (Request $r) => Http::response(['data' => str_contains((string) $r['query'], 'inventoryLevels')
            ? ['v0' => ['id' => 'gid://peaksite/ProductVariant/50', 'inventoryLevels' => [
                ['location' => ['id' => 'gid://peaksite/Location/9'], 'onHand' => 99],
                ['location' => ['id' => self::LOCATION], 'onHand' => 12],
            ]]]
            : ['v0' => ['id' => 'gid://peaksite/ProductVariant/50', 'price' => ['amount' => '249.90']]],
        ]));

        $this->assertSame(['gid://peaksite/ProductVariant/50' => 12], $adapter->fetchInventory([$listing])->quantitiesByExternalId);
        $this->assertSame(['gid://peaksite/ProductVariant/50' => '249.90'], $adapter->fetchPrices([$listing])->pricesByExternalId);
        Http::assertSent(fn (Request $r): bool => str_contains((string) $r['query'], 'v0: productVariant(id: $id0)')
            && $r['variables'] === ['id0' => 'gid://peaksite/ProductVariant/50']);
    }

    #[Test]
    public function import_reads_every_variant_counts_archived_products_and_fetches_the_rest_of_large_products(): void
    {
        [$adapter] = $this->adapterWithListing();

        $variant = fn (int $id, string $sku): array => ['node' => [
            'id' => 'gid://peaksite/ProductVariant/'.$id, 'sku' => $sku, 'barcode' => null, 'price' => ['amount' => '100.00'],
            'inventoryQuantity' => 4, 'selectedOptions' => [['name' => 'Renk', 'value' => 'Beyaz']], 'image' => ['url' => 'https://cdn/v.jpg'],
        ]];

        Http::fake(fn (Request $r) => Http::response(['data' => str_contains((string) $r['query'], 'MoreVariants')
            ? ['product' => ['variants' => ['edges' => [$variant(13, 'KUP-3')], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'v2']]]]
            : [
                'shop' => ['currencyCode' => 'TRY'],
                'products' => [
                    'edges' => [
                        ['node' => [
                            'id' => 'gid://peaksite/Product/5', 'title' => 'Seramik Kupa', 'status' => 'active', 'vendor' => 'Atölye Nur',
                            'descriptionHtml' => '<p>El yapımı</p>', 'images' => [['url' => 'https://cdn/p.jpg']],
                            'variants' => ['edges' => [$variant(11, 'KUP-1'), $variant(12, 'KUP-2')], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'v1']],
                        ]],
                        ['node' => [
                            'id' => 'gid://peaksite/Product/6', 'title' => 'Eski', 'status' => 'archived',
                            'images' => [], 'variants' => ['edges' => [$variant(21, 'ESKI')], 'pageInfo' => ['hasNextPage' => false]],
                        ]],
                    ],
                    'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'p1'],
                ],
            ],
        ]));

        $page = $adapter->fetchProductPage();

        $this->assertSame(['KUP-1', 'KUP-2', 'KUP-3'], array_map(fn ($p) => $p->sku, $page->products));
        $this->assertSame(1, $page->archived);
        $this->assertSame('p1', $page->nextCursor);
        $this->assertTrue($page->hasMore);

        $first = $page->products[0];
        $this->assertSame('100.00', $first->price);
        $this->assertSame('TRY', $first->currency);
        $this->assertSame('Atölye Nur', $first->brand);
        $this->assertSame(['Renk' => 'Beyaz'], $first->options);
        $this->assertSame(['https://cdn/v.jpg', 'https://cdn/p.jpg'], $first->images);
        $this->assertSame([
            'external_id' => 'gid://peaksite/ProductVariant/11',
            'external_parent_id' => 'gid://peaksite/Product/5',
            'external_url' => 'https://lavanta.peaksite.io/admin/products/5/edit',
        ], $first->listingIdentity);
    }

    #[Test]
    public function a_fulfillment_is_written_once_with_tracking_and_the_package_key(): void
    {
        [$adapter, , $fulfillment] = $this->adapterWithFulfillment();

        Http::fake(fn (Request $r) => Http::response(['data' => str_contains((string) $r['query'], 'OrderState')
            ? ['order' => ['id' => 'gid://peaksite/Order/1043', 'fulfillmentStatus' => 'unfulfilled', 'holdReason' => null, 'cancelledAt' => null]]
            : ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://peaksite/Fulfillment/88', 'status' => 'fulfilled'], 'userErrors' => []]],
        ]));

        $result = $adapter->pushFulfillment($fulfillment);

        $this->assertTrue($result->successful);
        $this->assertSame('88', $result->data['external_id']);
        Http::assertSent(fn (Request $r): bool => str_contains((string) $r['query'], 'fulfillmentCreate')
            && $r['variables']['input'] === [
                'orderId' => 'gid://peaksite/Order/1043',
                'locationId' => self::LOCATION,
                'trackingInfo' => ['company' => 'Yurtiçi Kargo', 'number' => 'YK123'],
                'notifyCustomer' => true,
            ]
            && ($r->header('Idempotency-Key')[0] ?? null) === PeaksiteAdapter::idempotencyKey('ful-'.$fulfillment->getKey()));
    }

    #[Test]
    public function an_already_fulfilled_or_held_order_is_not_fulfilled_again(): void
    {
        [$adapter, , $fulfillment] = $this->adapterWithFulfillment();

        Http::fakeSequence()
            ->push(['data' => ['order' => ['id' => 'x', 'fulfillmentStatus' => 'fulfilled', 'holdReason' => null, 'cancelledAt' => null]]])
            ->push(['data' => ['order' => ['id' => 'x', 'fulfillmentStatus' => 'unfulfilled', 'holdReason' => 'Risk incelemesi', 'cancelledAt' => null]]]);

        $this->assertSame(['already_fulfilled' => true], $adapter->pushFulfillment($fulfillment)->data);

        $held = $adapter->pushFulfillment($fulfillment);
        $this->assertFalse($held->successful);
        $this->assertStringContainsString('Risk incelemesi', (string) $held->errorMessage);

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r): bool => str_contains((string) $r['query'], 'fulfillmentCreate'));
    }

    #[Test]
    public function an_empty_cost_bucket_holds_the_next_request_back(): void
    {
        [$adapter, $listing] = $this->adapterWithListing();

        Http::fake(fn () => Http::response([
            'data' => ['v0' => ['id' => 'gid://peaksite/ProductVariant/50', 'price' => ['amount' => '1.00']]],
            'extensions' => ['cost' => ['actualQueryCost' => 900, 'throttleStatus' => ['currentlyAvailable' => 100, 'restoreRate' => 50]]],
        ]));

        $adapter->fetchPrices([$listing]);

        try {
            $adapter->fetchPrices([$listing]);
            $this->fail('Kova boşken istek atılmamalı.');
        } catch (PeaksiteGraphqlException $e) {
            $this->assertSame(ErrorClass::RATE_LIMITED, $adapter->classifyError($e));
            $this->assertSame(16, $e->retryAfter);
        }

        Http::assertSentCount(1);
    }

    // ---------------------------------------------------------------- yardımcılar

    /** @param  array<string, mixed>  $data */
    private function fakeGraphql(array $data): void
    {
        Http::fake(fn () => Http::response(['data' => $data]));
    }

    /** @return array{0: PeaksiteAdapter, 1: Listing} */
    private function adapterWithListing(): array
    {
        $tenant = $this->tenant();

        return $this->asTenant($tenant, function (): array {
            $connection = $this->connection();
            $listing = Listing::factory()->create([
                'channel_connection_id' => $connection->id,
                'variant_id' => Variant::factory()->create(['sku' => 'SKU-1'])->id,
                'external_id' => 'gid://peaksite/ProductVariant/50',
                'external_parent_id' => 'gid://peaksite/Product/5',
            ]);

            return [$this->adapter($connection), $listing];
        });
    }

    /** @return array{0: PeaksiteAdapter, 1: Order, 2: Fulfillment} */
    private function adapterWithFulfillment(): array
    {
        $tenant = $this->tenant();

        return $this->asTenant($tenant, function (): array {
            $connection = $this->connection();

            $order = new Order;
            $order->external_id = '1043';

            $fulfillment = new Fulfillment;
            $fulfillment->forceFill(['id' => '01a2b3c4-0000-7000-8000-000000000001']);
            $fulfillment->carrier = 'Yurtiçi Kargo';
            $fulfillment->tracking_number = 'YK123';
            $fulfillment->setRelation('order', $order);

            return [$this->adapter($connection), $order, $fulfillment];
        });
    }

    private function connection(): ChannelConnection
    {
        $connection = ChannelConnection::factory()->create([
            'channel_type_code' => 'peaksite',
            'external_account_id' => 'lavanta.peaksite.io',
            'settings' => [PeaksiteAdapter::LOCATION_KEY => self::LOCATION],
        ]);

        app(CredentialVault::class)->store($connection, ['access_token' => 'pk-erisim']);

        return $connection;
    }

    private function adapter(ChannelConnection $connection): PeaksiteAdapter
    {
        return new PeaksiteAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
    }

    private function tenant(): Tenant
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'peaksite'], [
            'name' => 'Peaksite', 'kind' => 'storefront', 'adapter_class' => PeaksiteAdapter::class,
            'supports_webhooks' => true, 'is_active' => true,
        ]));

        return (new CreateTenant)->run(name: 'Peaksite Senkron '.uniqid(), owner: User::factory()->create());
    }
}
