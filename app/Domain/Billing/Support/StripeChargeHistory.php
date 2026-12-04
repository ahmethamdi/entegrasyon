<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Throwable;

/**
 * Yönetim ekranı için Stripe tahsilat geçmişi — YALNIZ OKUR.
 *
 * Stripe hesabı 34Devs'in ortak hesabıdır; başka işlerin ödemeleri de
 * oradadır. Bu yüzden hesabın bütün tahsilatları değil, yalnız 34Pazar
 * kiracılarının müşteri kimlikleri (`tenants.billing_customer_ref`)
 * üzerinden okunur.
 *
 * Sonuç 5 dakika önbellekte tutulur: ekran her açıldığında müşteri başına
 * bir Stripe isteği atılmasın. Stripe'a ulaşılamazsa ekran çökmez, hata
 * metni döner.
 */
class StripeChargeHistory
{
    private const PER_CUSTOMER = 20;

    public function isConfigured(): bool
    {
        return filled(config('entegrasyon.stripe.secret'));
    }

    /**
     * @param  array<string, string>  $customers  müşteri kimliği → kiracı kimliği
     * @return array{charges: list<array<string, mixed>>, error: ?string, fetchedAt: string}
     */
    public function forCustomers(array $customers): array
    {
        ksort($customers);
        $key = 'yonetim:stripe-charges:'.md5((string) json_encode($customers));

        // Önbellek dizi tutar; Redis'te tip sorunu yok (sayı değil, serileştirilmiş dizi).
        return Cache::remember($key, 300, fn (): array => $this->fetch($customers));
    }

    /**
     * @param  array<string, string>  $customers
     * @return array{charges: list<array<string, mixed>>, error: ?string, fetchedAt: string}
     */
    protected function fetch(array $customers): array
    {
        $charges = [];
        $error = null;

        try {
            $client = new StripeClient((string) config('entegrasyon.stripe.secret'));

            foreach ($customers as $customer => $tenantId) {
                foreach ($client->charges->all(['customer' => $customer, 'limit' => self::PER_CUSTOMER])->data as $c) {
                    $charges[] = [
                        'id' => (string) $c->id,
                        'tenantId' => $tenantId,
                        'customer' => $customer,
                        'amount' => round(((int) $c->amount) / 100, 2),
                        'refunded' => round(((int) ($c->amount_refunded ?? 0)) / 100, 2),
                        'currency' => mb_strtoupper((string) $c->currency),
                        'status' => (string) $c->status,
                        'paid' => (bool) ($c->paid ?? false),
                        'failureMessage' => $c->failure_message ?? null,
                        'description' => $c->description ?? null,
                        'receiptUrl' => $c->receipt_url ?? null,
                        'createdAt' => Carbon::createFromTimestamp((int) $c->created)->toIso8601String(),
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::warning('yonetim.stripe_charges_failed', ['error' => $e->getMessage()]);
            $error = mb_substr($e->getMessage(), 0, 240);
        }

        usort($charges, fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));

        return ['charges' => $charges, 'error' => $error, 'fetchedAt' => now()->toIso8601String()];
    }
}
