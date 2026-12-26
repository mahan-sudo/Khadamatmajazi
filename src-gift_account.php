<?php
declare(strict_types=1);

/**
 * Gift-account connection (dedicated sales account, NEVER the owner's main
 * account) — story flow for the admin panel:
 *   1. Admin enters the sales account phone number in the panel.
 *   2. Server (MadelineProto / MTProto) asks Telegram to send a login code.
 *   3. Admin types the code that arrived on that account into the panel.
 *   4. If the account has a second password (2FA), admin types it in panel.
 *   5. On success the connection is tested by sending exactly ONE message
 *      «تست اتصال اکانت» to Saved Messages; if sending fails it retries up
 *      to 3 attempts total and stops at the first success, so only one test
 *      message is delivered. Clear error if all 3 fail.
 *
 * Security rules:
 *  - Phone, login code, 2FA password and the Telegram session NEVER appear
 *    in source, the zip, logs or audit. Code/password are used once in
 *    memory and wiped; they are never stored anywhere.
 *  - Phone + session blob are stored only encrypted (libsodium secretbox,
 *    DATA_ENCRYPTION_KEY from env) in PostgreSQL. The session is restored
 *    to a private temp dir (0700) only for the duration of one operation
 *    and deleted afterwards.
 *  - GIFT_TELEGRAM_API_ID / GIFT_TELEGRAM_API_HASH come from env only
 *    (Railway Variables / cPanel .env outside public_html), never source.
 *  - Only super_admin may use this (enforced in the panel), every step is
 *    audited without secrets, code/2FA guesses are capped and the pending
 *    login expires after 10 minutes.
 */

interface GiftTelegramClient {
    /** Ask Telegram to send a login code to this phone. Throws GiftLoginException. */
    public function phoneLogin(string $phone): void;
    /** @return 'connected'|'need_2fa' */
    public function completeCode(string $code): string;
    /** @return 'connected' */
    public function complete2fa(string $password): string;
    /** @return array{id:string,username:string,name:string} */
    public function selfInfo(): array;
    /** Send the single «تست اتصال اکانت» message to Saved Messages. Throws on failure. */
    public function sendSavedTest(): void;
    /** Opaque session blob to encrypt + store in DB (never log it). */
    public function exportSession(): string;
    public function logout(): void;
    public function close(): void;
}

final class GiftLoginException extends ShopException {
    public function __construct(string $msg, string $errCode = 'gift_login_error', int $http = 400) {
        parent::__construct($msg, $errCode, $http);
    }
}

/** Default factory: real MadelineProto client. Tests inject a fake factory. */
function gift_client_factory(): callable {
    return fn(?string $sessionBlob): GiftTelegramClient => new MadelineGiftClient($sessionBlob);
}

/** Env readiness for the panel checklist (values are never shown). */
function gift_env_status(): array {
    $id = trim(env('GIFT_TELEGRAM_API_ID'));
    $hash = trim(env('GIFT_TELEGRAM_API_HASH'));
    $missing = [];
    if (!preg_match('/^\d+$/', $id) || (int)$id <= 0) $missing[] = 'GIFT_TELEGRAM_API_ID';
    if (!preg_match('/^[a-f0-9]{32}$/i', $hash)) $missing[] = 'GIFT_TELEGRAM_API_HASH';
    return [
        'ready' => $missing === [],
        'missing' => $missing,
        'library_installed' => class_exists('danog\\MadelineProto\\API')
            || is_file(dirname(__DIR__) . '/vendor/autoload.php'),
    ];
}

function gift_account_row(PDO $pdo): array {
    $pdo->exec("INSERT INTO gift_account(id) VALUES (1) ON CONFLICT (id) DO NOTHING");
    return $pdo->query('SELECT * FROM gift_account WHERE id=1')->fetch();
}

/** Safe status for the panel: masked phone, no session, no secrets. */
function gift_account_status(PDO $pdo): array {
    $r = gift_account_row($pdo);
    $phone = decrypt_field($r['phone_enc'] ?? null);
    return [
        'status' => $r['status'],
        'phone_masked' => $phone ? mask_tail($phone, 4) : '',
        'username' => decrypt_field($r['username_enc'] ?? null) ?: '',
        'name' => decrypt_field($r['display_name_enc'] ?? null) ?: '',
        'connected_at' => $r['connected_at'],
        'last_test_at' => $r['last_test_at'],
        'last_test_ok' => $r['last_test_ok'] === null ? null : (bool)$r['last_test_ok'],
        'last_test_attempts' => (int)$r['last_test_attempts'],
        'last_error' => (string)($r['last_error'] ?? ''),
        'env' => gift_env_status(),
    ];
}

