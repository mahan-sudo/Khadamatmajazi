<?php
declare(strict_types=1);

/**
 * Field-level protection for sensitive user data.
 *
 * Keys live ONLY in environment variables (Railway Variables / cPanel .env
 * outside public_html). They are never written to source, the database,
 * logs, the admin panel, or a backup file.
 *
 * DATA_ENCRYPTION_KEY: any non-empty string the owner chooses (no minimum
 * length; a base64 string of exactly 32 random bytes is also accepted
 * as-is, anything else is stretched to a 32-byte key with SHA-256).
 * The owner does not need to memorise it: it stays in Variables; keep one
 * copy noted somewhere safe, separate from server and backups, because
 * without it encrypted fields cannot be read back.
 */
function derive_key(string $raw, string $label): string {
    $decoded = base64_decode($raw, true);
    if ($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        && base64_encode($decoded) === $raw) {
        return $decoded; // canonical base64-32 key, used directly
    }
    if (trim($raw) === '') {
        throw new RuntimeException('کلید رمزنگاری در env خالی است');
    }
    return hash('sha256', $label . "\0" . $raw, true);
}
function data_key(): string {
    $raw = env('DATA_ENCRYPTION_KEY');
    if ($raw === '') throw new RuntimeException('DATA_ENCRYPTION_KEY در env تنظیم نشده است');
    return derive_key($raw, 'blu-data-key');
}

/** Encrypt one sensitive field (XSalsa20-Poly1305 via libsodium secretbox). */
function encrypt_field(?string $plain): ?string {
    if ($plain === null || $plain === '') return $plain;
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plain, $nonce, data_key());
    return 'enc:v1:' . base64_encode($nonce . $cipher);
}

function decrypt_field(?string $stored): ?string {
    if ($stored === null || $stored === '') return $stored;
    if (!str_starts_with($stored, 'enc:v1:')) return $stored; // legacy plaintext row
    $blob = base64_decode(substr($stored, 7), true);
    if ($blob === false || strlen($blob) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $plain = sodium_crypto_secretbox_open(
        substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        data_key()
    );
    return $plain === false ? null : $plain;
}

/**
 * One-way lookup hash for values we must find by equality (telegram_id)
 * without storing them in plaintext. HMAC with a separate env pepper, so a
 * leaked database alone does not let an attacker brute-force telegram ids.
 * TOKEN_PEPPER: any non-empty string from env, different from every other key.
 */
function lookup_hash(string $value): string {
    $pepper = env('TOKEN_PEPPER');
    if (trim($pepper) === '') throw new RuntimeException('TOKEN_PEPPER در env تنظیم نشده است');
    return hash_hmac('sha256', $value, $pepper);
}

/** Hash for any bearer token we ever store (never store the token itself). */
function hash_token(string $token): string {
    return lookup_hash('token:' . $token);
}

/** Create/find a shop user without plaintext telegram id / username / name. */
function upsert_user(PDO $pdo, int $telegramId, string $username = '', string $displayName = ''): array {
    $hash = lookup_hash('telegram:' . $telegramId);
    $st = $pdo->prepare('SELECT * FROM users WHERE telegram_id_hash=?');
    $st->execute([$hash]);
    if ($row = $st->fetch()) return $row;
    $pdo->prepare('INSERT INTO users(telegram_id_hash,telegram_id_enc,username_enc,display_name_enc)
                   VALUES (?,?,?,?) ON CONFLICT (telegram_id_hash) DO NOTHING')
        ->execute([$hash, encrypt_field((string)$telegramId),
                   encrypt_field($username), encrypt_field($displayName)]);
    $st->execute([$hash]);
    return $st->fetch();
}

/** Decrypted display values for the admin panel only (never for logs/API). */
function user_display(array $row): array {
    return [
        'telegram_id' => decrypt_field($row['telegram_id_enc'] ?? null),
        'username' => decrypt_field($row['username_enc'] ?? null),
        'display_name' => decrypt_field($row['display_name_enc'] ?? null),
    ];
}

function mask_tail(?string $value, int $keep = 3): string {
    $value = (string)$value;
    if (strlen($value) <= $keep) return '•••';
    return '•••' . substr($value, -$keep);
}

/** Strip anything secret-looking before it can reach audit details or logs. */
function redact_sensitive(mixed $value): mixed {
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = preg_match('/pass|secret|token|api[_-]?key|seed|cookie|authorization|private|phone|otp|verification|2fa|session/i', (string)$k)
                ? '[redacted]' : redact_sensitive($v);
        }
        return $out;
    }
    if (is_string($value)) {
        // Telegram bot token / long bearer-looking strings never belong in logs.
        $value = preg_replace('/\b\d{6,}:[A-Za-z0-9_-]{30,}\b/', '[redacted]', $value);
        $value = preg_replace('/(Bearer\s+)[A-Za-z0-9._-]{16,}/i', '$1[redacted]', $value);
    }
    return $value;
}

function security_headers(bool $isHttps): void {
    header_remove('X-Powered-By');
    header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store');
    if ($isHttps) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/** Fixed-window rate limit in PostgreSQL (works on Railway and cPanel). */
function rate_limit(PDO $pdo, string $bucket, int $maxPerMinute): bool {
    $key = hash('sha256', $bucket);
    $st = $pdo->prepare(
        "INSERT INTO rate_limits(bucket_key,window_start,hits)
         VALUES (?, date_trunc('minute', now()), 1)
         ON CONFLICT (bucket_key, window_start)
         DO UPDATE SET hits = rate_limits.hits + 1
         RETURNING hits");
    $st->execute([$key]);
    return (int)$st->fetch()['hits'] <= $maxPerMinute;
}
