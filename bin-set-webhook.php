<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

// Automatic startup entrypoint. On Railway the container runs this by
// itself on every deploy (see Dockerfile CMD) — Mahan never runs it by
// hand and needs no shell. It waits for PostgreSQL, runs the migration,
// creates/updates the initial admin from ADMIN_USERNAME/ADMIN_PASSWORD,
// and sets the Telegram webhook. Missing variables are named clearly in
// the deploy log and on /health. (The historical filename is kept so the
// 21-file mobile flat upload stays exactly the same list.)
$opts = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (preg_match('/^--(db-attempts|db-sleep|tg-attempts|tg-sleep)=(\d+)$/', $arg, $m)) {
        $opts[str_replace('-', '_', $m[1])] = (int)$m[2];
    }
}
$result = auto_startup(
    fn(string $line) => fwrite(STDOUT, "[startup] $line\n"),
    null,
    $opts
);
exit($result['ok'] ? 0 : 1);
