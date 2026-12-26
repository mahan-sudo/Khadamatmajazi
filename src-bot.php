<?php
declare(strict_types=1);

/**
 * Telegram bot for Blu Telegram Services.
 *
 * BOT_TOKEN is read ONLY from env (Railway Variables / cPanel .env outside
 * public_html). It is never written in source, the database, logs, or the
 * admin panel. The webhook is verified with TELEGRAM_WEBHOOK_SECRET
 * (X-Telegram-Bot-Api-Secret-Token), every update_id is processed at most
 * once, and purchases reuse the atomic create_order() with an idempotency
 * key derived from the confirmation nonce, so double taps / parallel
 * callbacks never debit twice. Providers that are not connected reject
 * BEFORE any debit with a clear «متصل نیست» message.
 */

function bot_token(): string {
    $t = env('BOT_TOKEN');
    if ($t === '') throw new RuntimeException('BOT_TOKEN در env تنظیم نشده است');
    return $t;
}

/** Real Telegram API call. Token travels only in the request URL to Telegram. */
function tg_api(string $method, array $params): array {
    // TELEGRAM_API_BASE exists only so tests can use a local mock server;
    // it is never needed in Railway Variables. Anything that is not the
    // real Telegram host or a localhost mock is ignored, so the token can
    // never be redirected to a third party by a stray variable.
    $base = rtrim(env('TELEGRAM_API_BASE', 'https://api.telegram.org'), '/');
    if (!preg_match('#^(https://api\.telegram\.org|http://(127\.0\.0\.1|localhost)(:\d+)?)$#', $base)) {
        $base = 'https://api.telegram.org';
    }
    $url = $base . '/bot' . bot_token() . '/' . $method;
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => json_encode($params, JSON_UNESCAPED_UNICODE),
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $res = $raw === false ? null : json_decode($raw, true);
    if (!is_array($res) || empty($res['ok'])) {
        // Never log the URL (it contains the token) or the raw response body.
        error_log('telegram api error: ' . $method);
        throw new RuntimeException('خطا در ارتباط با تلگرام');
    }
    // Some methods (setWebhook) return result:true instead of an object.
    return is_array($res['result'] ?? null) ? $res['result'] : [];
}

