<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Channels\Actions\RedactChannelOrders;
use App\Domain\Channels\Actions\RevokeChannelAccess;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAuth;
use App\Domain\Channels\Models\ChannelConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Peaksite'ın ZORUNLU KVKK webhook'ları — App Store'daki uygulamada şart.
 *
 * Adres uygulama yapılandırmasında (`peaksite.app.toml` › compliance_topics)
 * TEK satırdır: https://34pazar.com/webhooks/peaksite/compliance. Gövde
 * zarflıdır (`resource` altında `orders_to_redact`), imza uygulamanın
 * WEBHOOK SIRRIYLA (`X-Peaksite-Hmac-Sha256`, döndürmede `-Previous`).
 *
 * - customers/data_request : kayıt düşülür; veri satıcıya ELLE verilir.
 * - customers/redact       : o müşterinin listelenen siparişlerinde kişisel
 *   alanlar silinir. Sipariş kaydı KALIR (stok hareketi ona bağlı).
 * - shop/redact            : kaldırmadan 48 saat sonra gelir; mağazanın TÜM
 *   siparişlerinde kişisel alanlar silinir, erişim kapatılır.
 */
final class PeaksiteComplianceController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $raw = $request->getContent();

        if (! PeaksiteAuth::webhookHmacValid($raw, $this->header($request, 'X-Peaksite-Hmac-Sha256'))
            && ! PeaksiteAuth::webhookHmacValid($raw, $this->header($request, 'X-Peaksite-Hmac-Sha256-Previous'))) {
            Log::warning('peaksite.compliance.signature_invalid');

            return response()->noContent(401);
        }

        $body = json_decode($raw, true);
        $body = is_array($body) ? $body : [];
        $resource = is_array($body['resource'] ?? null) ? $body['resource'] : [];
        // Konu ve mağaza İMZALI gövdeden okunur. Başlıklar imzanın dışında:
        // eski, geçerli bir gövde başka mağaza/konu başlığıyla yeniden
        // gönderilip başka mağazanın verisi sildirilemesin. Başlık varsa
        // gövdeyle aynı olmak zorunda.
        $topic = is_string($body['topic'] ?? null) ? $body['topic'] : '';
        $shop = is_string($body['shop_domain'] ?? null) ? mb_strtolower(trim($body['shop_domain'])) : '';

        $headerTopic = $this->header($request, 'X-Peaksite-Topic');
        $headerShop = $this->header($request, 'X-Peaksite-Shop-Domain');

        if ($topic === '' || $shop === ''
            || ($headerTopic !== null && ! hash_equals($topic, $headerTopic))
            || ($headerShop !== null && ! hash_equals($shop, mb_strtolower(trim($headerShop))))) {
            Log::warning('peaksite.compliance.envelope_mismatch');

            return response()->noContent(401);
        }

        // Bütün mağazaların gövdesi aynı uygulama sırrıyla imzalanır; mağaza
        // başlıktan bulunur: kalıcı `{slug}.peaksite.io` ya da vitrin adresi.
        $connectionIds = $shop === '' ? [] : TenantContext::runAsSystem(fn (): array => ChannelConnection::query()
            ->where('channel_type_code', 'peaksite')
            ->where(fn ($q) => $q->where('external_account_id', $shop)
                ->orWhere('settings->'.PeaksiteAdapter::STOREFRONT_HOST_KEY, $shop))
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());

        Log::info('peaksite.compliance.received', ['topic' => $topic, 'shop' => $shop, 'connections' => count($connectionIds)]);

        if ($connectionIds === []) {
            return response()->noContent(200);   // mağaza bizde yok: tutulan veri de yok
        }

        match ($topic) {
            'customers/redact' => app(RedactChannelOrders::class)->run(
                $connectionIds,
                array_values(array_map('strval', array_filter((array) ($resource['orders_to_redact'] ?? []), 'is_scalar'))),
            ),
            'shop/redact' => $this->redactShop($connectionIds),
            default => null,   // customers/data_request: kayıt yeterli
        };

        return response()->noContent(200);
    }

    /** @param  list<string>  $connectionIds */
    private function redactShop(array $connectionIds): void
    {
        app(RedactChannelOrders::class)->run($connectionIds, null);

        TenantContext::runAsSystem(function () use ($connectionIds): void {
            foreach (ChannelConnection::query()->whereIn('id', $connectionIds)->get() as $connection) {
                app(RevokeChannelAccess::class)->run($connection, 'Peaksite mağaza verisinin silinmesini istedi (shop/redact).');
            }
        });
    }

    private function header(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
