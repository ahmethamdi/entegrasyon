<?php

declare(strict_types=1);

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Hesabı getiren ortak platformu işaretler (`peaksite`) — plan fiyatındaki
 * ortaklık indiriminin tek kaynağı (`PartnerDiscount`).
 *
 * İLK İŞARET KALIR: başka bir ortaktan ikinci kurulum işareti EZMEZ; aynı
 * ortaktan tekrar kurulum hiçbir şey değiştirmez.
 *
 * YALNIZ DOĞRULANMIŞ KURULUM ÇAĞIRIR (imzalı açılış + OAuth + bağlantı);
 * URL parametresi buraya ulaşamaz.
 */
final class RecordTenantReferral
{
    public function run(Tenant $tenant, string $partner): bool
    {
        if ($tenant->referral_partner !== null) {
            return false;
        }

        $tenant->forceFill([
            'referral_partner' => $partner,
            'referred_at' => now(),
        ])->save();

        Log::info('tenant.referral_recorded', ['tenant' => $tenant->id, 'partner' => $partner]);

        return true;
    }
}
