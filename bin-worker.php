<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Delivery worker: claim pending orders one by one and deliver via provider.
// deliver_order() claims atomically (pending -> delivering), so parallel
// workers never call a provider twice for one order. Definite provider
// rejection refunds exactly once; unknown outcome is parked WITHOUT refund
// for manual checking. Run from cron every minute (cPanel) or as a Railway
// worker/cron service.
$pdo = db();
$ids = $pdo->query("SELECT id FROM orders WHERE status='pending_delivery' ORDER BY id LIMIT 20")
    ->fetchAll(PDO::FETCH_COLUMN);
if (!$ids) { echo "سفارش در انتظاری نیست.\n"; exit; }
foreach ($ids as $id) {
    $result = deliver_order($pdo, (int)$id);
    echo "سفارش $id: $result\n";
}
