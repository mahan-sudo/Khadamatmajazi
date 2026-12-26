<?php
declare(strict_types=1);

// Visible deploy marker: shown in the bot /start message and on /health,
// so it is obvious whether Railway is running the new code or an old
// deployment. Bump it whenever the bot menu changes.
const APP_VERSION = '2.1';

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

function db(bool $reset = false): PDO {
    if ($reset) $GLOBALS['__blu_pdo'] = null;
    $pdo = $GLOBALS['__blu_pdo'] ?? null;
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
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $GLOBALS['__blu_pdo'] = $pdo;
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

// ---------------------------------------------------------------------------
// Automatic startup (Railway): Mahan only sets Variables and deploys.
// The container entrypoint runs auto_startup() before Apache: it waits for
// PostgreSQL, runs the (idempotent) migration, creates/updates the initial
// admin from ADMIN_USERNAME/ADMIN_PASSWORD, and sets the Telegram webhook.
// The delivery worker is started by the same entrypoint in --loop mode.
// No shell command, cron service, or manual step is needed on Railway.
// Missing/invalid variables are reported by NAME only (never values) in the
// deploy log and on /health + /api/v1/health.
// ---------------------------------------------------------------------------

/** Public https base URL: PUBLIC_BASE_URL, else Railway's generated domain. */
function public_base_url(): string {
    $base = rtrim(trim(env('PUBLIC_BASE_URL')), '/');
    if (str_starts_with($base, 'https://')) return $base;
    $domain = trim(env('RAILWAY_PUBLIC_DOMAIN'));
    if ($domain !== '') return 'https://' . preg_replace('#^https?://#', '', rtrim($domain, '/'));
    return $base;
}

/**
 * Required variables for a full automatic run. Returns a list of
 * ['name' => ..., 'reason' => Persian explanation] for each missing/invalid
 * one. Provider keys are optional (those services stay off until connected).
 */
function env_problems(): array {
    $problems = [];
    $add = function (string $name, string $reason) use (&$problems): void {
        $problems[] = ['name' => $name, 'reason' => $reason];
    };
    if (env('DATABASE_URL') === ''
        && !(env('DB_HOST') !== '' && env('DB_NAME') !== '' && env('DB_USER') !== '')) {
        $add('DATABASE_URL', 'در Railway سرویس PostgreSQL را اضافه کن تا خودش ساخته شود؛ دستش نزن');
    }
    if (!preg_match('/^\d+:[A-Za-z0-9_-]{30,}$/', trim(env('BOT_TOKEN')))) {
        $add('BOT_TOKEN', 'توکن ربات از BotFather را فقط در Variables بگذار');
    }
    if (trim(env('TELEGRAM_WEBHOOK_SECRET')) === '') {
        $add('TELEGRAM_WEBHOOK_SECRET', 'یک رمز دلخواه خودت را بنویس؛ لازم نیست حفظش کنی، در Variables می‌ماند');
    }
    if (trim(env('BOT_API_KEY')) === '') {
        $add('BOT_API_KEY', 'یک رمز دلخواه خودت را بنویس؛ لازم نیست حفظش کنی، در Variables می‌ماند');
    }
    if (trim(env('DATA_ENCRYPTION_KEY')) === '') {
        $add('DATA_ENCRYPTION_KEY', 'یک رمز دلخواه خودت را بنویس و یک جای امن یادداشتش کن؛ لازم نیست حفظش کنی');
    }
    if (trim(env('BACKUP_ENCRYPTION_KEY')) === '') {
        $add('BACKUP_ENCRYPTION_KEY', 'یک رمز دلخواه دیگر بنویس (با رمز قبلی فرق داشته باشد) و یک جای امن یادداشتش کن');
    } elseif (env('DATA_ENCRYPTION_KEY') !== ''
        && hash_equals(env('DATA_ENCRYPTION_KEY'), env('BACKUP_ENCRYPTION_KEY'))) {
        $add('BACKUP_ENCRYPTION_KEY', 'باید با DATA_ENCRYPTION_KEY فرق داشته باشد');
    }
    if (trim(env('TOKEN_PEPPER')) === '') {
        $add('TOKEN_PEPPER', 'یک رمز دلخواه خودت را بنویس؛ لازم نیست حفظش کنی، در Variables می‌ماند');
    }
    if (trim(env('ADMIN_USERNAME')) === '') {
        $add('ADMIN_USERNAME', 'نام کاربری ورود به پنل ادمین، مثلاً mahan');
    }
    if (env('ADMIN_PASSWORD') === '') {
        $add('ADMIN_PASSWORD', 'رمز ورود به پنل ادمین؛ هر رمزی که خودت دوست داری');
    }
    if (!str_starts_with(public_base_url(), 'https://')) {
        $add('PUBLIC_BASE_URL', 'در Railway دکمه Generate Domain را بزن (خودش خوانده می‌شود) یا آدرس https را اینجا بگذار');
    }
    return $problems;
}

function settings_set(PDO $pdo, string $key, string $value): void {
    $pdo->prepare('INSERT INTO settings(key,value) VALUES (?,?)
                   ON CONFLICT(key) DO UPDATE SET value=EXCLUDED.value, updated_at=now()')
        ->execute([$key, $value]);
}

/** Idempotent migration: schema.sql is all IF NOT EXISTS / ON CONFLICT. */
function run_migration(PDO $pdo): void {
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
}

/**
 * Create/update the initial super admin from env. The panel password is
 * always ADMIN_PASSWORD, so changing that variable + redeploy resets it.
 * Returns the username, or null when the variables are not set.
 */
function ensure_admin(PDO $pdo): ?string {
    $u = trim(env('ADMIN_USERNAME'));
    $p = env('ADMIN_PASSWORD');
    if ($u === '' || $p === '') return null;
    $pdo->prepare("INSERT INTO admins(username,password_hash,role) VALUES (?,?, 'super_admin')
      ON CONFLICT(username) DO UPDATE SET password_hash=EXCLUDED.password_hash,
        role='super_admin', is_active=TRUE")
        ->execute([$u, password_hash($p, PASSWORD_ARGON2ID)]);
    return $u;
}

/**
 * Full automatic startup. $log(string) receives Persian progress lines.
 * $tg is injectable for tests; by default the real Telegram API is used.
 * Never throws: every failure is logged clearly and reported in the result,
 * so Apache still starts and /health can explain what is missing.
 */
function auto_startup(callable $log, ?callable $tg = null, array $opts = []): array {
    $dbAttempts = max(1, (int)($opts['db_attempts'] ?? 20));
    $dbSleep = max(0, (int)($opts['db_sleep'] ?? 2));
    $tgAttempts = max(1, (int)($opts['tg_attempts'] ?? 3));
    $tgSleep = max(0, (int)($opts['tg_sleep'] ?? 2));
    $problems = env_problems();
    $missing = array_column($problems, 'name');
    $log('🚀 راه‌اندازی خودکار شروع شد؛ هیچ دستوری لازم نیست.');
    foreach ($problems as $pr) {
        $log("⚠️ متغیر {$pr['name']} کم یا اشتباه است: {$pr['reason']}");
    }

    // 1) Wait for PostgreSQL (Railway may start it after the app).
    $pdo = null;
    for ($i = 1; $i <= $dbAttempts; $i++) {
        try { $pdo = db(true); $pdo->query('SELECT 1'); break; }
        catch (Throwable $e) {
            $pdo = null;
            if ($i === 1 || $i === $dbAttempts) {
                $log("⏳ منتظر دیتابیس PostgreSQL هستم (تلاش $i از $dbAttempts)…");
            }
            if ($i < $dbAttempts && $dbSleep > 0) sleep($dbSleep);
        }
    }
    if (!$pdo) {
        $log('❌ اتصال به دیتابیس برقرار نشد. در Railway سرویس PostgreSQL را اضافه کن و مطمئن شو DATABASE_URL در Variables هست، بعد دوباره Deploy بزن.');
        return ['ok' => false, 'db' => false, 'migrated' => false, 'admin' => null,
                'webhook' => 'not_configured', 'missing' => $missing, 'problems' => $problems];
    }
    $log('✅ دیتابیس وصل شد.');

    // 2) Migration + initial admin, serialized so parallel replicas agree.
    $admin = null;
    try {
        $pdo->exec('SELECT pg_advisory_lock(727272)');
        try {
            run_migration($pdo);
            $log('✅ جدول‌های دیتابیس ساخته/به‌روز شدند (migration خودکار).');
            $admin = ensure_admin($pdo);
            $log($admin !== null
                ? "✅ ادمین پنل آماده است (نام کاربری: {$admin}؛ رمز همان ADMIN_PASSWORD است)."
                : '⚠️ ادمین ساخته نشد؛ ADMIN_USERNAME و ADMIN_PASSWORD را در Variables بگذار و دوباره Deploy بزن.');
        } finally {
            $pdo->exec('SELECT pg_advisory_unlock(727272)');
        }
    } catch (Throwable $e) {
        $log('❌ ساخت جدول‌ها ناموفق بود: ' . $e->getMessage());
        return ['ok' => false, 'db' => true, 'migrated' => false, 'admin' => null,
                'webhook' => 'not_configured', 'missing' => $missing, 'problems' => $problems];
    }

    // 3) Telegram webhook (idempotent; pending updates are NOT dropped).
    $webhook = 'not_configured';
    $botUsername = '';
    $base = public_base_url();
    $secret = env('TELEGRAM_WEBHOOK_SECRET');
    if (preg_match('/^\d+:[A-Za-z0-9_-]{30,}$/', trim(env('BOT_TOKEN')))
        && trim($secret) !== '' && str_starts_with($base, 'https://')) {
        if ($tg === null) {
            require_once __DIR__ . '/bot.php';
            $tg = fn($m, $p) => tg_api($m, $p);
        }
        $lastError = '';
        for ($i = 1; $i <= $tgAttempts; $i++) {
            try {
                $me = $tg('getMe', []);
                $botUsername = (string)($me['username'] ?? '');
                $tg('setWebhook', [
                    'url' => $base . '/telegram/webhook',
                    'secret_token' => $secret,
                    'allowed_updates' => ['message', 'callback_query'],
                    'drop_pending_updates' => false,
                ]);
                $webhook = 'connected';
                $log('✅ وبهوک تلگرام خودکار تنظیم شد' . ($botUsername !== '' ? " (ربات: @$botUsername)" : '')
                    . " روی $base/telegram/webhook — حالا به ربات /start بفرست.");
                break;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                if ($i < $tgAttempts && $tgSleep > 0) sleep($tgSleep);
            }
        }
        if ($webhook !== 'connected') {
            $webhook = 'error';
            $log("❌ تنظیم وبهوک تلگرام ناموفق بود ($lastError). BOT_TOKEN و دومین را بررسی کن و دوباره Deploy بزن؛ ورکر خودش بعداً دوباره تلاش می‌کند.");
        }
    } else {
        $log('⚠️ وبهوک تنظیم نشد چون BOT_TOKEN یا TELEGRAM_WEBHOOK_SECRET یا دومین کامل نیست (بالا گفته شد کدام).');
    }

    // 4) Persist status for /health (names/status only, never secret values).
    try {
        settings_set($pdo, 'startup_last_at', date('c'));
        settings_set($pdo, 'startup_missing', implode(',', $missing));
        settings_set($pdo, 'webhook_status', $webhook);
        settings_set($pdo, 'webhook_bot', $botUsername);
        settings_set($pdo, 'admin_status', $admin !== null ? 'ready' : 'missing_env');
    } catch (Throwable $e) {
        $log('⚠️ ذخیره وضعیت راه‌اندازی ناموفق بود: ' . $e->getMessage());
    }

    $ok = $problems === [] && $webhook === 'connected' && $admin !== null;
    $log($ok
        ? '🎉 همه‌چیز آماده است: دیتابیس، ادمین، وبهوک و ورکر خودکار بالا آمدند.'
        : 'ℹ️ سایت بالا می‌آید، ولی برای کامل‌شدن ربات موارد ⚠️ بالا را در Variables درست کن و دوباره Deploy بزن. وضعیت در /health هم دیده می‌شود.');
    return ['ok' => $ok, 'db' => true, 'migrated' => true, 'admin' => $admin,
            'webhook' => $webhook, 'bot' => $botUsername,
            'missing' => $missing, 'problems' => $problems];
}

/** Status for /health and /api/v1/health. Names and states only, no secrets. */
function health_status(): array {
    $problems = env_problems();
    $out = [
        'ok' => false,
        'ready' => false,
        'version' => APP_VERSION,
        'missing' => array_column($problems, 'name'),
        'problems' => $problems,
        'db' => 'not_connected',
        'migrated' => false,
        'admin' => 'unknown',
        'webhook' => 'unknown',
        'bot' => '',
        'worker' => 'unknown',
        'public_base_url' => public_base_url(),
    ];
    try {
        $pdo = db();
        $pdo->query('SELECT 1');
        $out['db'] = 'connected';
        $exists = $pdo->query("SELECT to_regclass('public.settings') AS t")->fetch()['t'] ?? null;
        if ($exists) {
            $out['migrated'] = true;
            $rows = $pdo->query("SELECT key,value FROM settings
                WHERE key IN ('webhook_status','webhook_bot','admin_status',
                              'worker_heartbeat_at','startup_last_at')")->fetchAll();
            $kv = array_column($rows, 'value', 'key');
            $out['webhook'] = $kv['webhook_status'] ?? 'not_configured';
            $out['bot'] = $kv['webhook_bot'] ?? '';
            $out['admin'] = $kv['admin_status'] ?? 'unknown';
            $hb = isset($kv['worker_heartbeat_at']) ? strtotime($kv['worker_heartbeat_at']) : false;
            $out['worker'] = ($hb !== false && time() - $hb <= 90) ? 'running' : 'not_running';
            $out['startup_last_at'] = $kv['startup_last_at'] ?? null;
        }
    } catch (Throwable $e) {
        $out['db'] = 'not_connected';
    }
    $out['ready'] = $problems === [] && $out['db'] === 'connected' && $out['migrated']
        && $out['webhook'] === 'connected';
    $out['ok'] = $out['ready'];
    return $out;
}
