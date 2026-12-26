<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
// Railway: migration runs AUTOMATICALLY on every deploy; never run this by
// hand there. Kept only for cPanel, where there is no container entrypoint.
run_migration(db());
echo "مهاجرت دیتابیس انجام شد.\n";
