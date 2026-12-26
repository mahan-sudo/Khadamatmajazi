<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/backup.php';

// Usage: BACKUP_ENCRYPTION_KEY=<base64-32-bytes> php bin/backup.php [output-path]
// The key comes from env only and is NOT stored in the backup file.
// Keep the key separate from the server and from the backup files.
$out = $argv[1] ?? (dirname(__DIR__) . '/backups/backup-' . date('Ymd-His') . '.blubk');
$publicDir = realpath(dirname(__DIR__) . '/public');
$outDir = dirname($out);
if (!is_dir($outDir)) mkdir($outDir, 0700, true);
$realOutDir = realpath($outDir);
if ($publicDir && $realOutDir && str_starts_with($realOutDir, $publicDir)) {
    fwrite(STDERR, "بکاپ نباید داخل پوشه عمومی (public) ذخیره شود.\n");
    exit(1);
}
$encrypted = backup_encrypt(backup_dump_sql(db()));
file_put_contents($out, $encrypted, LOCK_EX);
chmod($out, 0600);
echo "بکاپ رمزنگاری‌شده ساخته شد: $out (" . strlen($encrypted) . " بایت)\n";
echo "کلید بکاپ را جدا از سرور و جدا از این فایل نگه دار؛ بدون کلید، بازیابی ممکن نیست.\n";
