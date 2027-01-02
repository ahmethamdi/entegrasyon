<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domain\Channels\Adapters\Temu\TemuAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;

/**
 * Sahte Temu: tek uç nokta, yanıt `type` alanına göre `$temu` dizisinden.
 *
 * Değer `result` dizisi, `[hata kodu, mesaj]` taşıyan `temuError()` ya da
 * isteği alan kapanıştır. Tanımsız işlem testi düşürür.
 */
trait FakesTemu
{
    /** @var array<string, mixed> */
    protected array $temu = [];

    /** @var list<array<string, mixed>> */
    protected array $temuSent = [];

    protected function fakeTemu(): void
    {
        Http::fake(function (Request $request) {
            $body = json_decode($request->body(), true);
            $this->temuSent[] = $body + ['_url' => $request->url()];
            $answer = $this->temu[$body['type']] ?? null;
            $answer = $answer instanceof \Closure ? $answer($body) : $answer;

            if ($answer === null) {
                return Http::response('beklenmeyen işlem: '.$body['type'], 599);
            }

            if (! is_array($answer)) {
                return $answer;
            }

            return Http::response(isset($answer['_error'])
                ? ['success' => false, 'errorCode' => $answer['_error'], 'errorMsg' => $answer['_message'], 'requestId' => 'r']
                : ['success' => true, 'errorCode' => 1000000, 'errorMsg' => '', 'result' => $answer, 'requestId' => 'r']);
        });
    }

    /** @return array<string, mixed> */
    protected function temuError(int $code, string $message = 'Temu hatası'): array
    {
        return ['_error' => $code, '_message' => $message];
    }

    /** @return list<array<string, mixed>> */
    protected function temuCalls(string $type): array
    {
        return array_values(array_filter($this->temuSent, static fn (array $b): bool => $b['type'] === $type));
    }

    /** @param array<string, mixed> $settings */
    protected function temuConnection(Tenant $tenant, array $settings = []): ChannelConnection
    {
        TenantContext::runAsSystem(function (): void {
            (new ChannelTypeSeeder)->run();
            ChannelType::query()->where('code', 'temu')->update(['is_active' => true]);
        });

        return TenantContext::runFor($tenant->id, function () use ($settings): ChannelConnection {
            $mall = (string) random_int(10 ** 11, 10 ** 12);
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'temu',
                'external_account_id' => $mall,
                'status' => 'active',
                'connected_at' => now()->subDays(30),
                'settings' => [TemuAdapter::MALL_ID_KEY => $mall, TemuAdapter::COUNTRY_KEY => 'TR', ...$settings],
            ]);

            app(CredentialVault::class)->store($connection, [
                TemuAdapter::APP_KEY_SECRET => 'temu-app-key-1',
                TemuAdapter::APP_SECRET_SECRET => 'temu-app-secret-1',
                TemuAdapter::TOKEN_SECRET => 'temu-token-gizli-1',
            ]);

            return $connection->fresh(['channelType']);
        });
    }

    protected function temuAdapter(ChannelConnection $connection): TemuAdapter
    {
        $adapter = TenantContext::runAsSystem(fn () => (new AdapterRegistry)->for($connection));
        Assert::assertInstanceOf(TemuAdapter::class, $adapter);

        return $adapter;
    }
}
