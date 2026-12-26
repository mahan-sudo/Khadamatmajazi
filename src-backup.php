<?php
declare(strict_types=1);

/**
 * Encrypted database backup.
 *
 * The backup file ALONE reveals nothing: the SQL dump is encrypted with
 * libsodium secretbox (XSalsa20-Poly1305) using BACKUP_ENCRYPTION_KEY,
 * which is a DIFFERENT env key from DATA_ENCRYPTION_KEY and is never
 * written into the backup, the source, or the database.
 *
 * Keep BACKUP_ENCRYPTION_KEY somewhere safe and SEPARATE from the server
 * and from the backup files (password manager / offline note). If the key
 * is lost, the backup cannot be restored — by design.
 *
 * File format: "BLUBK1\n" + base64(nonce || ciphertext)
 * Plaintext:   "sha256:<hex>\n" + SQL dump   (checksum verified on restore)
 */

function backup_key(): string {
    $raw = env('BACKUP_ENCRYPTION_KEY');
    if ($raw === '') throw new RuntimeException('BACKUP_ENCRYPTION_KEY در env تنظیم نشده است');
    $key = base64_decode($raw, true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('BACKUP_ENCRYPTION_KEY باید base64 دقیقاً ۳۲ بایت باشد');
    }
    if (env('DATA_ENCRYPTION_KEY') !== '' && hash_equals(env('DATA_ENCRYPTION_KEY'), $raw)) {
        throw new RuntimeException('کلید بکاپ باید با کلید داده فرق داشته باشد');
    }
    return $key;
}

function backup_encrypt(string $sql): string {
    $plain = 'sha256:' . hash('sha256', $sql) . "\n" . $sql;
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plain, $nonce, backup_key());
    return "BLUBK1\n" . base64_encode($nonce . $cipher) . "\n";
}

function backup_decrypt(string $fileContents): string {
    if (!str_starts_with($fileContents, "BLUBK1\n")) {
        throw new RuntimeException('فایل بکاپ معتبر نیست');
    }
    $blob = base64_decode(trim(substr($fileContents, 7)), true);
    if ($blob === false || strlen($blob) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        throw new RuntimeException('فایل بکاپ خراب است');
    }
    $plain = sodium_crypto_secretbox_open(
        substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        backup_key()
    );
    if ($plain === false) {
        throw new RuntimeException('رمزگشایی بکاپ ناموفق بود؛ کلید بکاپ اشتباه است یا فایل دستکاری شده');
    }
    [$head, $sql] = array_pad(explode("\n", $plain, 2), 2, '');
    if (!str_starts_with($head, 'sha256:') || !hash_equals(substr($head, 7), hash('sha256', $sql))) {
        throw new RuntimeException('چک‌سام بکاپ نمی‌خواند؛ فایل خراب است');
    }
    return $sql;
}

/** Logical SQL dump via PDO (no pg_dump binary needed on cPanel/Railway). */
function backup_dump_sql(PDO $pdo): string {
    $tables = ['admins', 'login_attempts', 'users', 'services', 'orders',
               'wallet_ledger', 'settings', 'audit_log', 'rate_limits'];
    $out = "-- Blu Telegram Services encrypted-backup payload\n"
         . file_get_contents(dirname(__DIR__) . '/database/schema.sql') . "\n"
         . "TRUNCATE audit_log,wallet_ledger,orders,users,services,settings,"
         . "admins,login_attempts,rate_limits RESTART IDENTITY CASCADE;\n";
    foreach ($tables as $table) {
        $rows = $pdo->query("SELECT * FROM $table")->fetchAll();
        foreach ($rows as $row) {
            $cols = array_keys($row);
            $vals = array_map(function ($v) use ($pdo) {
                if ($v === null) return 'NULL';
                if (is_bool($v)) return $v ? 'TRUE' : 'FALSE';
                return $pdo->quote((string)$v);
            }, array_values($row));
            $out .= "INSERT INTO $table(" . implode(',', $cols) . ') VALUES ('
                  . implode(',', $vals) . ") ON CONFLICT DO NOTHING;\n";
        }
        // Keep serial sequences ahead of restored ids (tables with an id only).
        if (in_array($table, ['admins', 'login_attempts', 'users', 'services',
                              'orders', 'wallet_ledger', 'audit_log'], true)) {
            $out .= "SELECT setval(pg_get_serial_sequence('$table','id'),"
                  . " COALESCE((SELECT MAX(id) FROM $table),1), true);\n";
        }
    }
    return $out;
}
