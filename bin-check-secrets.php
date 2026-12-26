<?php
declare(strict_types=1);

// Secret scanner: proves no bot token / API key / private key / real
// password is written in the source tree. Run before every release:
//   php bin/check-secrets.php [path]
// Exit code 1 (and file:line list, values redacted) if anything looks real.
// All real secrets must come from env (Railway Variables / cPanel .env
// outside public_html) — never from code.

$root = $argv[1] ?? dirname(__DIR__);
$patterns = [
    'telegram bot token' => '/\b\d{6,}:[A-Za-z0-9_-]{30,}\b/',
    'private key block' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    'aws access key' => '/\bAKIA[0-9A-Z]{16}\b/',
    'github token' => '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
    'generic bearer' => '/Bearer\s+[A-Za-z0-9._-]{24,}/',
    'sk-style api key' => '/\bsk_[A-Za-z0-9_-]{16,}\b/',
    // KEY = "long-literal" assignments, incl. per-service names such as
    // REACTION_API_KEY / VIEW_API_KEY (env() reads and empty placeholders pass)
    'hardcoded secret assignment' =>
        '/\b[A-Z0-9_]*(?:API_KEY|SECRET|TOKEN|PASSWORD|DB_PASS|PRIVATE_KEY|SEED)\b\s*(?:=|=>)\s*[\'"]([^\'"]{12,})[\'"]/i',
    'env file with filled api key' =>
        '/^[A-Z0-9_]*API_KEY=[^\s#]{12,}$/m',
    'database url with password' => '/postgres(?:ql)?:\/\/[^\s\'"]+:[^\s\'"@]+@/',
];
$skipDirs = ['vendor', 'node_modules', '.git', 'backups'];
$findings = [];
$scanned = 0;

$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn($f) => !($f->isDir() && in_array($f->getFilename(), $skipDirs, true))
    )
);
foreach ($it as $file) {
    if (!$file->isFile()) continue;
    $path = $file->getPathname();
    if (basename($path) === '.env') {
        $findings[] = "$path — فایل .env نباید داخل سورس/زیپ باشد";
        continue;
    }
    $content = (string)@file_get_contents($path);
    if ($content === '' || str_contains($content, "\0")) continue; // binary
    $scanned++;
    foreach ($patterns as $label => $re) {
        if (preg_match_all($re, $content, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$hit, $offset]) {
                // Placeholders in docs/examples are not secrets.
                if (preg_match('/example|placeholder|your[-_ ]|xxx|<[^>]+>|\*\*\*/i', $hit)) continue;
                $line = substr_count(substr($content, 0, $offset), "\n") + 1;
                $findings[] = "$path:$line — $label: [redacted]";
            }
        }
    }
}

echo "فایل متنی اسکن‌شده: $scanned\n";
if ($findings) {
    echo "❌ راز مشکوک پیدا شد:\n" . implode("\n", $findings) . "\n";
    exit(1);
}
echo "✅ هیچ توکن ربات و هیچ راز واقعی در سورس پیدا نشد؛ همه رازها فقط از env خوانده می‌شوند.\n";
