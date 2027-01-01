<?php

declare(strict_types=1);

namespace App\Domain\Invoicing\Support;

use App\Domain\Invoicing\Contracts\InvoiceProvider;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Invoicing\Providers\Logo\LogoInvoiceProvider;
use App\Domain\Invoicing\Providers\Mikro\MikroInvoiceProvider;
use App\Domain\Invoicing\Providers\Nilvera\NilveraClient;
use App\Domain\Invoicing\Providers\Nilvera\NilveraInvoiceProvider;
use App\Domain\Invoicing\Providers\Parasut\ParasutClient;
use App\Domain\Invoicing\Providers\Parasut\ParasutInvoiceProvider;
use App\Domain\Invoicing\Providers\Uyumsoft\UyumsoftClient;
use App\Domain\Invoicing\Providers\Uyumsoft\UyumsoftInvoiceProvider;
use RuntimeException;

/**
 * Hesabın entegratörü — her çağrıda YENİ nesne (`AdapterRegistry` kuralı:
 * önbelleklenseydi bir kiracının token'ı başka kiracının işine sızabilirdi).
 */
class InvoiceProviders
{
    public function for(InvoiceAccount $account): InvoiceProvider
    {
        return match ($account->provider) {
            InvoiceAccount::PROVIDER_PARASUT => new ParasutInvoiceProvider(
                new ParasutClient($account),
                $account->setting(InvoiceAccount::SETTING_SERIES),
            ),
            InvoiceAccount::PROVIDER_NILVERA => new NilveraInvoiceProvider(
                new NilveraClient($account),
                $account->setting(InvoiceAccount::SETTING_SERIES),
            ),
            InvoiceAccount::PROVIDER_UYUMSOFT => new UyumsoftInvoiceProvider(new UyumsoftClient($account)),
            InvoiceAccount::PROVIDER_LOGO => new LogoInvoiceProvider(app(ErpEndpoint::class), $account),
            InvoiceAccount::PROVIDER_MIKRO => new MikroInvoiceProvider(app(ErpEndpoint::class), $account),
            default => throw new RuntimeException("Bilinmeyen fatura entegratörü: {$account->provider}"),
        };
    }
}
