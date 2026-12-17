<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adaptörü olmayan "yakında" kanalı (JTL-Wawi, 17 Ara 2026).
 *
 * Kanal sitede "Yakında" listesinde görünür ama kodu yoktur. Uydurma bir
 * sınıf adı yazmak `ChannelCertificationContractTest`'in "hayalet kanal"
 * korumasını bozardı; o test zaten `adapter_class` NULL olan satırları
 * dışarıda bırakır. Kanal kapalı doğar, bağlantı açılamaz → adaptör
 * çözülmeye çalışılmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_types', function (Blueprint $table): void {
            $table->string('adapter_class')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('channel_types', function (Blueprint $table): void {
            $table->string('adapter_class')->nullable(false)->change();
        });
    }
};