function gift_normalize_digits(string $s): string {
    return strtr($s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                      '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}

function gift_normalize_phone(string $phone): string {
    $phone = gift_normalize_digits(trim($phone));
    $phone = preg_replace('/[\s\-()]+/', '', $phone);
    if (!preg_match('/^\+[1-9]\d{7,14}$/', $phone)) {
        throw new GiftLoginException(
            'شماره را با کد کشور و علامت + بنویس، مثلاً ‎+98912xxxxxxx‎ (فقط شماره اکانت مخصوص فروش، نه اکانت اصلی).',
            'invalid_phone');
    }
    return $phone;
}

/**
 * Serialize gift-account operations with a PostgreSQL advisory lock so two
 * panel clicks / parallel requests can never run two logins or two test
 * sends at the same time. Fails fast instead of queueing a second login.
 */
function gift_with_lock(PDO $pdo, callable $fn): mixed {
    $got = $pdo->query('SELECT pg_try_advisory_lock(9021001) AS got')->fetch();
    if (empty($got['got']) || $got['got'] === 'f' || $got['got'] === false) {
        throw new GiftLoginException('یک عملیات اتصال اکانت دیگر در حال انجام است؛ چند ثانیه صبر کن و دوباره ببین.', 'gift_busy', 409);
    }
    try {
        return $fn();
    } finally {
        $pdo->query('SELECT pg_advisory_unlock(9021001)');
    }
}

function gift_update(PDO $pdo, array $fields): void {
    if (!$fields) return;
    $sets = []; $vals = [];
    foreach ($fields as $k => $v) { $sets[] = "$k=?"; $vals[] = $v; }
    $sets[] = 'updated_at=now()';
    $pdo->prepare('UPDATE gift_account SET ' . implode(',', $sets) . ' WHERE id=1')->execute($vals);
}

function gift_clear_pending(PDO $pdo, string $status, string $error = ''): void {
    gift_update($pdo, [
        'status' => $status,
        'pending_session_enc' => null,
        'login_expires_at' => null,
        'code_attempts' => 0,
        'password_attempts' => 0,
        'last_error' => mb_substr($error, 0, 300),
    ]);
}

/** Step 1: admin gave the sales-account phone; Telegram sends the code. */
function gift_start_login(PDO $pdo, string $phone, int $adminId, ?callable $factory = null): array {
    $factory ??= gift_client_factory();
    $phone = gift_normalize_phone($phone);
    return gift_with_lock($pdo, function () use ($pdo, $phone, $adminId, $factory) {
        if (!rate_limit($pdo, 'gift-login:' . $adminId, 5)) {
            throw new GiftLoginException('تلاش ورود زیاد شد؛ یک دقیقه صبر کن.', 'rate_limited', 429);
        }
        $client = $factory(null);
        try {
            $client->phoneLogin($phone);
            $blob = $client->exportSession();
        } finally {
            $client->close();
        }
        gift_update($pdo, [
            'status' => 'awaiting_code',
            'phone_enc' => encrypt_field($phone),
            'pending_session_enc' => encrypt_field($blob),
            'session_enc' => null,
            'telegram_id_enc' => null, 'username_enc' => null, 'display_name_enc' => null,
            'connected_at' => null,
            'code_attempts' => 0, 'password_attempts' => 0,
            'login_expires_at' => date('Y-m-d H:i:sP', time() + 600),
            'last_error' => '',
            'updated_by' => $adminId,
        ]);
        // Audit without the phone number itself.
        audit($pdo, 'gift_account.login_started', 'gift_account', '1',
            ['phone_tail' => substr($phone, -4)], $adminId);
        return gift_account_status($pdo);
    });
}

function gift_pending_client(PDO $pdo, array $row, callable $factory): GiftTelegramClient {
    if (empty($row['pending_session_enc'])) {
        throw new GiftLoginException('ورود در جریانی نیست؛ از اول شماره را وارد کن.', 'no_pending_login');
    }
    if (!empty($row['login_expires_at']) && strtotime((string)$row['login_expires_at']) < time()) {
        gift_clear_pending($pdo, 'not_connected', 'مهلت وارد کردن کد تمام شد؛ دوباره شماره را وارد کن.');
        throw new GiftLoginException('مهلت وارد کردن کد تمام شد؛ دوباره شماره را وارد کن تا کد تازه بیاید.', 'login_expired');
    }
    $blob = decrypt_field($row['pending_session_enc']);
    if ($blob === null || $blob === '') {
        gift_clear_pending($pdo, 'error', 'نشست در حال ورود خوانده نشد؛ دوباره از اول شروع کن.');
        throw new GiftLoginException('نشست در حال ورود خوانده نشد؛ دوباره از اول شروع کن.', 'session_unreadable', 500);
    }
    return $factory($blob);
}

/**
 * After a successful login: save encrypted session + identity, then test
 * the connection with ONE Saved Messages message, retrying the send up to
 * 3 attempts total and stopping at the first success.
 */
function gift_finish_connected(PDO $pdo, GiftTelegramClient $client, int $adminId, int $sleepMs = 1500): array {
    $info = $client->selfInfo();
    gift_update($pdo, [
        'status' => 'connected',
        'session_enc' => encrypt_field($client->exportSession()),
        'pending_session_enc' => null,
        'login_expires_at' => null,
        'code_attempts' => 0, 'password_attempts' => 0,
        'telegram_id_enc' => encrypt_field((string)($info['id'] ?? '')),
        'username_enc' => encrypt_field((string)($info['username'] ?? '')),
        'display_name_enc' => encrypt_field((string)($info['name'] ?? '')),
        'connected_at' => date('Y-m-d H:i:sP'),
        'last_error' => '',
        'updated_by' => $adminId,
    ]);
    audit($pdo, 'gift_account.connected', 'gift_account', '1', [], $adminId);
    return gift_run_test($pdo, $client, $adminId, $sleepMs);
}

/** Up to 3 send attempts, stop at first success => one delivered message. */
function gift_run_test(PDO $pdo, GiftTelegramClient $client, int $adminId, int $sleepMs = 1500): array {
    $attempts = 0; $lastError = '';
    while ($attempts < 3) {
        $attempts++;
        try {
            $client->sendSavedTest();
            // Session may have rotated during the send; store the fresh blob.
            gift_update($pdo, [
                'status' => 'connected',
                'session_enc' => encrypt_field($client->exportSession()),
                'last_test_at' => date('Y-m-d H:i:sP'),
                'last_test_ok' => 'true',
                'last_test_attempts' => $attempts,
                'last_error' => '',
            ]);
            audit($pdo, 'gift_account.test_ok', 'gift_account', '1',
                ['attempts' => $attempts], $adminId);
            return ['ok' => true, 'attempts' => $attempts, 'status' => gift_account_status($pdo)];
        } catch (Throwable $e) {
            $lastError = $e instanceof ShopException
                ? $e->getMessage()
                : 'ارسال پیام تست اتصال ناموفق بود.';
            if ($attempts < 3 && $sleepMs > 0) usleep($sleepMs * 1000);
        }
    }
    gift_update($pdo, [
        'status' => 'test_failed',
        'session_enc' => encrypt_field($client->exportSession()),
        'last_test_at' => date('Y-m-d H:i:sP'),
        'last_test_ok' => 'false',
        'last_test_attempts' => $attempts,
        'last_error' => mb_substr($lastError, 0, 300),
    ]);
    audit($pdo, 'gift_account.test_failed', 'gift_account', '1',
        ['attempts' => $attempts], $adminId);
    return ['ok' => false, 'attempts' => $attempts, 'error' => $lastError,
            'status' => gift_account_status($pdo)];
}

/** Step 2: admin typed the code Telegram sent. Code is never stored. */
function gift_submit_code(PDO $pdo, string $code, int $adminId, ?callable $factory = null, int $sleepMs = 1500): array {
    $factory ??= gift_client_factory();
    $code = gift_normalize_digits(trim($code));
    if (!preg_match('/^\d{4,8}$/', $code)) {
        throw new GiftLoginException('کد تأیید را درست وارد کن (فقط عدد).', 'invalid_code_format');
    }
    return gift_with_lock($pdo, function () use ($pdo, $code, $adminId, $factory, $sleepMs) {
        $row = gift_account_row($pdo);
        if ($row['status'] !== 'awaiting_code') {
            throw new GiftLoginException('الان منتظر کد نیستیم؛ اول شماره اکانت فروش را وارد کن.', 'not_awaiting_code');
        }
        $client = gift_pending_client($pdo, $row, $factory);
        try {
            try {
                $result = $client->completeCode($code);
            } catch (GiftLoginException $e) {
                $attempts = (int)$row['code_attempts'] + 1;
                if ($attempts >= 5 || $e->errCode === 'code_expired') {
                    gift_clear_pending($pdo, 'not_connected',
                        'کد اشتباه/منقضی شد و ورود لغو شد؛ دوباره شماره را وارد کن.');
                    audit($pdo, 'gift_account.login_failed', 'gift_account', '1',
                        ['step' => 'code', 'error' => $e->errCode], $adminId);
                } else {
                    gift_update($pdo, ['code_attempts' => $attempts,
                        'last_error' => mb_substr($e->getMessage(), 0, 300)]);
                }
                throw $e;
            }
            if ($result === 'need_2fa') {
                gift_update($pdo, [
                    'status' => 'awaiting_2fa',
                    'pending_session_enc' => encrypt_field($client->exportSession()),
                    'login_expires_at' => date('Y-m-d H:i:sP', time() + 600),
                    'last_error' => '',
                ]);
                audit($pdo, 'gift_account.need_2fa', 'gift_account', '1', [], $adminId);
                return ['ok' => true, 'need_2fa' => true, 'status' => gift_account_status($pdo)];
            }
            $done = gift_finish_connected($pdo, $client, $adminId, $sleepMs);
            return ['ok' => $done['ok'], 'need_2fa' => false, 'test' => $done,
                    'status' => gift_account_status($pdo)];
        } finally {
            if (function_exists('sodium_memzero')) { $c = $code; sodium_memzero($c); }
            $client->close();
        }
    });
}

/** Step 3 (only if the account has 2FA): admin typed the second password. Never stored. */
function gift_submit_2fa(PDO $pdo, string $password, int $adminId, ?callable $factory = null, int $sleepMs = 1500): array {
    $factory ??= gift_client_factory();
    if ($password === '' || strlen($password) > 256) {
        throw new GiftLoginException('رمز دوم اکانت را وارد کن.', 'invalid_password_format');
    }
    return gift_with_lock($pdo, function () use ($pdo, $password, $adminId, $factory, $sleepMs) {
        $row = gift_account_row($pdo);
        if ($row['status'] !== 'awaiting_2fa') {
            throw new GiftLoginException('الان منتظر رمز دوم نیستیم؛ ورود را از اول شروع کن.', 'not_awaiting_2fa');
        }
        $client = gift_pending_client($pdo, $row, $factory);
        try {
            try {
                $client->complete2fa($password);
            } catch (GiftLoginException $e) {
                $attempts = (int)$row['password_attempts'] + 1;
                if ($attempts >= 5) {
                    gift_clear_pending($pdo, 'not_connected',
                        'رمز دوم چند بار اشتباه وارد شد و ورود لغو شد؛ دوباره از اول شروع کن.');
                    audit($pdo, 'gift_account.login_failed', 'gift_account', '1',
                        ['step' => '2fa', 'error' => $e->errCode], $adminId);
                } else {
                    gift_update($pdo, ['password_attempts' => $attempts,
                        'last_error' => mb_substr($e->getMessage(), 0, 300)]);
                }
                throw $e;
            }
            $done = gift_finish_connected($pdo, $client, $adminId, $sleepMs);
            return ['ok' => $done['ok'], 'test' => $done, 'status' => gift_account_status($pdo)];
        } finally {
            if (function_exists('sodium_memzero')) { $p = $password; sodium_memzero($p); }
            $client->close();
        }
    });
}

/** Manual re-test from the panel (sends one more Saved Messages message). */
function gift_test_connection(PDO $pdo, int $adminId, ?callable $factory = null, int $sleepMs = 1500): array {
    $factory ??= gift_client_factory();
    return gift_with_lock($pdo, function () use ($pdo, $adminId, $factory, $sleepMs) {
        $row = gift_account_row($pdo);
        if (empty($row['session_enc']) || !in_array($row['status'], ['connected', 'test_failed'], true)) {
            throw new GiftLoginException('اکانت گیفت هنوز متصل نیست؛ اول ورود را کامل کن.', 'not_connected', 409);
        }
        $blob = decrypt_field($row['session_enc']);
        if ($blob === null || $blob === '') {
            throw new GiftLoginException('نشست اکانت خوانده نشد؛ دوباره اکانت را وصل کن.', 'session_unreadable', 500);
        }
        $client = $factory($blob);
        try {
            return gift_run_test($pdo, $client, $adminId, $sleepMs);
        } finally {
            $client->close();
        }
    });
}

function gift_cancel_login(PDO $pdo, int $adminId): array {
    return gift_with_lock($pdo, function () use ($pdo, $adminId) {
        gift_clear_pending($pdo, 'not_connected', '');
        gift_update($pdo, ['phone_enc' => null]);
        audit($pdo, 'gift_account.login_cancelled', 'gift_account', '1', [], $adminId);
        return gift_account_status($pdo);
    });
}

/** Disconnect: wipe encrypted session + phone + identity from the DB. */
function gift_disconnect(PDO $pdo, int $adminId, ?callable $factory = null): array {
    $factory ??= gift_client_factory();
    return gift_with_lock($pdo, function () use ($pdo, $adminId, $factory) {
        $row = gift_account_row($pdo);
        // Best-effort remote logout; local wipe happens either way.
        if (!empty($row['session_enc'])) {
            $blob = decrypt_field($row['session_enc']);
            if ($blob) {
                try { $c = $factory($blob); $c->logout(); $c->close(); }
                catch (Throwable) { /* wipe below is what matters */ }
            }
        }
        gift_update($pdo, [
            'status' => 'not_connected',
            'phone_enc' => null, 'session_enc' => null, 'pending_session_enc' => null,
            'telegram_id_enc' => null, 'username_enc' => null, 'display_name_enc' => null,
            'connected_at' => null, 'login_expires_at' => null,
            'code_attempts' => 0, 'password_attempts' => 0,
            'last_test_ok' => null, 'last_test_attempts' => 0, 'last_error' => '',
            'updated_by' => $adminId,
        ]);
        audit($pdo, 'gift_account.disconnected', 'gift_account', '1', [], $adminId);
        return gift_account_status($pdo);
    });
}

/**
 * Real MTProto client via MadelineProto. The session lives in a private
 * temp dir only during one operation; exportSession() packs it so the
 * caller can encrypt it into PostgreSQL. Nothing is left on disk.
 */
final class MadelineGiftClient implements GiftTelegramClient {
    private mixed $api = null;
    private string $dir;
    private string $sessionPath;

    public function __construct(?string $sessionBlob) {
        $env = gift_env_status();
        if (!$env['ready']) {
            throw new GiftLoginException(
                'اول این‌ها را در Variables بگذار: ' . implode(' و ', $env['missing'])
                . ' (از my.telegram.org می‌گیری؛ فقط در Variables، نه در کد و نه در چت).',
                'gift_env_missing', 503);
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($autoload)) require_once $autoload;
        if (!class_exists('danog\\MadelineProto\\API')) {
            throw new GiftLoginException(
                'کتابخانه MadelineProto نصب نیست. روی Railway با Dockerfile خودش نصب می‌شود؛ '
                . 'روی cPanel باید در ترمینال «composer install» بزنی (اگر هاست اجازه بدهد).',
                'madeline_missing', 503);
        }
        foreach (['gmp', 'mbstring', 'xml', 'gd', 'openssl', 'iconv', 'fileinfo', 'sodium'] as $ext) {
            if (!extension_loaded($ext)) {
                throw new GiftLoginException(
                    "افزونه PHP «$ext» روی این هاست فعال نیست و ورود اکانت گیفت بدون آن کار نمی‌کند. "
                    . 'روی cPanel از Select PHP Version فعالش کن؛ اگر نبود، این بخش را روی Railway اجرا کن.',
                    'php_extension_missing', 503);
            }
        }
        $this->dir = sys_get_temp_dir() . '/blu_gift_' . bin2hex(random_bytes(8));
        if (!mkdir($this->dir, 0700, true)) {
            throw new GiftLoginException('پوشه موقت امن ساخته نشد.', 'tempdir_failed', 500);
        }
        $this->sessionPath = $this->dir . '/session.madeline';
        try {
            if ($sessionBlob !== null && $sessionBlob !== '') {
                self::unpackSession($sessionBlob, $this->dir);
            }
            $settings = new \danog\MadelineProto\Settings;
            // Session identity: an ordinary web session, exactly as the
            // owner asked — NOT a phone (no Samsung/iPhone model), NOT a
            // PC, and NOT a bot name. device/system/app values are
            // mutually consistent web values so the session reads as a
            // normal web login in Telegram's active-sessions list.
            // Honest limit: the session label alone never guarantees the
            // account will not be limited; sending behaviour and speed
            // matter more, and a dedicated sales account stays safest.
            $settings->setAppInfo((new \danog\MadelineProto\Settings\AppInfo)
                ->setApiId((int)trim(env('GIFT_TELEGRAM_API_ID')))
                ->setApiHash(trim(env('GIFT_TELEGRAM_API_HASH')))
                ->setDeviceModel('Web Browser')
                ->setSystemVersion('Web')
                ->setAppVersion('1.0'));
            // Keep library logs inside the temp dir (deleted after) and quiet:
            // phone/code/password must never end up in a log file.
            $settings->getLogger()
                ->setType(\danog\MadelineProto\Logger::FILE_LOGGER)
                ->setExtra($this->dir . '/madeline.log')
                ->setLevel(\danog\MadelineProto\Logger::ERROR);
            $this->api = new \danog\MadelineProto\API($this->sessionPath, $settings);
        } catch (Throwable $e) {
            $this->close();
            throw self::mapError($e);
        }
    }

    public function phoneLogin(string $phone): void {
        try {
            $this->api->phoneLogin($phone);
        } catch (Throwable $e) {
            throw self::mapError($e);
        }
    }

    public function completeCode(string $code): string {
        try {
            $res = $this->api->completePhoneLogin($code);
        } catch (Throwable $e) {
            throw self::mapError($e);
        }
        $type = is_array($res) ? (string)($res['_'] ?? '') : '';
        if ($type === 'account.password') return 'need_2fa';
        if ($type === 'account.needSignup') {
            throw new GiftLoginException(
                'این شماره حساب تلگرام ندارد؛ اول با خود تلگرام برای اکانت فروش حساب بساز، بعد اینجا وصلش کن.',
                'signup_needed');
        }
        return 'connected';
    }

    public function complete2fa(string $password): string {
        try {
            $this->api->complete2faLogin($password);
        } catch (Throwable $e) {
            throw self::mapError($e);
        }
        return 'connected';
    }

    public function selfInfo(): array {
        try {
            $me = $this->api->getSelf();
        } catch (Throwable) {
            return ['id' => '', 'username' => '', 'name' => ''];
        }
        if (is_array($me)) {
            $name = trim(((string)($me['first_name'] ?? '')) . ' ' . ((string)($me['last_name'] ?? '')));
            return ['id' => (string)($me['id'] ?? ''),
                    'username' => (string)($me['username'] ?? ''), 'name' => $name];
        }
        if (is_object($me)) {
            $name = trim((method_exists($me, 'getFirstName') ? (string)$me->getFirstName() : '')
                . ' ' . (method_exists($me, 'getLastName') ? (string)$me->getLastName() : ''));
            return [
                'id' => method_exists($me, 'getId') ? (string)$me->getId() : '',
                'username' => method_exists($me, 'getUsername') ? (string)$me->getUsername() : '',
                'name' => $name,
            ];
        }
        return ['id' => '', 'username' => '', 'name' => ''];
    }

    public function sendSavedTest(): void {
        try {
            $this->api->sendMessage(peer: 'me', message: 'تست اتصال اکانت');
        } catch (Throwable $e) {
            throw self::mapError($e);
        }
    }

    public function exportSession(): string {
        try {
            if (is_object($this->api) && method_exists($this->api, 'serialize')) {
                $this->api->serialize();
            }
        } catch (Throwable) { /* files on disk are the source of truth */ }
        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $rel = substr($file->getPathname(), strlen($this->dir) + 1);
            if (str_ends_with($rel, '.log')) continue; // logs never leave temp
            $files[$rel] = base64_encode((string)file_get_contents($file->getPathname()));
        }
        if (!$files) {
            throw new GiftLoginException('نشست اکانت ذخیره نشد؛ دوباره تلاش کن.', 'session_export_failed', 500);
        }
        return (string)gzcompress((string)json_encode($files), 6);
    }

    private static function unpackSession(string $blob, string $dir): void {
        $json = @gzuncompress($blob);
        $files = $json === false ? null : json_decode($json, true);
        if (!is_array($files) || !$files) {
            throw new GiftLoginException('نشست ذخیره‌شده خوانده نشد؛ دوباره اکانت را وصل کن.', 'session_unreadable', 500);
        }
        foreach ($files as $rel => $b64) {
            $rel = str_replace('\\', '/', (string)$rel);
            // Path traversal guard: session files stay inside the temp dir.
            if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) continue;
            $dest = $dir . '/' . $rel;
            $parent = dirname($dest);
            if (!is_dir($parent)) mkdir($parent, 0700, true);
            file_put_contents($dest, (string)base64_decode((string)$b64, true));
            chmod($dest, 0600);
        }
    }

    public function logout(): void {
        try {
            if (is_object($this->api) && method_exists($this->api, 'logout')) $this->api->logout();
        } catch (Throwable) { /* local wipe still happens */ }
    }

    public function close(): void {
        $this->api = null;
        if (!isset($this->dir) || !is_dir($this->dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isDir()) @rmdir($file->getPathname());
            else @unlink($file->getPathname());
        }
        @rmdir($this->dir);
    }

    /** Map MTProto errors to clear Persian; never echo secrets/phone/code. */
    private static function mapError(Throwable $e): GiftLoginException {
        if ($e instanceof GiftLoginException) return $e;
        $msg = $e->getMessage();
        if (preg_match('/FLOOD_WAIT_(\d+)/', $msg, $m)) {
            return new GiftLoginException(
                'تلگرام موقتاً محدود کرده؛ حدود ' . (int)$m[1] . ' ثانیه صبر کن و دوباره تلاش کن.',
                'flood_wait', 429);
        }
        $map = [
            'PHONE_NUMBER_INVALID' => ['شماره موبایل درست نیست؛ با کد کشور و + وارد کن.', 'invalid_phone'],
            'PHONE_CODE_INVALID' => ['کد تأیید اشتباه است؛ کد تازه‌ای که برای اکانت فروش آمده را وارد کن.', 'invalid_code'],
            'PHONE_CODE_EXPIRED' => ['کد تأیید منقضی شده؛ دوباره شماره را وارد کن تا کد تازه بیاید.', 'code_expired'],
            'PASSWORD_HASH_INVALID' => ['رمز دوم اشتباه است؛ دوباره با دقت وارد کن.', 'invalid_password'],
            'SESSION_PASSWORD_NEEDED' => ['این اکانت رمز دوم دارد؛ رمز دوم را وارد کن.', 'need_2fa'],
            'PHONE_NUMBER_BANNED' => ['این شماره از طرف تلگرام محدود/بن شده و وصل نمی‌شود.', 'phone_banned'],
            'AUTH_KEY_UNREGISTERED' => ['نشست اکانت از طرف تلگرام باطل شده؛ دوباره اکانت را وصل کن.', 'session_revoked'],
            'USER_DEACTIVATED' => ['این اکانت تلگرام غیرفعال شده است.', 'user_deactivated'],
        ];
        foreach ($map as $code => [$fa, $err]) {
            if (str_contains($msg, $code)) return new GiftLoginException($fa, $err);
        }
        // Generic: do not leak library internals (may contain phone/session paths).
        return new GiftLoginException(
            'اتصال به تلگرام انجام نشد؛ اینترنت سرور و تنظیمات GIFT_TELEGRAM_API_ID/HASH را بررسی کن و دوباره تلاش کن.',
            'telegram_error', 502);
    }
}
