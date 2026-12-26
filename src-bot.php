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

function main_keyboard(): array {
    return ['inline_keyboard' => [
        [['text' => '🛍 خدمات', 'callback_data' => 'menu:services'], ['text' => '👛 کیف پول', 'callback_data' => 'menu:wallet']],
        [['text' => '🧾 سفارش‌های من', 'callback_data' => 'menu:orders'], ['text' => '🎧 پشتیبانی', 'callback_data' => 'menu:support']],
    ]];
}
function back_keyboard(): array {
    return ['inline_keyboard' => [[['text' => '⬅️ منوی اصلی', 'callback_data' => 'menu:main']]]];
}

function target_prompt(string $code): string {
    return match (true) {
        in_array($code, ['stars', 'gift_stars', 'premium_3', 'premium_6', 'premium_12'], true)
            => 'یوزرنیم تلگرام گیرنده رو بفرست (مثلاً @username):',
        in_array($code, ['stars_reaction', 'channel_views', 'channel_reactions'], true)
            => 'لینک پست کانال رو بفرست (مثلاً https://t.me/channel/123):',
        $code === 'gram' => 'آدرس کیف پول TON (GRAM) مقصد رو بفرست:',
        $code === 'trx' => 'آدرس کیف پول TRON (TRX) مقصد رو بفرست:',
        default => 'مقصد سفارش رو بفرست:',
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
            'delivered' => 'تحویل‌شده ✅', 'failed' => 'ناموفق', 'refunded' => 'وجه برگشته',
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
    if ($user['is_blocked']) {
        $send('sendMessage', ['chat_id' => $chatId, 'text' => 'حساب شما مسدود است. با پشتیبانی در تماس باش.']);
        return true;
    }
    $reply = fn(string $text, ?array $kb = null) => $send('sendMessage',
        ['chat_id' => $chatId, 'text' => $text] + ($kb ? ['reply_markup' => $kb] : []));

    $showMain = function () use ($reply, $pdo, $userId) {
        bot_set_state($pdo, $userId, 'idle');
        $reply("سلام 👋 به Blu Telegram Services خوش اومدی.\nاستارز، گیفت، ویو و ری‌اکشن کانال، GRAM و TRX و پرمیوم تلگرام رو از اینجا بخر.", main_keyboard());
    };
    $showServices = function () use ($reply, $pdo) {
        $rows = $pdo->query('SELECT * FROM services ORDER BY sort_order')->fetchAll();
        $kb = [];
        foreach ($rows as $r) {
            $ready = service_ready($r);
            $label = $r['title_fa'] . ($ready ? ' — ' . toman_fa((int)$r['price_toman']) . '/' . $r['unit'] : ' — متصل نیست');
            $kb[] = [['text' => $label, 'callback_data' => 'svc:' . $r['code']]];
        }
        $kb[] = [['text' => '⬅️ منوی اصلی', 'callback_data' => 'menu:main']];
        $reply('🛍 یه خدمت انتخاب کن:', ['inline_keyboard' => $kb]);
    };
    $showWallet = function () use ($reply, $pdo, $userId) {
        $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
        $st = $pdo->prepare('SELECT kind,amount_toman,note,created_at FROM wallet_ledger WHERE user_id=? ORDER BY id DESC LIMIT 5');
        $st->execute([$userId]);
        $text = "👛 موجودی کیف پول: " . toman_fa($bal) . "\n\nبرای شارژ کیف پول با پشتیبانی در تماس باش تا موجودی‌ت شارژ بشه.";
        $rows = $st->fetchAll();
        if ($rows) {
            $text .= "\n\nآخرین تراکنش‌ها:";
            foreach ($rows as $r) $text .= "\n• " . $r['kind'] . ': ' . toman_fa((int)$r['amount_toman']);
        }
        $reply($text, back_keyboard());
    };
    $showOrders = function () use ($reply, $pdo, $userId) {
        $st = $pdo->prepare('SELECT o.id,o.quantity,o.total_toman,o.target,o.status,s.title_fa,s.unit
                             FROM orders o JOIN services s ON s.id=o.service_id
                             WHERE o.user_id=? ORDER BY o.id DESC LIMIT 10');
        $st->execute([$userId]);
        $rows = $st->fetchAll();
        if (!$rows) { $reply('🧾 هنوز سفارشی نداری.', back_keyboard()); return; }
        $text = "🧾 سفارش‌های من:\n";
        foreach ($rows as $r) {
            $text .= "\n#{$r['id']} {$r['title_fa']} — " . number_format((int)$r['quantity']) . " {$r['unit']}"
                . ' — ' . toman_fa((int)$r['total_toman']) . ' — ' . order_status_fa($r['status']);
        }
        $reply($text, back_keyboard());
    };

    try {
        if ($cb) {
            $send('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
            $data = (string)($cb['data'] ?? '');
            if (!rate_limit($pdo, 'bot:' . $userId, 60)) { $reply('یه کم آروم‌تر 😅 چند ثانیه صبر کن.'); return true; }

            if ($data === 'menu:main') { $showMain(); return true; }
            if ($data === 'menu:services') { $showServices(); return true; }
            if ($data === 'menu:wallet') { $showWallet(); return true; }
            if ($data === 'menu:orders') { $showOrders(); return true; }
            if ($data === 'menu:support') {
                bot_set_state($pdo, $userId, 'await_support');
                $reply('🎧 پیامت رو بنویس تا برای پشتیبانی ثبت بشه. برای لغو /cancel رو بفرست.');
                return true;
            }
            if (str_starts_with($data, 'svc:')) {
                $code = substr($data, 4);
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$code]);
                $svc = $st->fetch();
                if (!$svc) { $reply('این خدمت پیدا نشد.', back_keyboard()); return true; }
                if (!service_ready($svc)) {
                    // Honest state, before any money moves.
                    $reply("«{$svc['title_fa']}» هنوز متصل نیست و قابل خرید نیست؛ پولی از حسابت کم نمی‌شه. به‌زودی فعال می‌شه.", back_keyboard());
                    return true;
                }
                $note = $code === 'gift_stars'
                    ? "\nگیفت با اکانت جدا و مخصوص فروش زده می‌شه." : '';
                if ((int)$svc['min_qty'] === (int)$svc['max_qty']) {
                    bot_set_state($pdo, $userId, 'await_target', ['code' => $code, 'qty' => (int)$svc['min_qty']]);
                    $reply("{$svc['title_fa']} — " . toman_fa((int)$svc['price_toman']) . "$note\n" . target_prompt($code));
                } else {
                    bot_set_state($pdo, $userId, 'await_qty', ['code' => $code]);
                    $reply("{$svc['title_fa']} — هر {$svc['unit']} " . toman_fa((int)$svc['price_toman'])
                        . "\nتعداد رو بفرست (بین " . number_format((int)$svc['min_qty'])
                        . ' تا ' . number_format((int)$svc['max_qty']) . ").$note");
                }
                return true;
            }
            if ($data === 'buy:confirm') {
                $state = bot_state($pdo, $userId);
                $d = $state['data'];
                if ($state['state'] !== 'await_confirm' || empty($d['nonce'])) {
                    $reply('این سفارش دیگه معتبر نیست؛ از اول انتخاب کن.', main_keyboard());
                    return true;
                }
                // Idempotency key from the confirmation nonce: double taps and
                // parallel callbacks return the SAME order, debit exactly once.
                $order = create_order($pdo, $userId, (string)$d['code'], (int)$d['qty'],
                    (string)$d['target'], 'bot:' . $userId . ':' . $d['nonce']);
                bot_set_state($pdo, $userId, 'idle');
                $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
                $reply("✅ سفارش #{$order['id']} ثبت شد و مبلغ " . toman_fa((int)$order['total_toman'])
                    . " از کیف پولت کم شد.\nوضعیت: " . order_status_fa($order['status'])
                    . "\nموجودی جدید: " . toman_fa($bal), main_keyboard());
                return true;
            }
            if ($data === 'buy:cancel') { $showMain(); return true; }
            $reply('دستور نامعتبره.', main_keyboard());
            return true;
        }

        if ($msg) {
            $text = trim((string)($msg['text'] ?? ''));
            if (!rate_limit($pdo, 'bot:' . $userId, 60)) { $reply('یه کم آروم‌تر 😅 چند ثانیه صبر کن.'); return true; }
            if ($text === '/start' || $text === '/menu') { $showMain(); return true; }
            if ($text === '/wallet') { $showWallet(); return true; }
            if ($text === '/orders') { $showOrders(); return true; }
            if ($text === '/support') {
                bot_set_state($pdo, $userId, 'await_support');
                $reply('🎧 پیامت رو بنویس تا برای پشتیبانی ثبت بشه.');
                return true;
            }
            if ($text === '/cancel') { $showMain(); return true; }

            $state = bot_state($pdo, $userId);
            $d = $state['data'];
            if ($state['state'] === 'await_support') {
                if ($text === '' || strlen($text) > 2000) { $reply('پیام خالی یا خیلی طولانیه؛ کوتاه‌تر بنویس.'); return true; }
                $pdo->prepare('INSERT INTO support_tickets(user_id,message) VALUES (?,?)')->execute([$userId, $text]);
                $ticketId = (int)$pdo->lastInsertId();
                bot_set_state($pdo, $userId, 'idle');
                $reply("🎧 تیکت #$ticketId ثبت شد. پشتیبانی بررسی می‌کنه.", main_keyboard());
                $adminChat = env('ADMIN_TELEGRAM_ID');
                if ($adminChat !== '' && ctype_digit(ltrim($adminChat, '-'))) {
                    try { $send('sendMessage', ['chat_id' => (int)$adminChat,
                        'text' => "🎧 تیکت جدید #$ticketId:\n" . $text]); } catch (Throwable) {}
                }
                return true;
            }
            if ($state['state'] === 'await_qty') {
                $qtyStr = fa_digits($text);
                if (!ctype_digit($qtyStr)) { $reply('تعداد رو فقط با عدد بفرست.'); return true; }
                $qty = (int)$qtyStr;
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$d['code']]);
                $svc = $st->fetch();
                if (!$svc || $qty < (int)$svc['min_qty'] || $qty > (int)$svc['max_qty']) {
                    $reply('تعداد خارج از بازه مجازه؛ دوباره بفرست.'); return true;
                }
                bot_set_state($pdo, $userId, 'await_target', ['code' => $d['code'], 'qty' => $qty]);
                $reply(target_prompt((string)$d['code']));
                return true;
            }
            if ($state['state'] === 'await_target') {
                if (!valid_target((string)$d['code'], $text)) {
                    $reply('مقصد معتبر نیست؛ دوباره دقیق بفرست.'); return true;
                }
                $st = $pdo->prepare('SELECT * FROM services WHERE code=?');
                $st->execute([$d['code']]);
                $svc = $st->fetch();
                if (!$svc || !service_ready($svc)) {
                    bot_set_state($pdo, $userId, 'idle');
                    $reply('این خدمت الان متصل نیست؛ پولی کم نشد.', main_keyboard());
                    return true;
                }
                $total = (int)$svc['price_toman'] * (int)$d['qty']; // server price only
                $bal = (int)$pdo->query("SELECT wallet_balance FROM users WHERE id=$userId")->fetch()['wallet_balance'];
                $nonce = bin2hex(random_bytes(16));
                bot_set_state($pdo, $userId, 'await_confirm',
                    ['code' => $d['code'], 'qty' => (int)$d['qty'], 'target' => $text, 'nonce' => $nonce]);
                $reply("خلاصه سفارش:\n{$svc['title_fa']} — " . number_format((int)$d['qty']) . " {$svc['unit']}"
                    . "\nمقصد: $text\nمبلغ: " . toman_fa($total)
                    . "\nموجودی کیف پول: " . toman_fa($bal)
                    . ($bal < $total ? "\n⚠️ موجودی کافی نیست؛ اول کیف پول رو شارژ کن." : '')
                    . "\nتأیید می‌کنی؟",
                    ['inline_keyboard' => [[
                        ['text' => '✅ تأیید و پرداخت', 'callback_data' => 'buy:confirm'],
                        ['text' => '❌ انصراف', 'callback_data' => 'buy:cancel'],
                    ]]]);
                return true;
            }
            $showMain();
            return true;
        }
    } catch (ShopException $e) {
        $reply('⚠️ ' . $e->getMessage(), main_keyboard());
        return true;
    }
    return true;
}
