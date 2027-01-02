<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Temu;

use App\Domain\Sync\Enums\ErrorClass;
use RuntimeException;

/**
 * Temu'nun HTTP 200 içinde döndürdüğü hata (`success: false`).
 *
 * Kodlar ortak hata tablosundan ve işlem sayfalarından
 * (`docs/TEMU-API-NOTLARI.md`).
 */
final class TemuApiError extends RuntimeException
{
    /** Tutar henüz hesaplanmadı — sonra sorulur. */
    public const AMOUNT_NOT_READY = 140020008;

    /** Paket zaten kargolanmış. */
    public const ALREADY_SHIPPED = 120012004;

    /** İmza, uygulama anahtarı ve token hataları: yeniden deneme düzeltmez. */
    private const AUTHENTICATION = [
        3000001, 3000020, 3000022, 3000026, 3000028,
        3000030, 3000031, 3000032, 3000033, 3000034, 5000003,
    ];

    private const RATE_LIMITED = [4000004, 150011131];

    /** 3000011/12 zaman damgası sapmasıdır: anahtar doğrudur, kimlik hatası değil. */
    private const TEMPORARY = [2000000, 3000011, 3000012, 4000000, 7000000, 130010000, 150010002, 150010005, self::AMOUNT_NOT_READY];

    public function __construct(string $message, public readonly int $errorCode, public readonly string $type = '')
    {
        parent::__construct($message);
    }

    /**
     * "Bu API'ye yetkin yok" (3000021, 3000027, 5000000) BİLEREK doğrulama
     * hatasıdır: kimlik hatası sayılsaydı devre süresiz açılır ve izni
     * beyaz listeye bağlı fiyat API'si yüzünden stok da dururdu.
     */
    public function errorClass(): ErrorClass
    {
        return match (true) {
            in_array($this->errorCode, self::AUTHENTICATION, true) => ErrorClass::AUTHENTICATION,
            in_array($this->errorCode, self::RATE_LIMITED, true) => ErrorClass::RATE_LIMITED,
            in_array($this->errorCode, self::TEMPORARY, true) => ErrorClass::SERVER_ERROR,
            default => ErrorClass::VALIDATION,
        };
    }
}
