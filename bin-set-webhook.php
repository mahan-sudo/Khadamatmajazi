<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/bot.php';

// Run once after deploy (Railway Shell / cPanel Terminal), with env set:
//   BOT_TOKEN, TELEGRAM_WEBHOOK_SECRET, PUBLIC_BASE_URL=https://your-domain
// The token is read from env only and is never printed.
$base = rtrim(env('PUBLIC_BASE_URL'), '/');
$secret = env('TELEGRAM_WEBHOOK_SECRET');
if (!str_starts_with($base, 'https://')) {
    fwrite(STDERR, "PUBLIC_BASE_URL باید https باشد (مثلاً https://example.com)\n");
    exit(1);
}
if (strlen($secret) < 32) {
    fwrite(STDERR, "TELEGRAM_WEBHOOK_SECRET باید حداقل ۳۲ کاراکتر تصادفی باشد\n");
    exit(1);
}
$me = tg_api('getMe', []);
echo 'ربات: @' . ($me['username'] ?? '?') . "\n";
tg_api('setWebhook', [
    'url' => $base . '/telegram/webhook',
    'secret_token' => $secret,
    'allowed_updates' => ['message', 'callback_query'],
    'drop_pending_updates' => true,
]);
echo "وبهوک تنظیم شد: $base/telegram/webhook\n";
$info = tg_api('getWebhookInfo', []);
echo 'وضعیت وبهوک: ' . (($info['url'] ?? '') !== '' ? 'فعال' : 'نامشخص')
    . '، آپدیت در انتظار: ' . (int)($info['pending_update_count'] ?? 0) . "\n";
