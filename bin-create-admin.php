<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Railway: the initial admin is created AUTOMATICALLY from the
// ADMIN_USERNAME / ADMIN_PASSWORD variables on every deploy; never run
// this by hand there. Kept only for cPanel manual installs.
$admin = ensure_admin(db());
if ($admin === null) {
    fwrite(STDERR, "ADMIN_USERNAME و ADMIN_PASSWORD (حداقل ۱۲ نویسه) در env لازم است.\n");
    exit(1);
}
echo "ادمین ساخته/به‌روز شد: $admin\n";
