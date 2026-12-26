<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/backup.php';

// Usage: BACKUP_ENCRYPTION_KEY=<base64-32-bytes> RESTORE_CONFIRM=yes \
//        php bin/restore.php /path/to/backup-....blubk
// Restores into the database from DATABASE_URL / DB_* env. This REPLACES
// current data, so it refuses to run without RESTORE_CONFIRM=yes.
// First test restores on a throwaway database, never straight on production.
$file = $argv[1] ?? '';
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "مسیر فایل بکاپ را بده: php bin/restore.php <backup.blubk>\n");
    exit(1);
}
if (env('RESTORE_CONFIRM') !== 'yes') {
    fwrite(STDERR, "بازیابی داده فعلی را جایگزین می‌کند؛ برای ادامه RESTORE_CONFIRM=yes بگذار.\n");
    exit(1);
}
try {
    $sql = backup_decrypt((string)file_get_contents($file));
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$pdo = db();
$pdo->beginTransaction();
try {
    $pdo->exec($sql);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'بازیابی ناموفق بود و چیزی تغییر نکرد: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "بکاپ رمزگشایی و بازیابی شد.\n";
