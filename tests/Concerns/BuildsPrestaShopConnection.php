<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\PrestaShop\PrestaShopAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ApplyMovement;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Sync\Models\Listing;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Channels\FakePrestaShop;

/** PrestaShop testlerinin ortak kurulumu: kiracı, bağlantı, sahte mağaza. */
trait BuildsPrestaShopConnection
{
    private FakePrestaShop $shop;

    private Tenant $tenant;

    private ChannelConnection $connection;

    /** @param array<string, mixed> $settings */
    private function setUpPrestaShop(array $settings = []): void
    {
        $this->shop = new FakePrestaShop;
        $this->shop->install();

        // GERÇEK TOHUM: yetenek ve hız profili elle kurulmaz.
        $this->asSystem(fn () => (new ChannelTypeSeeder)->run());

        $this->tenant = (new CreateTenant)->run(name: 'PrestaShop '.uniqid(), owner: User::factory()->create());

        $this->connection = $this->asTenant($this->tenant, function () use ($settings): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'prestashop',
                'external_account_id' => 'magaza.ornek.com',
                'status' => 'active',
                'connected_at' => now()->subMonth(),
                'settings' => ['base_url' => 'https://magaza.ornek.com/api', ...$settings],
            ]);

            app(CredentialVault::class)->store($connection, [PrestaShopAdapter::KEY_SECRET => FakePrestaShop::KEY]);

            return $connection;
        });
    }

    private function adapter(): PrestaShopAdapter
    {
        $adapter = $this->asSystem(fn () => app(AdapterRegistry::class)->for($this->connection->fresh(['channelType'])));
        $this->assertInstanceOf(PrestaShopAdapter::class, $adapter);

        return $adapter;
    }

    private function variant(string $sku, string $price = '120.00'): Variant
    {
        return $this->asTenant($this->tenant, fn (): Variant => Variant::factory()->create([
            'product_id' => Product::factory()->create()->id, 'sku' => $sku, 'price' => $price,
        ]));
    }

    private function listing(Variant $variant, string $externalId): Listing
    {
        $existing = $this->asTenant($this->tenant, fn (): ?Listing => Listing::query()->where('external_id', $externalId)->first());

        return $existing ?? $this->asTenant($this->tenant, fn (): Listing => Listing::factory()->create([
            'channel_connection_id' => $this->connection->id,
            'variant_id' => $variant->id,
            'external_id' => $externalId,
            'external_parent_id' => explode('-', $externalId)[0],
            'lifecycle_status' => 'live',
        ]));
    }

    private function move(Variant $variant, MovementType $type, int $quantity): void
    {
        $this->asTenant($this->tenant, fn () => app(ApplyMovement::class)->run(
            warehouseId: $this->warehouseId(),
            variantId: $variant->id,
            type: $type,
            quantity: $quantity,
            idempotencyKey: $type->value.':'.$variant->id,
            sourceType: 'test',
        ));
    }

    private function warehouseId(): string
    {
        return (string) $this->asTenant($this->tenant, fn () => Warehouse::query()->where('is_default', true)->value('id'));
    }

    private function available(Variant $variant): int
    {
        return (int) $this->asSystem(fn () => DB::table('inventory_levels')
            ->where('tenant_id', $this->tenant->id)
            ->where('variant_id', $variant->id)
            ->value('available'));
    }
}
