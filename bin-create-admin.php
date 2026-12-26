<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Usage: ADMIN_USERNAME=mahan ADMIN_PASSWORD='...' php bin/create-admin.php
$u = env('ADMIN_USERNAME'); $p = env('ADMIN_PASSWORD');
if ($u === '' || strlen($p) < 12) { fwrite(STDERR, "ADMIN_USERNAME و ADMIN_PASSWORD (حداقل ۱۲ نویسه) لازم است.\n"); exit(1); }
db()->prepare("INSERT INTO admins(username,password_hash,role) VALUES (?,?, 'super_admin')
  ON CONFLICT(username) DO UPDATE SET password_hash=EXCLUDED.password_hash, role='super_admin', is_active=TRUE")
  ->execute([$u, password_hash($p, PASSWORD_ARGON2ID)]);
echo "ادمین ساخته/به‌روز شد: $u\n";
