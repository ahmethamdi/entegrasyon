<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yönetim girişi için iki adımlı doğrulama (TOTP) ve yönetim denetim kaydı.
 *
 * `users.two_factor_secret` şemada başından beri vardı ama kullanılmıyordu;
 * artık `encrypted` cast ile ŞİFRELİ yazılır. Eklenenler:
 *   - `two_factor_confirmed_at`: kurulum ilk doğru kodla onaylanınca dolar;
 *     boşsa sır yarım kalmış bir kurulumdur ve girişte kullanılmaz.
 *   - `two_factor_recovery_codes`: tek kullanımlık kurtarma kodlarının
 *     ÖZETLERİ (şifreli JSON). Kodun kendisi yalnız bir kez gösterilir.
 *
 * `admin_audit_logs` kiracısızdır: `audit_logs.tenant_id` zorunlu olduğu için
 * platform yöneticisinin girişleri ve işlemleri ayrı tabloda tutulur.
 *
 * Geriye uyumlu: yalnız nullable kolon ve yeni tablo (deploy.sh kuralı).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });

        // Eski kolon string(255); şifreli değer bu sınırı aşar.
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable()->change();
        });

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Kullanıcı silinse de kayıt kalır; bu yüzden yabancı anahtar YOK
            // ve e-posta ayrıca saklanır.
            $table->uuid('user_id')->nullable();
            $table->string('email')->nullable();
            $table->string('action');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 300)->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestamp('occurred_at')->useCurrent();

            $table->index('occurred_at');
            $table->index(['action', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
    }
};
