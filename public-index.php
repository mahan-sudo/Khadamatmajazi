<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        && (env('TRUST_PROXY') === '1' || env('RAILWAY_PUBLIC_DOMAIN') !== ''));
security_headers($isHttps);

// ---------- Telegram webhook ----------
// BOT_TOKEN + TELEGRAM_WEBHOOK_SECRET come from env only, never from source.
if ($path === '/telegram/webhook') {
    require dirname(__DIR__) . '/src/bot.php';
    $secret = env('TELEGRAM_WEBHOOK_SECRET');
    $given = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
    if ($method !== 'POST' || trim($secret) === '' || !hash_equals($secret, $given)
        || env('BOT_TOKEN') === '') {
        http_response_code(403); exit('forbidden');
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 262144) {
        http_response_code(413); exit('payload too large');
    }
    $update = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($update)) { http_response_code(400); exit('bad json'); }
    try {
        $ready = db()->query("SELECT to_regclass('public.processed_updates') AS t")->fetch()['t'] ?? null;
    } catch (Throwable $e) { $ready = null; }
    if (!$ready) { http_response_code(503); exit('starting'); } // Telegram retries
    try {
        bot_handle_update(db(), $update, fn($m, $p) => tg_api($m, $p));
    } catch (Throwable $e) {
        error_log('webhook error: ' . $e->getMessage());
        // Still 200: Telegram retries would replay the same update_id, which
        // the processed_updates guard already makes harmless.
    }
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"ok":true}';
    exit;
}

