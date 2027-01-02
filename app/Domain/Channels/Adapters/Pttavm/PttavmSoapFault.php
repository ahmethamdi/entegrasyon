<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Pttavm;

use RuntimeException;

/**
 * PttAVM SOAP hatası: `Fault`, okunamayan gövde ya da beklenen sonucun olmaması.
 *
 * Servis bir WCF servisidir ve kimlik reddini HTTP 500 + Fault olarak döner;
 * yalnız HTTP durumuna bakan kod bunu geçici sunucu hatası sayar ve yanlış
 * şifreyi sonsuza kadar yeniden denerdi.
 */
final class PttavmSoapFault extends RuntimeException
{
    public const UNREADABLE = 'Unreadable';

    public function __construct(string $message, public readonly string $faultCode = '')
    {
        parent::__construct($message);
    }

    /** Kimlik reddi mi? WS-Security'nin standart Fault kodlarından okunur. */
    public function isAuthentication(): bool
    {
        $code = strtolower($this->faultCode);

        foreach (['failedauthentication', 'invalidsecurity', 'invalidsecuritytoken', 'failedcheck'] as $known) {
            if (str_contains($code, $known)) {
                return true;
            }
        }

        return false;
    }
}
