<?php

declare(strict_types=1);

namespace App\Domain\Invoicing\Support;

use App\Domain\Catalog\Models\ExchangeRate;
use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Sync\Enums\ErrorClass;

/**
 * Döviz faturasının kuru — TCMB döviz ALIŞ (VUK 280), bütün e-belge
 * entegratörleri için TEK yer.
 */
final class TcmbInvoiceRate
{
    /**
     * Bülten yoksa fatura KESİLMEZ: kursuz döviz faturası GİB'de hatalı
     * tutar demektir; tahmini kurla kesmek resmî belgeyi bozardı.
     *
     * @throws InvoiceProviderException
     */
    public static function for(string $currency): float
    {
        $rate = ExchangeRate::query()
            ->where('source', ExchangeRate::SOURCE_TCMB)
            ->where('currency', $currency)
            ->whereNotNull('forex_buying')
            ->whereDate('rate_date', '<=', now('Europe/Istanbul')->toDateString())
            ->orderByDesc('rate_date')
            ->first();

        if ($rate === null) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, "{$currency} için TCMB kuru yok; döviz faturası kesilemedi.");
        }

        return round((float) $rate->forex_buying / max($rate->unit, 1), 6);
    }
}