function json_out(array $data, int $http = 200): never {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function toman(int $n): string { return number_format($n) . ' تومان'; }

// ---------- Health: what is ready, and exactly which variable is missing ----------
// Always HTTP 200 once Apache is up, so the deploy goes live and this page
// stays reachable to explain a missing variable; readiness is in the body.
// Only variable NAMES and states are shown, never values.
if ($path === '/api/v1/health') {
    json_out(health_status());
}
if ($path === '/health') {
    $hs = health_status();
    $row = fn(string $label, bool $ok, string $detail) =>
        '<tr><td>' . h($label) . '</td><td>' . ($ok ? '✅' : '❌') . '</td><td>' . h($detail) . '</td></tr>';
    $html = '<h1>وضعیت ربات</h1>'
        . ($hs['ready']
            ? '<p class="ok">🎉 همه‌چیز آماده است؛ به ربات /start بفرست.</p>'
            : '<p class="err">هنوز کامل آماده نیست؛ موارد زیر را در Variables ریلوی درست کن و دوباره Deploy بزن. هیچ دستوری لازم نیست.</p>')
        . '<p>رمزها را لازم نیست حفظ کنی؛ در Variables می‌مانند. فقط یک جای امن یادداشتشان کن.</p>'
        . '<div class="card"><table>'
        . $row('دیتابیس PostgreSQL', $hs['db'] === 'connected', $hs['db'] === 'connected' ? 'وصل است' : 'وصل نیست؛ سرویس PostgreSQL را در Railway اضافه کن')
        . $row('جدول‌ها (migration خودکار)', $hs['migrated'], $hs['migrated'] ? 'ساخته شده‌اند' : 'هنوز ساخته نشده‌اند')
        . $row('ادمین پنل', $hs['admin'] === 'ready', $hs['admin'] === 'ready' ? 'آماده است؛ از /admin وارد شو' : 'ADMIN_USERNAME و ADMIN_PASSWORD را در Variables بگذار')
        . $row('وبهوک تلگرام', $hs['webhook'] === 'connected',
            $hs['webhook'] === 'connected' ? 'تنظیم شده' . ($hs['bot'] ? ' (@' . $hs['bot'] . ')' : '') : 'تنظیم نشده؛ BOT_TOKEN و دومین را بررسی کن')
        . $row('نسخه منوی ربات', true, APP_VERSION)
        . $row('ورکر تحویل خودکار', $hs['worker'] === 'running', $hs['worker'] === 'running' ? 'در حال اجراست' : 'هنوز ضربانش دیده نشده')
        . '</table></div>';
    if ($hs['problems']) {
        $html .= '<div class="card"><h2>متغیرهای کم یا اشتباه در Variables</h2><ul>';
        foreach ($hs['problems'] as $pr) {
            $html .= '<li><code dir="ltr">' . h($pr['name']) . '</code> — ' . h($pr['reason']) . '</li>';
        }
        $html .= '</ul></div>';
    }
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>وضعیت ربات</title><style>'
        . 'body{font-family:Tahoma,sans-serif;background:#0b1e3a;color:#eaf2ff;margin:0;padding:20px}'
        . '.card{background:#12305e;border-radius:14px;padding:18px;margin:12px 0}'
        . 'table{width:100%;border-collapse:collapse}td{padding:8px;border-bottom:1px solid #274b7d}'
        . '.err{color:#ff9c9c}.ok{color:#8dffb0}</style></head><body>' . $html . '</body></html>';
    exit;
}

// ---------- API (for the Telegram bot; server-side only) ----------
if (str_starts_with($path, '/api/')) {
    try {
        $pdo = db();
        // BOT_API_KEY comes from env only; it is never written in source.
        $apiKey = env('BOT_API_KEY');
        if (trim($apiKey) === '' || !hash_equals($apiKey, $_SERVER['HTTP_X_API_KEY'] ?? '')) {
            json_out(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        if (!rate_limit($pdo, 'api:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 120)) {
            json_out(['ok' => false, 'error' => 'rate_limited'], 429);
        }
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
            json_out(['ok' => false, 'error' => 'payload_too_large'], 413);
        }
        if ($path === '/api/v1/services' && $method === 'GET') {
            $rows = $pdo->query('SELECT code,title_fa,unit,price_toman,min_qty,max_qty,is_enabled,provider_status FROM services ORDER BY sort_order')->fetchAll();
            foreach ($rows as &$r) {
                // Derived from env (variable name = service mapping); key never leaves server.
                $r['connected'] = service_ready($r);
                $r['provider_status'] = provider_config($r['code'])['connected'] ? 'connected' : 'not_connected';
            }
            unset($r);
            json_out(['ok' => true, 'data' => $rows]);
        }
        if ($path === '/api/v1/orders' && $method === 'POST') {
            if (!rate_limit($pdo, 'orders:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 30)) {
                json_out(['ok' => false, 'error' => 'rate_limited'], 429);
            }
            $in = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
            $order = create_order($pdo, (int)($in['user_id'] ?? 0), (string)($in['service_code'] ?? ''),
                (int)($in['quantity'] ?? 0), (string)($in['target'] ?? ''),
                (string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $in['idempotency_key'] ?? ''),
                is_array($in['payload'] ?? null) ? $in['payload'] : []);
            // Return only what the bot needs; no payload/internal fields.
            json_out(['ok' => true, 'data' => [
                'id' => (int)$order['id'], 'status' => $order['status'],
                'total_toman' => (int)$order['total_toman'],
                'quantity' => (int)$order['quantity'],
            ]], 201);
        }
        json_out(['ok' => false, 'error' => 'not_found'], 404);
    } catch (ShopException $e) {
        json_out(['ok' => false, 'error' => $e->errCode, 'message' => $e->getMessage()], $e->http);
    } catch (Throwable $e) {
        error_log((string)$e);
        json_out(['ok' => false, 'error' => 'server_error'], 500);
    }
}

// ---------- Admin panel ----------
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('blu_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict',
    'secure' => $isHttps, 'path' => '/admin']);
session_start();
// Idle timeout 30 min, absolute timeout 12 h.
$now = time();
if (!empty($_SESSION['admin_id'])
    && (($now - ($_SESSION['last_seen'] ?? $now)) > 1800
        || ($now - ($_SESSION['login_at'] ?? $now)) > 43200)) {
    session_destroy();
    header('Location: /admin/login'); exit;
}
$_SESSION['last_seen'] = $now;
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
function csrf_ok(): bool { return hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? ''); }
function can(string $perm): bool {
    $role = $_SESSION['admin_role'] ?? '';
    if ($role === 'super_admin') return true;
    // settings + gift account (can take over a Telegram account): super_admin only
    if ($role === 'admin') return !in_array($perm, ['settings', 'gift_account'], true);
    // Support sees dashboard + orders only, with masked user identifiers.
    if ($role === 'support') return in_array($perm, ['view', 'orders'], true);
    return false;
}
function require_perm(string $perm): void {
    if (!can($perm)) { http_response_code(403); exit('دسترسی نداری.'); }
}

try { $pdo = db(); } catch (Throwable $e) {
    http_response_code(500);
    exit('اتصال به دیتابیس برقرار نشد. تنظیمات DATABASE_URL یا DB_* را بررسی کن.');
}

$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);

if ($path === '/admin/logout') {
    if ($method !== 'POST' || !csrf_ok()) { http_response_code(405); exit('خروج فقط با دکمه پنل انجام می‌شود.'); }
    $_SESSION = [];
    session_destroy();
    header('Location: /admin/login'); exit;
}

if ($path === '/admin/login') {
    if ($method === 'POST' && csrf_ok()) {
        $username = trim($_POST['username'] ?? '');
        $st = $pdo->prepare("SELECT count(*) c FROM login_attempts WHERE (username=? OR ip=?) AND success=FALSE AND created_at > now() - interval '15 minutes'");
        $st->execute([$username, $_SERVER['REMOTE_ADDR'] ?? '']);
        if ((int)$st->fetch()['c'] >= 5) { $flash = 'تلاش ناموفق زیاد است؛ ۱۵ دقیقه صبر کن.'; }
        else {
            $st = $pdo->prepare('SELECT * FROM admins WHERE username=? AND is_active=TRUE');
            $st->execute([$username]);
            $admin = $st->fetch();
            // Dummy verify keeps timing similar whether the username exists or not.
            $hash = $admin['password_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHRmb3JkdW1teQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG';
            $ok = $admin && password_verify($_POST['password'] ?? '', $hash);
            $pdo->prepare('INSERT INTO login_attempts(username,ip,success) VALUES (?,?,?)')
                ->execute([$username, $_SERVER['REMOTE_ADDR'] ?? '', $ok ? 'true' : 'false']);
            if ($ok) {
                session_regenerate_id(true);
                $_SESSION['admin_id'] = (int)$admin['id'];
                $_SESSION['admin_role'] = $admin['role'];
                $_SESSION['admin_name'] = $admin['username'];
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                $_SESSION['login_at'] = time();
                $_SESSION['last_seen'] = time();
                $pdo->prepare('UPDATE admins SET last_login_at=now() WHERE id=?')->execute([$admin['id']]);
                audit($pdo, 'admin.login', 'admin', (string)$admin['id'], [], (int)$admin['id']);
                header('Location: /admin'); exit;
            }
            $flash = 'نام کاربری یا رمز اشتباه است.';
        }
    }
    $adminNote = '';
    try {
        $adminCount = (int)$pdo->query('SELECT count(*) c FROM admins')->fetch()['c'];
    } catch (Throwable $e) { $adminCount = 0; }
    if ($adminCount === 0) {
        $adminNote = '<p class="err">هنوز ادمینی ساخته نشده. در Variables ریلوی '
            . '<code dir="ltr">ADMIN_USERNAME</code> و <code dir="ltr">ADMIN_PASSWORD</code> '
            . 'را بگذار و دوباره Deploy بزن؛ ادمین خودش ساخته می‌شود و هیچ دستوری لازم نیست.</p>';
    }
    echo page('ورود ادمین', '<form method="post" class="card narrow">'
        . csrf_field() . '<h1>ورود پنل ادمین</h1>' . $adminNote
        . ($flash ? '<p class="err">' . h($flash) . '</p>' : '')
        . '<label>نام کاربری<input name="username" required autocomplete="username"></label>'
        . '<label>رمز عبور<input name="password" type="password" required autocomplete="current-password"></label>'
        . '<button>ورود</button></form>');
    exit;
}

if (empty($_SESSION['admin_id'])) { header('Location: /admin/login'); exit; }
$adminId = (int)$_SESSION['admin_id'];

if ($method === 'POST') {
    if (!csrf_ok()) { $_SESSION['flash'] = 'توکن امنیتی نامعتبر است.'; header('Location: ' . $path); exit; }
    try {
        if ($path === '/admin/services/save' && can('services')) {
            // Connection state is derived from env, never set by hand and
            // never shows the key. Admin only sets price + enabled.
            $pdo->prepare('UPDATE services SET price_toman=?, is_enabled=?, updated_at=now() WHERE id=?')
                ->execute([max(0, (int)$_POST['price']), isset($_POST['enabled']) ? 'true' : 'false',
                    (int)$_POST['id']]);
            audit($pdo, 'service.updated', 'service', (string)$_POST['id'],
                ['price' => (int)$_POST['price'], 'enabled' => isset($_POST['enabled'])], $adminId);
            $_SESSION['flash'] = 'خدمت ذخیره شد.';
            header('Location: /admin/services'); exit;
        }
        if ($path === '/admin/wallet/adjust' && can('wallet')) {
            $idem = 'admin:' . bin2hex(random_bytes(16));
            $pdo->beginTransaction();
            wallet_move($pdo, (int)$_POST['user_id'], (int)$_POST['amount'], 'admin_adjust', $idem, null, (string)($_POST['note'] ?? ''));
            audit($pdo, 'wallet.adjusted', 'user', (string)$_POST['user_id'], ['amount' => (int)$_POST['amount']], $adminId);
            $pdo->commit();
            $_SESSION['flash'] = 'موجودی کاربر به‌روز شد.';
            header('Location: /admin/users'); exit;
        }
        if ($path === '/admin/orders/refund' && can('orders')) {
            $done = refund_order($pdo, (int)$_POST['id'], 'بازگشت وجه توسط ادمین');
            $_SESSION['flash'] = $done ? 'وجه سفارش برگشت.' : 'این سفارش قابل بازگشت نیست (تحویل‌شده یا قبلاً برگشته).';
            header('Location: /admin/orders'); exit;
        }
        // Gift sales-account connection: super_admin only, CSRF already
        // checked above. Phone/code/2FA go straight to the service layer;
        // they are never stored, logged or audited.
        if (str_starts_with($path, '/admin/gift-account/') && can('gift_account')) {
            if (!rate_limit($pdo, 'gift-panel:' . $adminId, 20)) {
                throw new ShopException('تلاش زیاد شد؛ یک دقیقه صبر کن.', 'rate_limited', 429);
            }
            if ($path === '/admin/gift-account/start') {
                if (empty($_POST['confirm_sales_account'])) {
                    throw new ShopException('اول تیک «این اکانت اصلی من نیست» را بزن.', 'confirm_required');
                }
                gift_start_login($pdo, (string)($_POST['phone'] ?? ''), $adminId);
                $_SESSION['flash'] = 'کد تأیید برای اکانت فروش فرستاده شد؛ کد را از تلگرام همان اکانت بردار و اینجا وارد کن.';
            } elseif ($path === '/admin/gift-account/code') {
                $r = gift_submit_code($pdo, (string)($_POST['code'] ?? ''), $adminId);
                $_SESSION['flash'] = !empty($r['need_2fa'])
                    ? 'کد درست بود. این اکانت رمز دوم دارد؛ رمز دوم را وارد کن.'
                    : ($r['ok'] ? 'اکانت گیفت وصل شد و پیام «تست اتصال اکانت» در Saved Messages آمد ✅'
                                : 'ورود انجام شد ولی پیام تست بعد از ۳ تلاش نرفت؛ خطا را ببین و «تست دوباره» را بزن.');
            } elseif ($path === '/admin/gift-account/2fa') {
                $r = gift_submit_2fa($pdo, (string)($_POST['password2'] ?? ''), $adminId);
                $_SESSION['flash'] = $r['ok']
                    ? 'اکانت گیفت وصل شد و پیام «تست اتصال اکانت» در Saved Messages آمد ✅'
                    : 'ورود انجام شد ولی پیام تست بعد از ۳ تلاش نرفت؛ خطا را ببین و «تست دوباره» را بزن.';
            } elseif ($path === '/admin/gift-account/test') {
                $r = gift_test_connection($pdo, $adminId);
                $_SESSION['flash'] = $r['ok']
                    ? 'تست اتصال موفق بود؛ یک پیام «تست اتصال اکانت» در Saved Messages آمد ✅'
                    : 'تست اتصال بعد از ۳ تلاش ناموفق بود: ' . ($r['error'] ?? '');
            } elseif ($path === '/admin/gift-account/cancel') {
                gift_cancel_login($pdo, $adminId);
                $_SESSION['flash'] = 'ورود لغو شد.';
            } elseif ($path === '/admin/gift-account/disconnect') {
                if (empty($_POST['confirm_disconnect'])) {
                    throw new ShopException('برای قطع اتصال تیک تأیید را بزن.', 'confirm_required');
                }
                gift_disconnect($pdo, $adminId);
                $_SESSION['flash'] = 'اتصال اکانت گیفت قطع و نشست رمزنگاری‌شده از دیتابیس پاک شد.';
            } else {
                throw new ShopException('مسیر نامعتبر است.', 'not_found', 404);
            }
            header('Location: /admin/gift-account'); exit;
        }
        if ($path === '/admin/settings/save' && can('settings')) {
            foreach (['shop_name', 'support_handle', 'maintenance'] as $k) {
                if (isset($_POST[$k])) $pdo->prepare('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=EXCLUDED.value, updated_at=now()')
                    ->execute([$k, (string)$_POST[$k]]);
            }
            audit($pdo, 'settings.updated', 'settings', '', [], $adminId);
            $_SESSION['flash'] = 'تنظیمات ذخیره شد.';
            header('Location: /admin/settings'); exit;
        }
        $_SESSION['flash'] = 'دسترسی یا مسیر نامعتبر است.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash'] = $e instanceof ShopException ? $e->getMessage() : 'خطای سرور؛ لاگ را بررسی کن.';
        if (str_starts_with($path, '/admin/gift-account/')) {
            header('Location: /admin/gift-account'); exit;
        }
        error_log((string)$e);
    }
    header('Location: /admin'); exit;
}

function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }
function page(string $title, string $body): string {
    $nav = empty($_SESSION['admin_id']) ? '' :
        '<nav><a href="/admin">داشبورد</a><a href="/admin/users">کاربران و کیف پول</a>'
        . '<a href="/admin/orders">سفارش‌ها</a><a href="/admin/services">خدمات و قیمت‌ها</a>'
        . '<a href="/admin/transactions">تراکنش‌ها</a>'
        . (can('gift_account') ? '<a href="/admin/gift-account">اتصال اکانت گیفت</a>' : '')
        . '<a href="/admin/settings">تنظیمات</a>'
        . '<a href="/admin/audit">لاگ عملیات</a>'
        . '<form method="post" action="/admin/logout" style="display:inline">' . csrf_field()
        . '<button>خروج (' . h($_SESSION['admin_name'] ?? '') . ')</button></form></nav>';
    return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title><style>'
        . 'body{font-family:Tahoma,sans-serif;background:#0b1e3a;color:#eaf2ff;margin:0;padding:20px}'
        . 'nav{display:flex;gap:14px;flex-wrap:wrap;margin-bottom:18px}nav a{color:#7db8ff;text-decoration:none}'
        . '.card{background:#12305e;border-radius:14px;padding:18px;margin:12px 0}.narrow{max-width:380px;margin:60px auto}'
        . 'table{width:100%;border-collapse:collapse}td,th{padding:8px;border-bottom:1px solid #274b7d;text-align:right}'
        . 'input,select{width:100%;padding:9px;margin:6px 0 12px;border-radius:8px;border:1px solid #35619c;background:#0e2850;color:#fff;box-sizing:border-box}'
        . 'button{background:#1f7bff;color:#fff;border:0;padding:10px 18px;border-radius:9px;cursor:pointer}'
        . '.err{color:#ff9c9c}.ok{color:#8dffb0}.badge{background:#274b7d;border-radius:20px;padding:2px 10px;font-size:12px}'
        . '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.big{font-size:26px;font-weight:bold}'
        . '</style></head><body>' . $nav . $body . '</body></html>';
}
function flash_html(string $flash): string { return $flash ? '<p class="ok">' . h($flash) . '</p>' : ''; }

