<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Railway: the initial admin is created AUTOMATICALLY from the
// ADMIN_USERNAME / ADMIN_PASSWORD variables on every deploy; never run
// this by hand there. Kept only for cPanel manual installs.
$admin = ensure_admin(db());
if ($admin === null) {
    fwrite(STDERR, "ADMIN_USERNAME و ADMIN_PASSWORD در env لازم است (خالی نباشند).\n");
    exit(1);
}
echo "ادمین ساخته/به‌روز شد: $admin\n";
