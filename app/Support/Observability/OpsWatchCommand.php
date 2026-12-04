<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * S7 · işletme izleme turu. Zamanlaması routes/console.php (5 dk).
 */
final class OpsWatchCommand extends Command
{
    protected $signature = 'ops:watch';

    protected $description = 'Kuyruk, devre kesici, 429 ve ölü işlemleri canlı ölçer; eşik aşımını 34Devs\'e bildirir (S7)';

    public function handle(OpsWatch $watch): int
    {
        $result = $watch->run();

        // Zamanlayıcının nabzı: yönetim · sistem sağlığı ekranı bu zamana bakar.
        Cache::forever(SystemHealth::WATCH_LAST_RUN_KEY, now()->getTimestamp());

        $this->line(sprintf('bulgu: %d · gönderildi: %d', $result['found'], $result['sent']));

        return self::SUCCESS;
    }
}
