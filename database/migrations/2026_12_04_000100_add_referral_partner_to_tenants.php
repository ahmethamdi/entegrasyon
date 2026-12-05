<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ortaklık kaynağı (4 Ara 2026) — hesabı getiren platform (`peaksite`).
 * Plan fiyatındaki ortaklık indirimi bu kolondan okunur
 * (`PartnerDiscount`). Yalnız ekleme, nullable: eski kod kolonu okumaz,
 * var olan hesaplar NULL kalır (indirim yok).
 *
 * İŞARETİ YALNIZ İMZASI DOĞRULANMIŞ KURULUM KOYAR
 * (`PeaksiteInstallController::finish`); `?ref=` gibi URL parametresi
 * DEĞİL — herkes yazabilir ve indirim bedavaya dağılırdı.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('referral_partner', 32)->nullable();
            $table->timestamp('referred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['referral_partner', 'referred_at']);
        });
    }
};