if ($path === '/' || $path === '/admin') {
    $s = $pdo->query("SELECT (SELECT count(*) FROM users) users,(SELECT count(*) FROM orders) orders,
        (SELECT coalesce(sum(total_toman),0) FROM orders WHERE status='delivered') delivered_sum,
        (SELECT count(*) FROM orders WHERE status='pending_delivery') pending,
        (SELECT coalesce(sum(wallet_balance),0) FROM users) wallet_sum")->fetch();
    $hs = health_status();
    $startupBanner = $hs['ready']
        ? '<p class="badge">✅ راه‌اندازی خودکار کامل است: دیتابیس، ادمین، وبهوک و ورکر بالا هستند.</p>'
        : '<p class="err">⚠️ راه‌اندازی کامل نیست؛ متغیرهای کم: '
            . h(implode('، ', $hs['missing']) ?: '—') . ' — جزئیات در صفحه /health</p>';
    echo page('داشبورد', flash_html($flash) . '<h1>داشبورد خدمات تلگرام</h1>' . $startupBanner . '<div class="grid">'
        . '<div class="card">کاربران<div class="big">' . (int)$s['users'] . '</div></div>'
        . '<div class="card">سفارش‌ها<div class="big">' . (int)$s['orders'] . '</div></div>'
        . '<div class="card">در انتظار تحویل<div class="big">' . (int)$s['pending'] . '</div></div>'
        . '<div class="card">فروش تحویل‌شده<div class="big">' . toman((int)$s['delivered_sum']) . '</div></div>'
        . '<div class="card">موجودی کیف پول‌ها<div class="big">' . toman((int)$s['wallet_sum']) . '</div></div></div>'
        . '<p class="badge">وضعیت اتصال هر سرویس از روی Variables خوانده می‌شود؛ در صفحه «خدمات و قیمت‌ها» ببین کدام متصل است. سرویس متصل‌نشده پولی از کاربر کم نمی‌کند.</p>');
    exit;
}
if ($path === '/admin/users') {
    require_perm('wallet');
    $rows = $pdo->query('SELECT * FROM users ORDER BY id DESC LIMIT 200')->fetchAll();
    $html = flash_html($flash) . '<h1>کاربران و کیف پول</h1><div class="card"><table><tr><th>شناسه</th><th>تلگرام</th><th>نام کاربری</th><th>موجودی</th><th>تغییر موجودی (تومان، منفی = کم کردن)</th></tr>';
    foreach ($rows as $r) {
        $d = user_display($r); // decrypted only here, for authorized admins
        $html .= '<tr><td>' . (int)$r['id'] . '</td><td>' . h($d['telegram_id']) . '</td><td>' . h($d['username'])
            . '</td><td>' . toman((int)$r['wallet_balance']) . '</td><td>'
            . (can('wallet') ? '<form method="post" action="/admin/wallet/adjust">' . csrf_field()
                . '<input type="hidden" name="user_id" value="' . (int)$r['id'] . '">'
                . '<input name="amount" type="number" required placeholder="مبلغ"><input name="note" placeholder="توضیح">'
                . '<button>اعمال</button></form>' : '—') . '</td></tr>';
    }
    echo page('کاربران', $html . '</table></div>'); exit;
}
if ($path === '/admin/orders') {
    require_perm('orders');
    $rows = $pdo->query('SELECT o.*,s.title_fa,u.username_enc FROM orders o JOIN services s ON s.id=o.service_id JOIN users u ON u.id=o.user_id ORDER BY o.id DESC LIMIT 200')->fetchAll();
    $html = flash_html($flash) . '<h1>سفارش‌ها</h1><div class="card"><table><tr><th>شناسه</th><th>خدمت</th><th>کاربر</th><th>تعداد</th><th>مبلغ</th><th>مقصد</th><th>وضعیت</th><th>عملیات</th></tr>';
    foreach ($rows as $r) {
        $uname = decrypt_field($r['username_enc']);
        if (($_SESSION['admin_role'] ?? '') === 'support') $uname = mask_tail($uname);
        $html .= '<tr><td>' . (int)$r['id'] . '</td><td>' . h($r['title_fa']) . '</td><td>' . h($uname)
            . '</td><td>' . number_format((int)$r['quantity']) . '</td><td>' . toman((int)$r['total_toman'])
            . '</td><td>' . h($r['target']) . '</td><td><span class="badge">' . h($r['status']) . '</span></td><td>'
            . (can('orders') ? '<form method="post" action="/admin/orders/refund">' . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button>بازگشت وجه</button></form>' : '—')
            . '</td></tr>';
    }
    echo page('سفارش‌ها', $html . '</table></div>'); exit;
}
if ($path === '/admin/services') {
    require_perm('services');
    $rows = $pdo->query('SELECT * FROM services ORDER BY sort_order')->fetchAll();
    $html = flash_html($flash) . '<h1>خدمات و قیمت‌ها</h1>';
    foreach ($rows as $r) {
        $cfg = provider_config($r['code']); // status only; key is never shown
        $envNames = $cfg['env'] ? implode(' / ', $cfg['env']) : '';
        $missing = $cfg['missing']
            ? '<br><span class="badge">کم است: ' . h(implode('، ', $cfg['missing'])) . '</span>' : '';
        $html .= '<div class="card"><b>' . h($r['title_fa']) . '</b> <span class="badge">' . h($r['code']) . '</span> '
            . '<span class="badge">' . ($cfg['connected'] ? '✅ متصل' : '⛔ متصل نیست') . '</span>'
            . '<br><small>متغیرهای این سرویس در Variables: <code dir="ltr">' . h($envNames) . '</code>'
            . ($cfg['url'] ? '<br>آدرس API: <code dir="ltr">' . h($cfg['url']) . '</code>' : '')
            . '<br>کلید API: ' . ($cfg['key_set'] ? 'در env تنظیم شده (نمایش داده نمی‌شود)' : 'تنظیم نشده')
            . '</small>' . $missing
            . '<form method="post" action="/admin/services/save">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<label>قیمت هر ' . h($r['unit']) . ' (تومان)<input name="price" type="number" min="0" value="' . (int)$r['price_toman'] . '"></label>'
            . '<label><input type="checkbox" name="enabled" style="width:auto"'
            . ($r['is_enabled'] ? ' checked' : '') . '> فعال باشد (فروش فقط وقتی متصل هم باشد)</label><br><button>ذخیره</button></form></div>';
    }
    echo page('خدمات', $html); exit;
}
if ($path === '/admin/transactions') {
    require_perm('wallet');
    $rows = $pdo->query('SELECT l.*,u.username_enc FROM wallet_ledger l JOIN users u ON u.id=l.user_id ORDER BY l.id DESC LIMIT 200')->fetchAll();
    $html = '<h1>تراکنش‌ها</h1><div class="card"><table><tr><th>شناسه</th><th>کاربر</th><th>نوع</th><th>مبلغ</th><th>موجودی قبل</th><th>بعد</th><th>توضیح</th><th>زمان</th></tr>';
    foreach ($rows as $r) $html .= '<tr><td>' . (int)$r['id'] . '</td><td>' . h(decrypt_field($r['username_enc'])) . '</td><td>' . h($r['kind'])
        . '</td><td>' . toman((int)$r['amount_toman']) . '</td><td>' . toman((int)$r['balance_before'])
        . '</td><td>' . toman((int)$r['balance_after']) . '</td><td>' . h($r['note']) . '</td><td>' . h($r['created_at']) . '</td></tr>';
    echo page('تراکنش‌ها', $html . '</table></div>'); exit;
}
if ($path === '/admin/gift-account') {
    require_perm('gift_account'); // super_admin only
    $g = gift_account_status($pdo);
    $statusFa = [
        'not_connected' => '⛔ متصل نیست',
        'awaiting_code' => '⏳ منتظر کد تأیید',
        'awaiting_2fa' => '⏳ منتظر رمز دوم (2FA)',
        'connected' => '✅ متصل است',
        'test_failed' => '⚠️ وارد شده ولی تست اتصال ناموفق بود',
        'error' => '⚠️ خطا؛ دوباره وصل کن',
    ][$g['status']] ?? $g['status'];
    $html = flash_html($flash) . '<h1>اتصال اکانت گیفت</h1>'
        . '<div class="card" style="border:2px solid #ff9c9c"><b>⚠️ هشدار مهم:</b> '
        . 'اکانت <u>اصلی</u> خودت را اینجا وصل نکن! فقط یک اکانت جدا و مخصوص فروش گیفت وصل کن؛ '
        . 'چون فروش خودکار و گیفت زدن به غریبه‌ها ممکن است آن اکانت را محدود یا بن کند. '
        . 'شماره و کد و رمز دوم هیچ‌جا ذخیره نمی‌شوند و نشست اکانت رمزنگاری‌شده در دیتابیس است.<br>'
        . 'نشست این اتصال در فهرست نشست‌های تلگرام مثل یک <b>نشست وب عادی</b> دیده می‌شود '
        . '(Web Browser / Web)؛ نه شبیه گوشی خاصی است، نه PC و نه اسم ربات دارد. '
        . 'اما صادقانه: اسم نشست به‌تنهایی تضمین بن‌نشدن نیست؛ رفتار و سرعت ارسال گیفت مهم‌تر است '
        . 'و اکانت جدا و مخصوص فروش امن‌ترین انتخاب است.</div>';
    if (!$g['env']['ready']) {
        $html .= '<div class="card"><b>قبل از شروع:</b> این‌ها در Variables نیستند: '
            . '<code dir="ltr">' . h(implode('، ', $g['env']['missing'])) . '</code><br>'
            . 'از my.telegram.org یک api_id و api_hash بگیر و فقط در Variables ریلوی '
            . '(یا فایل .env بیرون از public_html در cPanel) بگذار؛ نه در کد و نه در چت.</div>';
    }
    if (!$g['env']['library_installed']) {
        $html .= '<div class="card"><b>کتابخانه ورود تلگرام (MadelineProto) نصب نیست.</b> '
            . 'روی Railway با Dockerfile خودش نصب می‌شود. روی cPanel باید composer و افزونه‌های '
            . 'gmp/gd/xml/mbstring باشد؛ اگر هاست اجازه ندهد این بخش روی cPanel کار نمی‌کند و باید روی Railway باشد.</div>';
    }
    $html .= '<div class="card"><b>وضعیت:</b> <span class="badge">' . h($statusFa) . '</span>'
        . ($g['phone_masked'] ? '<br>شماره اکانت فروش: <code dir="ltr">' . h($g['phone_masked']) . '</code>' : '')
        . ($g['username'] ? '<br>نام کاربری: <code dir="ltr">@' . h($g['username']) . '</code>' : '')
        . ($g['name'] ? '<br>نام اکانت: ' . h($g['name']) : '')
        . ($g['last_test_at'] ? '<br>آخرین تست اتصال: ' . h($g['last_test_at'])
            . ' — ' . ($g['last_test_ok'] ? '✅ موفق' : '❌ ناموفق')
            . ' (تلاش: ' . (int)$g['last_test_attempts'] . ' از ۳)' : '')
        . ($g['last_error'] ? '<br><span class="err">' . h($g['last_error']) . '</span>' : '')
        . '</div>';

    if (in_array($g['status'], ['not_connected', 'error'], true)) {
        $html .= '<div class="card"><h2>مرحله ۱: شماره اکانت فروش</h2>'
            . '<p>شماره موبایل اکانت جدا و مخصوص فروش را با کد کشور بنویس. بعدش کد تأیید '
            . 'داخل تلگرام همان اکانت می‌آید و در مرحله بعد اینجا واردش می‌کنی.</p>'
            . '<form method="post" action="/admin/gift-account/start">' . csrf_field()
            . '<label>شماره موبایل اکانت فروش<input name="phone" dir="ltr" required '
            . 'placeholder="+98912xxxxxxx" autocomplete="off"></label>'
            . '<label><input type="checkbox" name="confirm_sales_account" required style="width:auto"> '
            . 'این اکانت اصلی من نیست؛ اکانت جدا و مخصوص فروش گیفت است.</label><br>'
            . '<button>فرستادن کد تأیید</button></form></div>';
    }
    if ($g['status'] === 'awaiting_code') {
        $html .= '<div class="card"><h2>مرحله ۲: کد تأیید</h2>'
            . '<p>کدی که تلگرام برای اکانت فروش فرستاده را اینجا وارد کن. کد ذخیره نمی‌شود. '
            . 'اگر کد نیامد یا منقضی شد، لغو کن و دوباره شماره را وارد کن.</p>'
            . '<form method="post" action="/admin/gift-account/code">' . csrf_field()
            . '<label>کد تأیید<input name="code" dir="ltr" inputmode="numeric" required '
            . 'placeholder="12345" autocomplete="one-time-code"></label>'
            . '<button>تأیید کد و ادامه</button></form>'
            . '<form method="post" action="/admin/gift-account/cancel">' . csrf_field()
            . '<button>لغو ورود</button></form></div>';
    }
    if ($g['status'] === 'awaiting_2fa') {
        $html .= '<div class="card"><h2>مرحله ۳: رمز دوم اکانت (2FA)</h2>'
            . '<p>کد درست بود. این اکانت رمز دوم دارد؛ رمز دومش را وارد کن. رمز دوم ذخیره نمی‌شود.</p>'
            . '<form method="post" action="/admin/gift-account/2fa">' . csrf_field()
            . '<label>رمز دوم<input name="password2" type="password" required autocomplete="off"></label>'
            . '<button>ورود و تست اتصال</button></form>'
            . '<form method="post" action="/admin/gift-account/cancel">' . csrf_field()
            . '<button>لغو ورود</button></form></div>';
    }
    if (in_array($g['status'], ['connected', 'test_failed'], true)) {
        $html .= '<div class="card"><h2>تست و قطع اتصال</h2>'
            . '<p>بعد از ورود، خودکار فقط یک پیام «تست اتصال اکانت» در Saved Messages فرستاده شد '
            . '(اگر نرفت تا ۳ بار تلاش شد). دکمه زیر یک پیام تست دیگر می‌فرستد.</p>'
            . '<form method="post" action="/admin/gift-account/test">' . csrf_field()
            . '<button>تست دوباره اتصال</button></form>'
            . '<form method="post" action="/admin/gift-account/disconnect">' . csrf_field()
            . '<label><input type="checkbox" name="confirm_disconnect" required style="width:auto"> '
            . 'مطمئنم؛ اتصال قطع و نشست از دیتابیس پاک شود.</label><br>'
            . '<button>قطع اتصال اکانت گیفت</button></form></div>';
    }
    echo page('اتصال اکانت گیفت', $html); exit;
}
if ($path === '/admin/settings') {
    require_perm('settings');
    $rows = $pdo->query("SELECT * FROM settings
        WHERE key NOT LIKE 'startup_%' AND key NOT LIKE 'webhook_%'
          AND key NOT LIKE 'worker_%' AND key <> 'admin_status'
        ORDER BY key")->fetchAll();
    $html = flash_html($flash) . '<h1>تنظیمات</h1><div class="card"><form method="post" action="/admin/settings/save">' . csrf_field();
    foreach ($rows as $r) $html .= '<label>' . h($r['key']) . '<input name="' . h($r['key']) . '" value="' . h($r['value']) . '"></label>';
    echo page('تنظیمات', $html . '<button>ذخیره</button></form></div>'); exit;
}
if ($path === '/admin/audit') {
    require_perm('audit');
    $rows = $pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 200')->fetchAll();
    $html = '<h1>لاگ عملیات</h1><div class="card"><table><tr><th>زمان</th><th>عملیات</th><th>موجودیت</th><th>شناسه</th><th>جزئیات</th></tr>';
    foreach ($rows as $r) $html .= '<tr><td>' . h($r['created_at']) . '</td><td>' . h($r['action']) . '</td><td>'
        . h($r['entity']) . '</td><td>' . h($r['entity_id']) . '</td><td>' . h($r['details']) . '</td></tr>';
    echo page('لاگ عملیات', $html . '</table></div>'); exit;
}
http_response_code(404);
echo page('پیدا نشد', '<h1>صفحه پیدا نشد</h1>');
