<?php
declare(strict_types=1);

// Minimal .env loader (real environment variables always win).
// On cPanel put .env one level above public_html if possible; on Railway use Variables.
(function (): void {
    foreach ([dirname(__DIR__) . '/.env', dirname(__DIR__, 2) . '/.env'] as $file) {
        if (!is_file($file)) continue;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k); $v = trim($v, " \t\"'");
            if ($k !== '' && getenv($k) === false) putenv("$k=$v");
        }
        break;
    }
})();

function env(string $key, string $default = ''): string {
    $v = getenv($key);
    return $v === false ? $default : $v;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $url = env('DATABASE_URL');
    if ($url !== '') {
        $p = parse_url($url);
        if ($p === false || empty($p['host'])) throw new RuntimeException('DATABASE_URL نامعتبر است');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s',
            $p['host'], $p['port'] ?? 5432, ltrim($p['path'] ?? '', '/'));
        $user = urldecode($p['user'] ?? ''); $pass = urldecode($p['pass'] ?? '');
        if (str_contains($url, 'sslmode=require')) $dsn .= ';sslmode=require';
    } else {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s',
            env('DB_HOST', '127.0.0.1'), env('DB_PORT', '5432'), env('DB_NAME', 'telegram_services'));
        $user = env('DB_USER', 'postgres'); $pass = env('DB_PASS', '');
    }
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

require __DIR__ . '/security.php';

function audit(PDO $pdo, string $action, string $entity = '', string $entityId = '', array $details = [], ?int $actorId = null): void {
    // Secrets never reach the audit log, even if a caller passes them by mistake.
    $details = redact_sensitive($details);
    $pdo->prepare('INSERT INTO audit_log(actor_id,action,entity,entity_id,details,ip) VALUES (?,?,?,?,?::jsonb,?)')
        ->execute([$actorId, $action, $entity, $entityId,
            json_encode($details, JSON_UNESCAPED_UNICODE), $_SERVER['REMOTE_ADDR'] ?? '']);
}

class ShopException extends RuntimeException {
    public function __construct(string $msg, public string $errCode = 'error', public int $http = 400) {
        parent::__construct($msg);
    }
}

require __DIR__ . '/providers.php';
require __DIR__ . '/gift_account.php';

/**
 * Atomic wallet movement. Conditional UPDATE guards the balance, the ledger
 * idempotency key guards replays. Caller must already be in a transaction
 * when combining with order changes.
 */
function wallet_move(PDO $pdo, int $userId, int $signedAmount, string $kind, string $idemKey, ?int $orderId = null, string $note = ''): array {
    $st = $pdo->prepare('SELECT * FROM wallet_ledger WHERE idempotency_key=?');
    $st->execute([$idemKey]);
    if ($row = $st->fetch()) return $row; // replay: no second movement

    $st = $pdo->prepare('SELECT wallet_balance FROM users WHERE id=? FOR UPDATE');
    $st->execute([$userId]);
    $user = $st->fetch();
    if (!$user) throw new ShopException('کاربر پیدا نشد', 'user_not_found', 404);
    $before = (int)$user['wallet_balance'];
    $after = $before + $signedAmount;
    if ($after < 0) throw new ShopException('موجودی کیف پول کافی نیست', 'insufficient_balance', 402);

    $upd = $pdo->prepare('UPDATE users SET wallet_balance=?, updated_at=now() WHERE id=? AND wallet_balance=?');
    $upd->execute([$after, $userId, $before]);
    if ($upd->rowCount() !== 1) throw new ShopException('تعارض هم‌زمانی موجودی؛ دوباره تلاش کن', 'balance_conflict', 409);

    $pdo->prepare('INSERT INTO wallet_ledger(user_id,order_id,kind,amount_toman,balance_before,balance_after,idempotency_key,note)
                   VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$userId, $orderId, $kind, $signedAmount, $before, $after, $idemKey, $note]);
    $st = $pdo->prepare('SELECT * FROM wallet_ledger WHERE idempotency_key=?');
    $st->execute([$idemKey]);
    return $st->fetch();
}

/**
 * Create an order at the SERVER price and debit the wallet atomically.
 * If the provider is not connected / service disabled, reject BEFORE any debit:
 * no money moves and nothing is delivered by mistake.
 */
function create_order(PDO $pdo, int $userId, string $serviceCode, int $qty, string $target, string $idemKey, array $payload = []): array {
    if ($idemKey === '' || strlen($idemKey) > 128) throw new ShopException('Idempotency-Key لازم است', 'idempotency_required');
    if (strlen($target) > 255) throw new ShopException('مقصد سفارش طولانی است', 'target_too_long');
    $payload = redact_sensitive($payload); // provider secrets never stored on orders
    if (strlen((string)json_encode($payload)) > 4096) throw new ShopException('داده سفارش بزرگ است', 'payload_too_large');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM orders WHERE idempotency_key=?');
        $st->execute([$idemKey]);
        if ($row = $st->fetch()) { $pdo->commit(); return $row; } // replay = same order

        $st = $pdo->prepare('SELECT * FROM services WHERE code=? FOR SHARE');
        $st->execute([$serviceCode]);
        $svc = $st->fetch();
        if (!$svc) throw new ShopException('خدمت پیدا نشد', 'service_not_found', 404);
        if (!service_ready($svc)) {
            throw new ShopException('این خدمت هنوز متصل نیست؛ پولی کم نشد', 'provider_not_connected', 503);
        }
        if ($qty < (int)$svc['min_qty'] || $qty > (int)$svc['max_qty']) {
            throw new ShopException('تعداد خارج از بازه مجاز است', 'qty_out_of_range');
        }
        $total = (int)$svc['price_toman'] * $qty; // server price only; client amount ignored

        // Lock the user row BEFORE inserting the order (FK share lock) so
        // parallel purchases queue instead of deadlocking on the wallet.
        $st = $pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
        $st->execute([$userId]);
        if (!$st->fetch()) throw new ShopException('کاربر پیدا نشد', 'user_not_found', 404);

        $pdo->prepare('INSERT INTO orders(user_id,service_id,quantity,unit_price_toman,total_toman,target,payload,idempotency_key)
                       VALUES (?,?,?,?,?,?,?::jsonb,?)')
            ->execute([$userId, $svc['id'], $qty, $svc['price_toman'], $total, $target,
                json_encode($payload, JSON_UNESCAPED_UNICODE), $idemKey]);
        $orderId = (int)$pdo->lastInsertId();
        wallet_move($pdo, $userId, -$total, 'purchase', 'order:' . $idemKey, $orderId, $svc['title_fa']);
        audit($pdo, 'order.created', 'order', (string)$orderId, ['service' => $serviceCode, 'qty' => $qty, 'total' => $total]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare('SELECT * FROM orders WHERE idempotency_key=?');
    $st->execute([$idemKey]);
    return $st->fetch();
}

/** Refund exactly once: status guard + ledger idempotency, in one transaction. */
function refund_order(PDO $pdo, int $orderId, string $reason): bool {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE orders SET status='refunded', failure_reason=?, updated_at=now()
                             WHERE id=? AND status IN ('pending_delivery','delivering','failed') RETURNING *");
        $st->execute([$reason, $orderId]);
        $order = $st->fetch();
        if (!$order) { $pdo->commit(); return false; } // already delivered/refunded
        wallet_move($pdo, (int)$order['user_id'], (int)$order['total_toman'], 'refund',
            'refund:order:' . $orderId, $orderId, $reason);
        audit($pdo, 'order.refunded', 'order', (string)$orderId, ['reason' => $reason]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Provider adapters + env registry live in providers.php (loaded above).
