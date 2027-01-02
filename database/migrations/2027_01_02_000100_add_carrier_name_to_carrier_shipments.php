<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toplayıcı (Geliver) gönderisinde paketi GERÇEKTEN taşıyan firma.
 *
 * `provider` bağlandığımız hesaptır ("geliver"); kanala ve müşteriye ise
 * taşıyan firma (Sürat, Aras …) bildirilir. Diğer firmalarda NULL kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_shipments', function (Blueprint $table): void {
            $table->string('carrier_name', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('carrier_shipments', function (Blueprint $table): void {
            $table->dropColumn('carrier_name');
        });
    }
};
