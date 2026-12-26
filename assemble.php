<?php
declare(strict_types=1);
// Mobile flat-upload assembler.
//
// Mahan only has a phone: GitHub's mobile upload flattens folders, so the
// mobile zip contains ONLY uniquely-named flat files in one level
// (src-bootstrap.php, bin-migrate.php, public-index.php, ...). This script
// rebuilds the real folder structure from those flat files. It runs
// automatically inside the Docker build on Railway, and can also be run by
// hand after a flat upload to cPanel:  php assemble.php
//
// If the files already have their folder structure, it is a no-op.
// It only ever touches the fixed list below — no user input, no secrets.

$root = __DIR__;
$map = [
    'public-index.php'        => 'public/index.php',
    'public.htaccess'         => 'public/.htaccess',
    'src-bootstrap.php'       => 'src/bootstrap.php',
    'src-security.php'        => 'src/security.php',
    'src-backup.php'          => 'src/backup.php',
    'src-bot.php'             => 'src/bot.php',
    'src-providers.php'       => 'src/providers.php',
    'src-gift_account.php'    => 'src/gift_account.php',
    'database-schema.sql'     => 'database/schema.sql',
    'bin-migrate.php'         => 'bin/migrate.php',
    'bin-create-admin.php'    => 'bin/create-admin.php',
    'bin-worker.php'          => 'bin/worker.php',
    'bin-backup.php'          => 'bin/backup.php',
    'bin-restore.php'         => 'bin/restore.php',
    'bin-set-webhook.php'     => 'bin/set-webhook.php',
    'bin-check-secrets.php'   => 'bin/check-secrets.php',
];

$flat = 0;
foreach ($map as $flatName => $dest) {
    if (is_file($root . '/' . $flatName)) $flat++;
}
if ($flat === 0) {
    // Already structured (normal upload / local checkout): verify and exit.
    foreach ($map as $dest) {
        if (!is_file($root . '/' . $dest)) {
            fwrite(STDERR, "assemble: missing $dest and no flat file to build it from\n");
            exit(1);
        }
    }
    echo "assemble: folder structure already present, nothing to do\n";
    exit(0);
}
if ($flat !== count($map)) {
    // Partial flat upload: fail loudly instead of half-building the app.
    foreach ($map as $flatName => $dest) {
        if (!is_file($root . '/' . $flatName) && !is_file($root . '/' . $dest)) {
            fwrite(STDERR, "assemble: missing file $flatName (needed for $dest)\n");
        }
    }
    fwrite(STDERR, "assemble: incomplete flat upload ($flat/" . count($map) . " files)\n");
    exit(1);
}
foreach ($map as $flatName => $dest) {
    $src = $root . '/' . $flatName;
    $dst = $root . '/' . $dest;
    $dir = dirname($dst);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        fwrite(STDERR, "assemble: cannot create $dir\n");
        exit(1);
    }
    if (!rename($src, $dst)) {
        fwrite(STDERR, "assemble: cannot move $flatName to $dest\n");
        exit(1);
    }
}
echo "assemble: rebuilt folder structure from " . count($map) . " flat files\n";
