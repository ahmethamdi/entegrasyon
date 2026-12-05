<?php

declare(strict_types=1);

namespace App\Domain\Channels\Actions;

use App\Support\Privacy\SealedJson;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Kanal siparişlerindeki kişisel veriyi siler (KVKK / gizlilik webhook'ları:
 * Shopify ve Peaksite `customers/redact`, `shop/redact`).
 *
 * NE SİLİNİR: `orders.customer_ref`, sipariş olay gövdesi
 * (`order_events.payload`) ve ham webhook gövdesi (`inbox_messages.payload`).
 * Sipariş kaydı KALIR — stok hareketi ona bağlı. Stok/ürün verisi kişisel
 * değildir, dokunulmaz.
 */
final class RedactChannelOrders
{
    /**
     * @param  list<string>  $connectionIds
     * @param  list<string>|null  $externalOrderIds  null = bağlantıların TÜM siparişleri
     */
    public function run(array $connectionIds, ?array $externalOrderIds): void
    {
        if ($connectionIds === [] || $externalOrderIds === []) {
            return;
        }

        TenantContext::runAsSystem(function () use ($connectionIds, $externalOrderIds): void {
            DB::transaction(function () use ($connectionIds, $externalOrderIds): void {
                $orders = DB::table('orders')
                    ->whereIn('channel_connection_id', $connectionIds)
                    ->when($externalOrderIds !== null, fn ($q) => $q->whereIn('external_id', $externalOrderIds));

                $orderIds = (clone $orders)->pluck('id')->all();

                (clone $orders)->update(['customer_ref' => null]);

                if ($orderIds !== []) {
                    DB::table('order_events')->whereIn('order_id', $orderIds)->update(['payload' => null]);
                }

                // Ham webhook gövdesi şifreli; sipariş kimliği gelişte
                // `resource_id`'ye yazılır. İSTENEN kimliklerle eşlenir,
                // bulunan siparişlerle değil: henüz işlenmemiş sipariş yalnız
                // burada durur.
                DB::table('inbox_messages')
                    ->whereIn('channel_connection_id', $connectionIds)
                    ->when($externalOrderIds !== null, fn ($q) => $q->whereIn('resource_id', $externalOrderIds))
                    ->update(['payload' => SealedJson::seal(['redacted' => true])]);
            });
        });
    }
}
