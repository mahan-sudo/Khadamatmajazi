<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Delivery worker: claim pending orders one by one and deliver via provider.
// deliver_order() claims atomically (pending -> delivering), so parallel
// workers never call a provider twice for one order. Definite provider
// rejection refunds exactly once; unknown outcome is parked WITHOUT refund
// for manual checking.
//
// Railway: the container starts `php bin/worker.php --loop` by itself next
// to Apache — no separate cron/worker service and no manual command.
// cPanel: run without --loop from Cron every minute, as before.

function worker_once(PDO $pdo, callable $log): int {
    $ids = $pdo->query("SELECT id FROM orders WHERE status='pending_delivery' ORDER BY id LIMIT 20")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $result = deliver_order($pdo, (int)$id);
        $log("سفارش $id: $result");
    }
    return count($ids);
}

$loop = in_array('--loop', $argv ?? [], true);
if (!$loop) {
    $n = worker_once(db(), fn(string $line) => fwrite(STDOUT, "$line\n"));
    if ($n === 0) echo "سفارش در انتظاری نیست.\n";
    exit(0);
}

$interval = max(1, min(60, (int)env('WORKER_INTERVAL_SECONDS', '10')));
fwrite(STDOUT, "[worker] ورکر تحویل خودکار شروع شد (هر {$interval} ثانیه بررسی می‌کند).\n");
$lastHeal = 0;
while (true) {
    try {
        $pdo = db();
        // Self-heal: if the database was down during container startup (or
        // the webhook failed), retry the whole automatic startup at most
        // once a minute until everything is connected. No manual step.
        $webhook = null;
        try {
            $st = $pdo->prepare("SELECT value FROM settings WHERE key='webhook_status'");
            $st->execute();
            $webhook = $st->fetch()['value'] ?? null;
        } catch (Throwable $e) {
            $webhook = null; // tables not created yet
        }
        if ($webhook !== 'connected' && time() - $lastHeal >= 60) {
            $lastHeal = time();
            auto_startup(
                fn(string $line) => fwrite(STDOUT, "[startup] $line\n"),
                null,
                ['db_attempts' => 1, 'db_sleep' => 0, 'tg_attempts' => 1, 'tg_sleep' => 0]
            );
            $pdo = db();
        }
        settings_set($pdo, 'worker_heartbeat_at', date('c'));
        worker_once($pdo, fn(string $line) => fwrite(STDOUT, "[worker] $line\n"));
    } catch (Throwable $e) {
        fwrite(STDERR, '[worker] خطا: ' . $e->getMessage() . " — دوباره تلاش می‌کنم.\n");
        db(true); // drop a possibly dead connection; reconnect next round
    }
    sleep($interval);
}