function fa_digits(string $s): string {
    return strtr($s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                      '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                      ','=>'', '٬'=>'', ' '=>'']);
}
function toman_fa(int $n): string { return number_format($n) . ' تومان'; }

function bot_state(PDO $pdo, int $userId): array {
    $st = $pdo->prepare('SELECT state,data FROM bot_states WHERE user_id=?');
    $st->execute([$userId]);
    $row = $st->fetch();
    if (!$row) return ['state' => 'idle', 'data' => []];
    return ['state' => $row['state'], 'data' => json_decode($row['data'], true) ?: []];
}
function bot_set_state(PDO $pdo, int $userId, string $state, array $data = []): void {
    $pdo->prepare('INSERT INTO bot_states(user_id,state,data,updated_at) VALUES (?,?,?::jsonb,now())
                   ON CONFLICT (user_id) DO UPDATE SET state=EXCLUDED.state, data=EXCLUDED.data, updated_at=now()')
        ->execute([$userId, $state, json_encode($data, JSON_UNESCAPED_UNICODE)]);
}

/**
 * Bot admin = the numeric Telegram id in env ADMIN_TELEGRAM_ID (Railway
 * Variables / cPanel .env). Empty or non-numeric => nobody is bot admin and
 * the «پنل ادمین» button is shown to no one. This is checked on the server
 * for every admin callback/message, not just by hiding the button.
 */
function is_bot_admin(int $telegramId): bool {
    $admin = trim(env('ADMIN_TELEGRAM_ID'));
    if ($admin === '' || !ctype_digit($admin) || $telegramId <= 0) return false;
    return hash_equals($admin, (string)$telegramId);
}

function back_button(string $callback = 'menu:main'): array {
    // Telegram Bot API button style: danger is the red style. Older
    // Telegram clients that do not know styles simply show a normal button.
    return ['text' => 'بازگشت↸', 'callback_data' => $callback, 'style' => 'danger'];
}
function back_keyboard(string $callback = 'menu:main'): array {
    return ['inline_keyboard' => [[back_button($callback)]]];
}
function main_keyboard(bool $isAdmin = false): array {
    // Persistent reply keyboard at the bottom of the chat. Sending it on
    // /start replaces any reply keyboard Telegram kept from an older bot
    // version; the previous inline-only main menu looked almost identical
    // to the old one, so users could not tell the menu had changed.
    $rows = [
        [['text' => 'خرید خدمات', 'style' => 'primary']],
        [['text' => 'کیف پول'], ['text' => 'سفارش‌ها']],
        [['text' => 'پشتیبانی']],
    ];
    // Below the services, only for the admin (ADMIN_TELEGRAM_ID).
    if ($isAdmin) $rows[] = [['text' => 'پنل ادمین']];
    return [
        'keyboard' => $rows,
        'resize_keyboard' => true,
        'is_persistent' => true,
        'input_field_placeholder' => 'از منوی پایین انتخاب کنید',
    ];
}
function admin_back_keyboard(): array {
    return back_keyboard('admin:panel');
}

/** Our own category layout for the shop; service rows stay in the database. */
function service_categories(): array {
    return [
        'stars_gift' => [
            'title' => 'استارز و گیفت',
            'intro' => 'مورد را انتخاب کنید.',
            'codes' => ['stars', 'gift_stars'],
        ],
        'channel' => [
            'title' => 'خدمات کانال',
            'intro' => 'خدمت را انتخاب کنید.',
            'codes' => ['channel_views', 'channel_reactions', 'stars_reaction'],
        ],
        'premium' => [
            'title' => 'پرمیوم تلگرام',
            'intro' => 'مدت اشتراک را انتخاب کنید.',
            'codes' => ['premium_3', 'premium_6', 'premium_12'],
        ],
        'crypto' => [
            'title' => 'ارز دیجیتال',
            'intro' => 'ارز را انتخاب کنید.',
            'codes' => ['gram', 'trx'],
        ],
    ];
}
function service_category_key(string $code): string {
    foreach (service_categories() as $key => $category) {
        if (in_array($code, $category['codes'], true)) return $key;
    }
    return 'stars_gift';
}
function service_display_name(array $svc): string {
    return [
        'stars' => 'استارز تلگرام',
        'stars_reaction' => 'ری‌اکشن استارزی',
        'gift_stars' => 'گیفت استارزی',
        'channel_views' => 'ویو پست کانال',
        'channel_reactions' => 'ری‌اکشن پست کانال',
        'gram' => 'GRAM',
        'trx' => 'TRX',
        'premium_3' => 'پرمیوم ۳ ماهه',
        'premium_6' => 'پرمیوم ۶ ماهه',
        'premium_12' => 'پرمیوم ۱۲ ماهه',
    ][(string)($svc['code'] ?? '')] ?? (string)$svc['title_fa'];
}
function service_button_label(array $svc): string {
    // Name and price only. In particular, channel views/reactions carry no
    // order code and no origin label.
    return service_display_name($svc) . ' — ' . toman_fa((int)$svc['price_toman']);
}

function target_prompt(string $code): string {
    return match (true) {
        in_array($code, ['stars', 'gift_stars', 'premium_3', 'premium_6', 'premium_12'], true)
            => "نام کاربری گیرنده را ارسال کنید.\nنمونه: @username",
        in_array($code, ['stars_reaction', 'channel_views', 'channel_reactions'], true)
            => "لینک مستقیم پست را ارسال کنید.\nنمونه: https://t.me/channel/123\n\nکانال باید عمومی باشد و پست تا پایان تحویل در دسترس بماند.",
        $code === 'gram' => "آدرس کیف پول مقصد GRAM را ارسال کنید.\nپیش از ارسال، آدرس را یک بار با دقت بررسی کنید.",
        $code === 'trx' => "آدرس کیف پول مقصد TRX را ارسال کنید.\nپیش از ارسال، آدرس را یک بار با دقت بررسی کنید.",
        default => 'مقصد سفارش را ارسال کنید.',
    };
}
function valid_target(string $code, string $target): bool {
    $target = trim($target);
    if ($target === '' || strlen($target) > 255) return false;
    if (in_array($code, ['stars', 'gift_stars', 'premium_3', 'premium_6', 'premium_12'], true)) {
        return (bool)preg_match('/^@?[A-Za-z][A-Za-z0-9_]{4,31}$/', $target);
    }
    if (in_array($code, ['stars_reaction', 'channel_views', 'channel_reactions'], true)) {
        return (bool)preg_match('#^https://t\.me/[A-Za-z0-9_]+/\d+$#', $target);
    }
    if ($code === 'gram') return (bool)preg_match('/^[A-Za-z0-9_-]{40,70}$/', $target);
    if ($code === 'trx') return (bool)preg_match('/^T[A-Za-z0-9]{33}$/', $target);
    return true;
}

function order_status_fa(string $s): string {
    return ['pending_delivery' => 'در انتظار تحویل', 'delivering' => 'در حال تحویل',
            'delivered' => 'تحویل‌شده', 'failed' => 'ناموفق', 'refunded' => 'بازگشت وجه',
            'cancelled' => 'لغوشده'][$s] ?? $s;
}

/**
 * Handle one Telegram update. $send(string $method, array $params) is
 * injectable so tests simulate updates without a real bot token.
 * Returns false when the update was a replay (already processed).
 */
function bot_handle_update(PDO $pdo, array $update, callable $send): bool {
    $updateId = (int)($update['update_id'] ?? 0);
    if ($updateId <= 0) return false;
    // Replay guard: each update_id is processed at most once, even if
    // Telegram retries the webhook or an attacker replays a captured body.
    $st = $pdo->prepare('INSERT INTO processed_updates(update_id) VALUES (?) ON CONFLICT DO NOTHING');
    $st->execute([$updateId]);
    if ($st->rowCount() !== 1) return false;

    $msg = $update['message'] ?? null;
    $cb = $update['callback_query'] ?? null;
    $from = $cb['from'] ?? $msg['from'] ?? null;
    $chatId = (int)($cb['message']['chat']['id'] ?? $msg['chat']['id'] ?? 0);
    if (!$from || $chatId === 0 || !empty($from['is_bot'])) return true;
    if (($msg['chat']['type'] ?? $cb['message']['chat']['type'] ?? 'private') !== 'private') return true;

    $user = upsert_user($pdo, (int)$from['id'], (string)($from['username'] ?? ''),
        trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')));
    $userId = (int)$user['id'];
    $isAdmin = is_bot_admin((int)$from['id']);
    if ($user['is_blocked']) {
        $send('sendMessage', ['chat_id' => $chatId, 'text' => 'دسترسی حساب شما محدود شده است. برای بررسی موضوع، با پشتیبانی در تماس باشید.']);
        return true;
    }
    $reply = fn(string $text, ?array $kb = null) => $send('sendMessage',
        ['chat_id' => $chatId, 'text' => $text] + ($kb ? ['reply_markup' => $kb] : []));

    $showMain = function () use ($reply, $pdo, $userId, $isAdmin, $from) {
        bot_set_state($pdo, $userId, 'idle');
        $st = $pdo->prepare("SELECT value FROM settings WHERE key='shop_name'");
        $st->execute();
        $shop = trim((string)($st->fetch()['value'] ?? '')) ?: 'Blu Telegram Services';
        $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
        $name = trim((string)($from['first_name'] ?? ''));
        $hello = $name !== '' ? "سلام {$name}، خوش آمدید." : 'سلام، خوش آمدید.';
        $reply("{$shop}\n\n{$hello}\nموجودی کیف پول: " . toman_fa($bal)
            . "\n\nاز منوی پایین صفحه شروع کنید."
            . "\nنسخه منو: " . APP_VERSION, main_keyboard($isAdmin));
    };
    $showServices = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'idle');
        $buttons = [];
        foreach (service_categories() as $key => $category) {
            $buttons[] = ['text' => $category['title'], 'callback_data' => 'cat:' . $key];
        }
        $kb = array_chunk($buttons, 2);
        $kb[] = [back_button('menu:main')];
        $reply("خرید خدمات\n\nدسته را انتخاب کنید.", ['inline_keyboard' => $kb]);
    };
    $showCategory = function (string $key) use ($reply, $pdo, $userId) {
        $categories = service_categories();
        if (!isset($categories[$key])) $key = 'stars_gift';
        bot_set_state($pdo, $userId, 'idle');
        $category = $categories[$key];
        $marks = implode(',', array_fill(0, count($category['codes']), '?'));
        $st = $pdo->prepare("SELECT * FROM services WHERE code IN ($marks)");
        $st->execute($category['codes']);
        $byCode = [];
        foreach ($st->fetchAll() as $row) $byCode[$row['code']] = $row;
        // Sellable services are buttons (name + price only). Services that
        // are not connected yet never become a long wall of «متصل نیست»
        // buttons: they are one short «به‌زودی» list in the text.
        $kb = [];
        $soon = [];
        foreach ($category['codes'] as $code) {
            if (!isset($byCode[$code])) continue;
            $svc = $byCode[$code];
            if (service_ready($svc)) {
                $kb[] = [['text' => service_button_label($svc), 'callback_data' => 'svc:' . $code]];
            } else {
                $soon[] = (int)$svc['price_toman'] > 0
                    ? service_button_label($svc)
                    : service_display_name($svc);
            }
        }
        $readyCount = count($kb);
        $kb[] = [back_button('menu:services')];
        $text = $category['title'] . "\n\n"
            . ($readyCount === 0
                ? 'فعلاً خدمتی در این دسته فعال نیست.'
                : $category['intro']);
        if ($soon) $text .= "\n\nبه‌زودی:\n" . implode("\n", $soon);
        $reply($text, ['inline_keyboard' => $kb]);
    };
    $showWallet = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'idle');
        $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
        $st = $pdo->prepare('SELECT kind,amount_toman,note,created_at FROM wallet_ledger WHERE user_id=? ORDER BY id DESC LIMIT 5');
        $st->execute([$userId]);
        $text = "کیف پول\n\nموجودی فعلی: " . toman_fa($bal)
            . "\n\nبرای افزایش موجودی، از بخش پشتیبانی درخواست شارژ ثبت کنید.";
        $rows = $st->fetchAll();
        if ($rows) {
            $kinds = ['purchase' => 'خرید', 'refund' => 'بازگشت وجه',
                      'admin_adjust' => 'تغییر موجودی', 'topup' => 'شارژ کیف پول'];
            $text .= "\n\nگردش‌های اخیر";
            foreach ($rows as $r) {
                $amount = (int)$r['amount_toman'];
                $text .= "\n" . ($kinds[$r['kind']] ?? 'تراکنش') . ': '
                    . ($amount < 0 ? '−' : '+') . toman_fa(abs($amount));
            }
        }
        $reply($text, back_keyboard());
    };
    $showOrders = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'idle');
        $st = $pdo->prepare('SELECT o.id,o.quantity,o.total_toman,o.target,o.status,s.code,s.title_fa,s.unit
                             FROM orders o JOIN services s ON s.id=o.service_id
                             WHERE o.user_id=? ORDER BY o.id DESC LIMIT 10');
        $st->execute([$userId]);
        $rows = $st->fetchAll();
        if (!$rows) {
            $reply("سفارش‌ها\n\nهنوز سفارشی ثبت نکرده‌اید. از بخش خرید خدمات می‌توانید اولین سفارشتان را ثبت کنید.", back_keyboard());
            return;
        }
        $text = "سفارش‌ها\n\nآخرین سفارش‌های شما:";
        foreach ($rows as $r) {
            $text .= "\n\nسفارش {$r['id']} — " . service_display_name($r)
                . "\nتعداد: " . number_format((int)$r['quantity']) . " {$r['unit']}"
                . "\nمبلغ: " . toman_fa((int)$r['total_toman'])
                . "\nوضعیت: " . order_status_fa($r['status']);
        }
        $reply($text, back_keyboard());
    };

    $showSupport = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'await_support');
        $reply("پشتیبانی\n\nپیامتان را بنویسید تا برای بررسی ثبت شود. اگر درباره سفارش مشخصی است، شماره سفارش را هم در پیام بیاورید.", back_keyboard());
    };

    // ---- Admin panel inside the bot (only ADMIN_TELEGRAM_ID) ----
    $showAdminPanel = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'idle');
        $users = (int)$pdo->query('SELECT count(*) c FROM users')->fetch()['c'];
        $orders = (int)$pdo->query('SELECT count(*) c FROM orders')->fetch()['c'];
        $pending = (int)$pdo->query("SELECT count(*) c FROM orders WHERE status IN ('pending_delivery','delivering')")->fetch()['c'];
        $tickets = (int)$pdo->query("SELECT count(*) c FROM support_tickets WHERE status='open'")->fetch()['c'];
        $balance = (int)$pdo->query('SELECT COALESCE(SUM(wallet_balance),0) s FROM users')->fetch()['s'];
        $reply("پنل ادمین\n\nکاربران: " . number_format($users)
            . "\nسفارش‌ها: " . number_format($orders) . ' (در انتظار تحویل: ' . number_format($pending) . ')'
            . "\nدرخواست‌های پشتیبانی باز: " . number_format($tickets)
            . "\nمجموع موجودی کیف پول‌ها: " . toman_fa($balance)
            . "\n\nبخش موردنظرتان را انتخاب کنید.",
            ['inline_keyboard' => [
                [['text' => 'خدمات و قیمت‌ها', 'callback_data' => 'admin:services']],
                [['text' => 'سفارش‌ها', 'callback_data' => 'admin:orders'],
                 ['text' => 'کاربران و موجودی', 'callback_data' => 'admin:users']],
                [['text' => 'تنظیمات', 'callback_data' => 'admin:settings']],
                [back_button('menu:main')],
            ]]);
    };
    $showAdminServices = function () use ($reply, $pdo) {
        $rows = $pdo->query('SELECT * FROM services ORDER BY sort_order')->fetchAll();
        $text = "خدمات و قیمت‌ها\n\nبرای تغییر وضعیت هر خدمت، دکمه همان خدمت را انتخاب کنید. برای ویرایش قیمت، دکمه «قیمت» را بزنید.\n"
            . "خدمتی که اتصال آن برقرار نیست، حتی در حالت فعال نیز فروخته نمی‌شود.\n";
        $kb = [];
        foreach ($rows as $r) {
            $ready = service_ready($r);
            $text .= "\n" . service_display_name($r) . ' — ' . toman_fa((int)$r['price_toman']) . "/{$r['unit']}"
                . ' — ' . ($ready ? 'آماده فروش' : (!empty($r['is_enabled']) ? 'فعال، بدون اتصال' : 'غیرفعال'));
            $kb[] = [
                ['text' => (!empty($r['is_enabled']) ? 'فعال: ' : 'غیرفعال: ') . service_display_name($r),
                 'callback_data' => 'admin:svc_toggle:' . $r['code']],
                ['text' => 'قیمت', 'callback_data' => 'admin:svc_price:' . $r['code']],
            ];
        }
        $kb[] = [back_button('admin:panel')];
        $reply($text, ['inline_keyboard' => $kb]);
    };
    $showAdminOrders = function () use ($reply, $pdo) {
        $rows = $pdo->query('SELECT o.*,s.code,s.title_fa,s.unit FROM orders o JOIN services s ON s.id=o.service_id
                             ORDER BY o.id DESC LIMIT 10')->fetchAll();
        if (!$rows) { $reply("سفارش‌ها\n\nهنوز سفارشی ثبت نشده است.", admin_back_keyboard()); return; }
        $text = "سفارش‌ها\n\nآخرین سفارش‌های ثبت‌شده:";
        $kb = [];
        foreach ($rows as $r) {
            $text .= "\n\nسفارش {$r['id']} — " . service_display_name($r)
                . "\nتعداد: " . number_format((int)$r['quantity']) . " {$r['unit']}"
                . "\nمبلغ: " . toman_fa((int)$r['total_toman'])
                . "\nوضعیت: " . order_status_fa($r['status'])
                . "\nمقصد: {$r['target']}";
            if (in_array($r['status'], ['pending_delivery', 'delivering', 'failed'], true)) {
                $kb[] = [['text' => "بازگشت وجه سفارش {$r['id']}", 'callback_data' => 'admin:refund:' . $r['id']]];
            }
        }
        $kb[] = [back_button('admin:panel')];
        $reply($text, ['inline_keyboard' => $kb]);
    };
    $showAdminUsers = function () use ($reply, $pdo) {
        $rows = $pdo->query('SELECT * FROM users ORDER BY id DESC LIMIT 10')->fetchAll();
        if (!$rows) { $reply("کاربران و موجودی\n\nهنوز کاربری ثبت نشده است.", admin_back_keyboard()); return; }
        $text = "کاربران و موجودی\n\nده کاربر اخیر در ادامه آمده‌اند. برای هر کاربر می‌توانید موجودی را افزایش یا کاهش دهید و وضعیت دسترسی را تغییر دهید.\n";
        $kb = [];
        foreach ($rows as $r) {
            $uname = decrypt_field($r['username_enc'] ?? null);
            $name = decrypt_field($r['display_name_enc'] ?? null);
            $tg = decrypt_field($r['telegram_id_enc'] ?? null);
            $text .= "\nکاربر {$r['id']} — " . ($name ?: 'بدون نام') . ($uname ? " (@$uname)" : '')
                . ($tg ? "\nآیدی عددی: $tg" : '') . "\nموجودی: " . toman_fa((int)$r['wallet_balance'])
                . (!empty($r['is_blocked']) ? "\nوضعیت: مسدود" : '') . "\n";
            $kb[] = [
                ['text' => "افزایش {$r['id']}", 'callback_data' => 'admin:user_add:' . $r['id']],
                ['text' => "کاهش {$r['id']}", 'callback_data' => 'admin:user_sub:' . $r['id']],
                ['text' => (!empty($r['is_blocked']) ? "آزادسازی {$r['id']}" : "مسدودسازی {$r['id']}"),
                 'callback_data' => 'admin:user_block:' . $r['id']],
            ];
        }
        $kb[] = [back_button('admin:panel')];
        $reply($text, ['inline_keyboard' => $kb]);
    };
    $showAdminSettings = function () use ($reply, $pdo) {
        $get = function (string $k) use ($pdo): string {
            $st = $pdo->prepare('SELECT value FROM settings WHERE key=?');
            $st->execute([$k]);
            return (string)($st->fetch()['value'] ?? '');
        };
        $base = public_base_url();
        $reply("تنظیمات\n\nنام فروشگاه: " . ($get('shop_name') ?: 'ثبت نشده')
            . "\nآیدی پشتیبانی: @" . ($get('support_handle') ?: 'ثبت نشده')
            . "\nحالت تعمیرات: " . ($get('maintenance') === '1' ? 'روشن' : 'خاموش')
            . "\nدسترسی ادمین ربات: تنظیم شده است"
            . ($base !== '' ? "\nنشانی پنل وب: $base/admin" : ''),
            ['inline_keyboard' => [
                [['text' => 'ویرایش نام فروشگاه', 'callback_data' => 'admin:set_name'],
                 ['text' => 'ویرایش آیدی پشتیبانی', 'callback_data' => 'admin:set_support']],
                [['text' => ($get('maintenance') === '1' ? 'خاموش‌کردن تعمیرات' : 'روشن‌کردن تعمیرات'),
                  'callback_data' => 'admin:toggle_maintenance']],
                [back_button('admin:panel')],
            ]]);
    };

    try {
        if ($cb) {
            $send('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
            $data = (string)($cb['data'] ?? '');
            if (!rate_limit($pdo, 'bot:' . $userId, 60)) { $reply('درخواست‌ها با فاصله کوتاه ارسال شده‌اند. چند لحظه صبر کنید و دوباره تلاش کنید.'); return true; }

            if (in_array($data, ['menu:main', 'main', 'home', 'menu:home'], true)) { $showMain(); return true; }
            if ($data === 'menu:services') { $showServices(); return true; }
            if (str_starts_with($data, 'cat:')) { $showCategory(substr($data, 4)); return true; }
            if ($data === 'menu:wallet') { $showWallet(); return true; }
            if ($data === 'menu:orders') { $showOrders(); return true; }
            if ($data === 'menu:support') { $showSupport(); return true; }
            if (str_starts_with($data, 'admin:')) {
                // Server-side check on EVERY admin action: hiding the button
                // is not the protection. Non-admins get a plain denial and
                // nothing about the panel.
                if (!$isAdmin) { $reply('این بخش در دسترس شما نیست.', main_keyboard(false)); return true; }
                $parts = explode(':', $data);
                $action = $parts[1] ?? '';
                $arg = $parts[2] ?? '';
                if ($action === 'panel') { $showAdminPanel(); return true; }
                if ($action === 'services') { $showAdminServices(); return true; }
                if ($action === 'orders') { $showAdminOrders(); return true; }
                if ($action === 'users') { $showAdminUsers(); return true; }
                if ($action === 'settings') { $showAdminSettings(); return true; }
                if ($action === 'svc_toggle') {
                    $st = $pdo->prepare('UPDATE services SET is_enabled=NOT is_enabled, updated_at=now()
                                         WHERE code=? RETURNING code,title_fa,is_enabled');
                    $st->execute([$arg]);
                    $svc = $st->fetch();
                    if (!$svc) { $reply('خدمت انتخاب‌شده پیدا نشد.', admin_back_keyboard()); return true; }
                    audit($pdo, 'service.toggled', 'service', $arg,
                        ['enabled' => !empty($svc['is_enabled']), 'via' => 'bot_admin']);
                    $reply('وضعیت «' . service_display_name($svc) . '» به‌روز شد: '
                        . (!empty($svc['is_enabled']) ? 'فعال' : 'غیرفعال'));
                    $showAdminServices();
                    return true;
                }
                if ($action === 'svc_price') {
                    $st = $pdo->prepare('SELECT code,title_fa,unit,price_toman FROM services WHERE code=?');
                    $st->execute([$arg]);
                    $svc = $st->fetch();
                    if (!$svc) { $reply('خدمت انتخاب‌شده پیدا نشد.', admin_back_keyboard()); return true; }
                    bot_set_state($pdo, $userId, 'await_admin_price', ['code' => $arg]);
                    $reply('ویرایش قیمت\n\nخدمت: ' . service_display_name($svc)
                        . "\nقیمت فعلی هر {$svc['unit']}: " . toman_fa((int)$svc['price_toman'])
                        . "\n\nقیمت جدید را به تومان ارسال کنید.", admin_back_keyboard());
                    return true;
                }
                if ($action === 'refund' && ctype_digit($arg)) {
                    $reply("بازگشت وجه\n\nمبلغ سفارش {$arg} به کیف پول مشتری برگردد؟",
                        ['inline_keyboard' => [[
                            ['text' => 'تأیید بازگشت وجه', 'callback_data' => 'admin:refund_yes:' . $arg, 'style' => 'success'],
                            back_button('admin:orders'),
                        ]]]);
                    return true;
                }
                if ($action === 'refund_yes' && ctype_digit($arg)) {
                    $done = refund_order($pdo, (int)$arg, 'بازگشت وجه توسط ادمین (ربات)');
                    $reply($done ? "بازگشت وجه سفارش {$arg} انجام شد."
                        : 'بازگشت وجه این سفارش ممکن نیست؛ ممکن است تحویل شده یا پیش‌تر برگشته باشد.');
                    $showAdminOrders();
                    return true;
                }
                if (($action === 'user_add' || $action === 'user_sub') && ctype_digit($arg)) {
                    bot_set_state($pdo, $userId, 'await_admin_balance',
                        ['target_user' => (int)$arg, 'sign' => $action === 'user_add' ? 1 : -1,
                         'nonce' => bin2hex(random_bytes(16))]);
                    $reply(($action === 'user_add' ? 'افزایش موجودی' : 'کاهش موجودی')
                        . "\n\nکاربر: {$arg}\nمبلغ را به تومان ارسال کنید.", admin_back_keyboard());
                    return true;
                }
                if ($action === 'user_block' && ctype_digit($arg)) {
                    if ((int)$arg === $userId) { $reply('امکان مسدودسازی حساب خودتان وجود ندارد.', admin_back_keyboard()); return true; }
                    $st = $pdo->prepare('UPDATE users SET is_blocked=NOT is_blocked, updated_at=now()
                                         WHERE id=? RETURNING is_blocked');
                    $st->execute([(int)$arg]);
                    $row = $st->fetch();
                    if (!$row) { $reply('کاربر انتخاب‌شده پیدا نشد.', admin_back_keyboard()); return true; }
                    audit($pdo, 'user.block_toggled', 'user', $arg,
                        ['blocked' => !empty($row['is_blocked']), 'via' => 'bot_admin']);
                    $reply("وضعیت کاربر {$arg} به‌روز شد: " . (!empty($row['is_blocked']) ? 'مسدود' : 'فعال'));
                    $showAdminUsers();
                    return true;
                }
                if ($action === 'set_name' || $action === 'set_support') {
                    bot_set_state($pdo, $userId, 'await_admin_setting',
                        ['key' => $action === 'set_name' ? 'shop_name' : 'support_handle']);
                    $reply($action === 'set_name'
                        ? "ویرایش نام فروشگاه\n\nنام جدید را ارسال کنید."
                        : "ویرایش آیدی پشتیبانی\n\nآیدی را بدون @ ارسال کنید.", admin_back_keyboard());
                    return true;
                }
                if ($action === 'toggle_maintenance') {
                    $st = $pdo->prepare("SELECT value FROM settings WHERE key='maintenance'");
                    $st->execute();
                    $on = (($st->fetch()['value'] ?? '0') === '1');
                    settings_set($pdo, 'maintenance', $on ? '0' : '1');
                    audit($pdo, 'settings.updated', 'settings', 'maintenance',
                        ['maintenance' => !$on, 'via' => 'bot_admin']);
                    $reply($on ? 'حالت تعمیرات خاموش شد.' : 'حالت تعمیرات روشن شد.');
                    $showAdminSettings();
                    return true;
                }
                $reply('این انتخاب معتبر نیست.', admin_back_keyboard());
                return true;
            }
            if (str_starts_with($data, 'svc:')) {
                $code = substr($data, 4);
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$code]);
                $svc = $st->fetch();
                if (!$svc) { $reply('خدمت انتخاب‌شده پیدا نشد.', back_keyboard('menu:services')); return true; }
                if (!service_ready($svc)) {
                    // Honest state, before any money moves.
                    $reply(service_display_name($svc) . "\n\nاین خدمت هنوز فعال نشده است. سفارشی ثبت نشد و مبلغی از کیف پول شما کسر نشده است.",
                        back_keyboard('cat:' . service_category_key($code)));
                    return true;
                }
                $note = $code === 'gift_stars'
                    ? "\nارسال گیفت با حساب جداگانه مخصوص فروش انجام می‌شود." : '';
                if ((int)$svc['min_qty'] === (int)$svc['max_qty']) {
                    bot_set_state($pdo, $userId, 'await_target', ['code' => $code, 'qty' => (int)$svc['min_qty']]);
                    $reply(service_display_name($svc) . "\nمبلغ: " . toman_fa((int)$svc['price_toman'])
                        . "$note\n\n" . target_prompt($code),
                        back_keyboard('cat:' . service_category_key($code)));
                } else {
                    bot_set_state($pdo, $userId, 'await_qty', ['code' => $code]);
                    $reply(service_display_name($svc)
                        . "\nقیمت هر {$svc['unit']}: " . toman_fa((int)$svc['price_toman'])
                        . "\n\nتعداد موردنظرتان را ارسال کنید."
                        . "\nحداقل " . number_format((int)$svc['min_qty'])
                        . ' و حداکثر ' . number_format((int)$svc['max_qty']) . " {$svc['unit']}.$note",
                        back_keyboard('cat:' . service_category_key($code)));
                }
                return true;
            }
            if ($data === 'buy:confirm') {
                $state = bot_state($pdo, $userId);
                $d = $state['data'];
                if ($state['state'] !== 'await_confirm' || empty($d['nonce'])) {
                    $reply('این مرحله منقضی شده است. لطفاً خرید را از ابتدا آغاز کنید.', main_keyboard($isAdmin));
                    return true;
                }
                // Idempotency key from the confirmation nonce: double taps and
                // parallel callbacks return the SAME order, debit exactly once.
                $order = create_order($pdo, $userId, (string)$d['code'], (int)$d['qty'],
                    (string)$d['target'], 'bot:' . $userId . ':' . $d['nonce']);
                bot_set_state($pdo, $userId, 'idle');
                $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
                $reply("سفارش شما ثبت شد.\n\nشماره سفارش: {$order['id']}"
                    . "\nمبلغ پرداخت‌شده: " . toman_fa((int)$order['total_toman'])
                    . "\nوضعیت: " . order_status_fa($order['status'])
                    . "\nموجودی کیف پول: " . toman_fa($bal), main_keyboard($isAdmin));
                return true;
            }
            if ($data === 'buy:cancel') {
                $state = bot_state($pdo, $userId);
                $showCategory(service_category_key((string)($state['data']['code'] ?? '')));
                return true;
            }
            $reply('این انتخاب معتبر نیست.', main_keyboard($isAdmin));
            return true;
        }

        if ($msg) {
            $text = trim((string)($msg['text'] ?? ''));
            if (!rate_limit($pdo, 'bot:' . $userId, 60)) { $reply('درخواست‌ها با فاصله کوتاه ارسال شده‌اند. چند لحظه صبر کنید و دوباره تلاش کنید.'); return true; }
            // Accept /start, /start@BotUsername and /start with a payload;
            // exact matching made some clients appear to ignore the menu.
            $command = '';
            if (preg_match('/^\/([a-z_]+)(?:@[A-Za-z0-9_]+)?(?:\s+.*)?$/s', $text, $m)) {
                $command = strtolower($m[1]);
            }
            if ($command === 'start' || $command === 'menu') { $showMain(); return true; }
            if ($command === 'wallet') { $showWallet(); return true; }
            if ($command === 'orders') { $showOrders(); return true; }
            if ($command === 'support') { $showSupport(); return true; }
            if ($command === 'cancel') { $showMain(); return true; }

            // Persistent bottom-menu buttons send plain text. Handle them
            // before any in-progress state so the menu always works.
            if ($text === 'خرید خدمات' || $text === 'خدمات') { $showServices(); return true; }
            if ($text === 'کیف پول') { $showWallet(); return true; }
            if ($text === 'سفارش‌ها' || $text === 'سفارش‌های من') { $showOrders(); return true; }
            if ($text === 'پشتیبانی') { $showSupport(); return true; }
            if ($text === 'پنل ادمین') {
                if (!$isAdmin) { $reply('این بخش در دسترس شما نیست.', main_keyboard(false)); return true; }
                $showAdminPanel(); return true;
            }
            if ($command === 'admin') {
                if (!$isAdmin) { $reply('این بخش در دسترس شما نیست.', main_keyboard(false)); return true; }
                $showAdminPanel(); return true;
            }

            $state = bot_state($pdo, $userId);
            $d = $state['data'];
            if (str_starts_with($state['state'], 'await_admin_')) {
                // Re-check on the server before applying anything.
                if (!$isAdmin) {
                    bot_set_state($pdo, $userId, 'idle');
                    $reply('این بخش در دسترس شما نیست.', main_keyboard(false));
                    return true;
                }
                if ($state['state'] === 'await_admin_price') {
                    $num = fa_digits($text);
                    if (!ctype_digit($num) || strlen($num) > 15) {
                        $reply('قیمت را فقط با عدد و به تومان ارسال کنید.', admin_back_keyboard()); return true;
                    }
                    $st = $pdo->prepare('UPDATE services SET price_toman=?, updated_at=now()
                                         WHERE code=? RETURNING code,title_fa,unit');
                    $st->execute([(int)$num, (string)($d['code'] ?? '')]);
                    $svc = $st->fetch();
                    bot_set_state($pdo, $userId, 'idle');
                    if (!$svc) { $reply('خدمت انتخاب‌شده پیدا نشد.', admin_back_keyboard()); return true; }
                    audit($pdo, 'service.price_updated', 'service', (string)$d['code'],
                        ['price_toman' => (int)$num, 'via' => 'bot_admin']);
                    $reply('قیمت «' . service_display_name($svc) . '» به‌روز شد: '
                        . toman_fa((int)$num) . " برای هر {$svc['unit']}.");
                    $showAdminServices();
                    return true;
                }
                if ($state['state'] === 'await_admin_balance') {
                    $num = fa_digits($text);
                    if (!ctype_digit($num) || (int)$num <= 0 || strlen($num) > 15) {
                        $reply('مبلغ را فقط با عدد و به تومان ارسال کنید.', admin_back_keyboard()); return true;
                    }
                    $amount = (int)$num * ((int)($d['sign'] ?? 1) < 0 ? -1 : 1);
                    $targetUser = (int)($d['target_user'] ?? 0);
                    // Idempotency key from the prompt nonce: a repeated message
                    // flow cannot adjust the same balance twice.
                    $pdo->beginTransaction();
                    try {
                        $ledger = wallet_move($pdo, $targetUser, $amount, 'admin_adjust',
                            'bot-admin:' . $userId . ':' . (string)($d['nonce'] ?? ''), null,
                            'تغییر موجودی توسط ادمین (ربات)');
                        audit($pdo, 'wallet.adjusted', 'user', (string)$targetUser,
                            ['amount' => $amount, 'via' => 'bot_admin']);
                        $pdo->commit();
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $e;
                    }
                    bot_set_state($pdo, $userId, 'idle');
                    $reply("موجودی کاربر {$targetUser} به‌روز شد.\nموجودی جدید: " . toman_fa((int)$ledger['balance_after']));
                    $showAdminUsers();
                    return true;
                }
                if ($state['state'] === 'await_admin_setting') {
                    $key = (string)($d['key'] ?? '');
                    if (!in_array($key, ['shop_name', 'support_handle'], true)) {
                        bot_set_state($pdo, $userId, 'idle');
                        $reply('این انتخاب معتبر نیست.', admin_back_keyboard());
                        return true;
                    }
                    $value = $key === 'support_handle' ? ltrim(trim($text), '@') : trim($text);
                    if ($value === '' || strlen($value) > 100
                        || ($key === 'support_handle' && !preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $value))) {
                        $reply('مقدار ارسال‌شده معتبر نیست. لطفاً دوباره ارسال کنید.', admin_back_keyboard()); return true;
                    }
                    settings_set($pdo, $key, $value);
                    audit($pdo, 'settings.updated', 'settings', $key, ['via' => 'bot_admin']);
                    bot_set_state($pdo, $userId, 'idle');
                    $reply('تنظیم موردنظر ذخیره شد.');
                    $showAdminSettings();
                    return true;
                }
                bot_set_state($pdo, $userId, 'idle');
                $reply('این انتخاب معتبر نیست.', admin_back_keyboard());
                return true;
            }
            if ($state['state'] === 'await_support') {
                if ($text === '' || strlen($text) > 2000) { $reply('پیام شما خالی یا بیش از حد طولانی است. لطفاً متن کوتاه‌تری ارسال کنید.', back_keyboard()); return true; }
                $pdo->prepare('INSERT INTO support_tickets(user_id,message) VALUES (?,?)')->execute([$userId, $text]);
                $ticketId = (int)$pdo->lastInsertId();
                bot_set_state($pdo, $userId, 'idle');
                $reply("درخواست پشتیبانی شما ثبت شد.\nشماره درخواست: {$ticketId}", main_keyboard($isAdmin));
                $adminChat = env('ADMIN_TELEGRAM_ID');
                if ($adminChat !== '' && ctype_digit(ltrim($adminChat, '-'))) {
                    try { $send('sendMessage', ['chat_id' => (int)$adminChat,
                        'text' => "درخواست پشتیبانی جدید\nشماره درخواست: {$ticketId}\n\n" . $text]); } catch (Throwable) {}
                }
                return true;
            }
            if ($state['state'] === 'await_qty') {
                $qtyStr = fa_digits($text);
                if (!ctype_digit($qtyStr)) { $reply('تعداد را فقط با عدد ارسال کنید.', back_keyboard('cat:' . service_category_key((string)($d['code'] ?? '')))); return true; }
                $qty = (int)$qtyStr;
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$d['code']]);
                $svc = $st->fetch();
                if (!$svc || $qty < (int)$svc['min_qty'] || $qty > (int)$svc['max_qty']) {
                    $reply('تعداد انتخاب‌شده در محدوده مجاز نیست. لطفاً عدد دیگری ارسال کنید.', back_keyboard('cat:' . service_category_key((string)($d['code'] ?? '')))); return true;
                }
                bot_set_state($pdo, $userId, 'await_target', ['code' => $d['code'], 'qty' => $qty]);
                $reply(target_prompt((string)$d['code']),
                    back_keyboard('cat:' . service_category_key((string)$d['code'])));
                return true;
            }
            if ($state['state'] === 'await_target') {
                if (!valid_target((string)$d['code'], $text)) {
                    $reply('مقصد ارسال‌شده معتبر نیست. لطفاً آن را دقیق و کامل ارسال کنید.', back_keyboard('cat:' . service_category_key((string)($d['code'] ?? '')))); return true;
                }
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$d['code']]);
                $svc = $st->fetch();
                if (!$svc || !service_ready($svc)) {
                    bot_set_state($pdo, $userId, 'idle');
                    $reply('این خدمت در حال حاضر فعال نیست. سفارشی ثبت نشد و مبلغی از کیف پول شما کسر نشده است.', main_keyboard($isAdmin));
                    return true;
                }
                $total = (int)$svc['price_toman'] * (int)$d['qty']; // server price only
                $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
                $nonce = bin2hex(random_bytes(16));
                bot_set_state($pdo, $userId, 'await_confirm',
                    ['code' => $d['code'], 'qty' => (int)$d['qty'], 'target' => $text, 'nonce' => $nonce]);
                $reply("بررسی سفارش\n\nخدمت: " . service_display_name($svc)
                    . "\nتعداد: " . number_format((int)$d['qty']) . " {$svc['unit']}"
                    . "\nمقصد: $text"
                    . "\nمبلغ قابل پرداخت: " . toman_fa($total)
                    . "\nموجودی کیف پول: " . toman_fa($bal)
                    . ($bal < $total ? "\n\nموجودی کیف پول برای این سفارش کافی نیست." : '')
                    . "\n\nدر صورت درستی اطلاعات، خرید را تأیید کنید.",
                    ['inline_keyboard' => [
                        [['text' => 'تأیید خرید', 'callback_data' => 'buy:confirm', 'style' => 'success']],
                        [back_button('buy:cancel')],
                    ]]);
                return true;
            }
            $showMain();
            return true;
        }
    } catch (ShopException $e) {
        $messages = [
            'insufficient_balance' => 'موجودی کیف پول برای انجام این خرید کافی نیست.',
            'provider_not_connected' => 'این خدمت در حال حاضر فعال نیست. سفارشی ثبت نشد و مبلغی از کیف پول شما کسر نشده است.',
            'qty_out_of_range' => 'تعداد انتخاب‌شده در محدوده مجاز نیست.',
            'service_not_found' => 'خدمت انتخاب‌شده پیدا نشد.',
            'balance_conflict' => 'درخواست هم‌زمان دیگری روی موجودی شما ثبت شده است. چند لحظه صبر کنید و دوباره تلاش کنید.',
        ];
        $reply($messages[$e->errCode] ?? 'انجام این درخواست ممکن نشد. لطفاً دوباره تلاش کنید.', main_keyboard($isAdmin));
        return true;
    }
    return true;
}
