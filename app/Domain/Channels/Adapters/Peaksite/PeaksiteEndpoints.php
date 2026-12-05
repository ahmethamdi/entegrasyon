<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

/**
 * Peaksite Admin API uç noktaları — TEK KAYNAK.
 *
 * Sürüm SABİTTİR (ShopifyEndpoints gerekçesi): sürümsüz istek atılmaz.
 * Peaksite sürümleri devs.peaksite.io/api/surumler'de; yükseltmede
 * `PeaksiteEndpointContractTest` beklenen metni de değişir.
 */
final class PeaksiteEndpoints
{
    public const API_VERSION = '2027-01';

    /** `https://{slug}.peaksite.io/admin/api/2027-01/graphql` */
    public static function graphql(string $shop): string
    {
        return PeaksiteAuth::base($shop).'/admin/api/'.self::API_VERSION.'/graphql';
    }
}
