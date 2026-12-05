<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use App\Domain\Channels\Contracts\CarriesRetryAfter;
use RuntimeException;

/**
 * Peaksite GraphQL yanıtı 200 döndü ama İŞ BAŞARISIZ — `errors` (taşıma /
 * şema) ya da `userErrors` (iş kuralı). Gerekçe `ShopifyGraphqlException`
 * ile aynı: GraphQL'de her şey 200'dür ve `throw()` bunları görmez.
 *
 * Shopify'dan farkı: Peaksite maliyet aşımında 429 + `Retry-After` döner
 * (HTTP katmanı yakalar); gövdede yalnız `THROTTLED` kodu GEÇİCİDİR.
 */
final class PeaksiteGraphqlException extends RuntimeException implements CarriesRetryAfter
{
    public const THROTTLED = 'THROTTLED';

    public const INTERNAL_SERVER_ERROR = 'INTERNAL_SERVER_ERROR';

    /** Yetki yok (kapsam verilmemiş) — anahtar yenilenmeden düzelmez. */
    public const ACCESS_DENIED = 'ACCESS_DENIED';

    /**
     * @param  list<array<string, mixed>>  $errors
     */
    public function __construct(
        public readonly string $operation,
        public readonly array $errors,
        public readonly bool $isUserError = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct(sprintf(
            'Peaksite GraphQL %s başarısız (%s): %s',
            $operation,
            $isUserError ? 'userErrors' : 'errors',
            self::summarize($errors),
        ));
    }

    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfter;
    }

    public function hasCode(string $code): bool
    {
        if ($this->isUserError) {
            return false;
        }

        foreach ($this->errors as $error) {
            if (($error['extensions']['code'] ?? null) === $code) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array<string, mixed>>  $errors */
    private static function summarize(array $errors): string
    {
        $messages = [];

        foreach ($errors as $error) {
            $message = $error['message'] ?? null;

            if (! is_string($message) || $message === '') {
                continue;
            }

            $field = $error['field'] ?? null;

            $messages[] = is_array($field) && $field !== []
                ? implode('.', array_map('strval', $field)).': '.$message
                : $message;
        }

        return $messages === [] ? '(mesaj yok)' : implode(' · ', $messages);
    }
}
