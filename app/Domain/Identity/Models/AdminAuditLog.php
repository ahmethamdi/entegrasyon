<?php

declare(strict_types=1);

namespace App\Domain\Identity\Models;

use App\Support\Uuid\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Platform yönetiminin denetim kaydı (kiracısız): giriş, başarısız deneme,
 * iki adımlı doğrulama kurulumu, kurtarma kodu kullanımı ve yönetim işlemleri.
 *
 * Yalnız EKLENİR; güncelleme ve silme yolu yoktur.
 */
final class AdminAuditLog extends Model
{
    use HasUuidV7;

    public const LOGIN_FAILED = 'login.failed';

    public const LOGIN_REJECTED = 'login.rejected_not_admin';

    public const TWO_FACTOR_ENABLED = 'two_factor.enabled';

    public const TWO_FACTOR_PASSED = 'two_factor.passed';

    public const TWO_FACTOR_FAILED = 'two_factor.failed';

    public const RECOVERY_CODE_USED = 'two_factor.recovery_code_used';

    public const LOGOUT = 'logout';

    public const PLAN_ASSIGNED = 'tenant.plan_assigned';

    public const PLAN_CREATED = 'plan.created';

    public const REFUND_ISSUED = 'tenant.refund_issued';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /** @param array<string, mixed> $meta */
    public static function record(string $action, Request $request, ?User $user = null, ?string $email = null, array $meta = []): self
    {
        return self::query()->create([
            'user_id' => $user?->id,
            'email' => $user?->email ?? ($email === null ? null : mb_strtolower(mb_substr($email, 0, 255))),
            'action' => $action,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 300),
            'meta' => $meta === [] ? null : $meta,
            'occurred_at' => now(),
        ]);
    }
}
