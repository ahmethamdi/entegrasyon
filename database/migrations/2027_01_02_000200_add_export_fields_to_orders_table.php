<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yurt dışı siparişin türü ve ülkesi — fatura uyarısı bunlara bakar.
 *
 * `export_type`: `ExportType` değeri; NULL = yurt içi ya da bilinmiyor.
 * `destination_country`: ISO 3166-1 alfa-2; NULL = kanal bildirmedi.
 * Eski satırlar NULL kalır, geriye dönük doldurma yok.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('export_type', 32)->nullable();
            $table->char('destination_country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['export_type', 'destination_country']);
        });
    }
};
