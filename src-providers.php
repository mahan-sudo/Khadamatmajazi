<?php
declare(strict_types=1);

/**
 * Provider registry: HOW the bot knows which API key belongs to which service.
 *
 * Every service has its own env-var prefix, so the NAME of the variable is
 * the mapping. Examples:
 *   channel_reactions -> REACTION_API_URL / REACTION_API_KEY
 *   channel_views     -> VIEW_API_URL     / VIEW_API_KEY
 *   stars             -> STARS_API_URL    / STARS_API_KEY
 * The bot never guesses: create_order()/worker look up the service code in
 * this registry, read exactly that prefix from env (Railway Variables /
 * cPanel .env outside public_html), and hand the key only to that service's
 * adapter. Keys are never written in source, the database, logs, audit, or
 * the admin panel (the panel shows only متصل/متصل نیست + variable names).
 *
 * Reaction/view providers use the standard SMM-panel API v2 shape:
 *   POST <API_URL>  key=<API_KEY>&action=add&service=<id>&link=<post>&quantity=<n>
 *   -> {"order":12345}   or   {"error":"..."}
 * The numeric service id inside the provider panel is configured separately
 * (REACTION_PROVIDER_SERVICE_ID / VIEW_PROVIDER_SERVICE_ID) because it is
 * provider-specific configuration, not a secret.
 */

function provider_registry(): array {
    return [
        // code => [env prefix, default API URL (not a secret), adapter]
        'stars'             => ['STARS',          '',                              'pending'],
        'stars_reaction'    => ['STARS_REACTION', '',                              'pending'],
        'gift_stars'        => ['GIFT',           '',                              'pending'],
        'channel_views'     => ['VIEW',           'https://api.vizxy.xyz/api/v2/', 'smm'],
        'channel_reactions' => ['REACTION',       'https://apiaddress.com/v2',     'smm'],
        'gram'              => ['GRAM',           '',                              'pending'],
        'trx'               => ['TRX',            '',                              'pending'],
        'premium_3'         => ['PREMIUM_3',      '',                              'pending'],
        'premium_6'         => ['PREMIUM_6',      '',                              'pending'],
        'premium_12'        => ['PREMIUM_12',     '',                              'pending'],
    ];
}

/** Env variable names for a service, e.g. REACTION_API_URL / REACTION_API_KEY. */
function provider_env_names(string $code): array {
    $reg = provider_registry()[$code] ?? null;
    if (!$reg) return [];
    $p = $reg[0];
    return [
        'url'        => $p . '_API_URL',
        'key'        => $p . '_API_KEY',
        'service_id' => $p . '_PROVIDER_SERVICE_ID',
    ];
}

/**
 * Connection state for a service WITHOUT ever exposing the key.
 * 'connected' means: adapter implemented + https URL + key present in env
 * (+ provider service id for SMM panels). Anything missing => not connected,
 * and orders are rejected before any wallet debit.
 */
function provider_config(string $code): array {
    $reg = provider_registry()[$code] ?? null;
    if (!$reg) {
        return ['connected' => false, 'adapter' => 'unknown', 'missing' => ['service'],
                'env' => [], 'url' => '', 'key_set' => false, 'service_id' => ''];
    }
    [$prefix, $defaultUrl, $adapter] = $reg;
    $names = provider_env_names($code);
    $url = trim(env($names['url'], $defaultUrl));
    $keySet = trim(env($names['key'])) !== '';
    $serviceId = trim(env($names['service_id']));
    $missing = [];
    if ($adapter !== 'smm') $missing[] = 'adapter';       // not built yet
    if (!preg_match('#^https://#i', $url)) $missing[] = $names['url'];
    if (!$keySet) $missing[] = $names['key'];
    if ($adapter === 'smm' && !preg_match('/^\d+$/', $serviceId)) $missing[] = $names['service_id'];
    return [
        'connected'  => $missing === [],
        'adapter'    => $adapter,
        'prefix'     => $prefix,
        'env'        => $names,
        'url'        => $url,
        'key_set'    => $keySet,
        'service_id' => $serviceId,
        'missing'    => $missing,
    ];
}

/**
 * Is this service sellable right now? Enabled in admin AND provider really
 * connected. For not-yet-built adapters the legacy DB flag is honoured so
 * existing flows/tests keep working, but SMM services derive it from env.
 */
function service_ready(array $svc): bool {
    if (empty($svc['is_enabled'])) return false;
    $cfg = provider_config((string)($svc['code'] ?? ''));
    if ($cfg['adapter'] === 'smm') return $cfg['connected'];
    return ($svc['provider_status'] ?? '') === 'connected';
}

interface ProviderAdapter {
    /** Returns the provider order reference. Throws ProviderException on failure. */
    public function deliver(array $order, array $service): string;
}

/**
 * Provider failure. $outcomeUnknown=true means the request may have reached
 * the provider (timeout / 5xx / unreadable reply): the order must NOT be
 * auto-refunded or retried, because that could deliver + refund (double
 * spend). It is parked for manual checking instead.
 */
final class ProviderException extends ShopException {
    public function __construct(string $msg, public bool $outcomeUnknown = false) {
        parent::__construct($msg, 'provider_error', 502);
    }
}

final class NotConnectedProvider implements ProviderAdapter {
    public function deliver(array $order, array $service): string {
        throw new ProviderException('ارائه‌دهنده این خدمت هنوز متصل نیست');
    }
}

/** SMM-panel API v2 adapter (channel views / channel reactions). */
final class SmmProvider implements ProviderAdapter {
    /** @var null|callable(string,array):array{0:int,1:string} injectable for tests */
    private $transport;

    public function __construct(private string $code, ?callable $transport = null) {
        $this->transport = $transport;
    }

    public function deliver(array $order, array $service): string {
        $cfg = provider_config($this->code);
        if (!$cfg['connected']) {
            throw new ProviderException('ارائه‌دهنده این خدمت هنوز متصل نیست');
        }
        // Key read from env at call time only; never stored or logged.
        $params = [
            'key'      => trim(env($cfg['env']['key'])),
            'action'   => 'add',
            'service'  => $cfg['service_id'],
            'link'     => (string)$order['target'],
            'quantity' => (int)$order['quantity'],
        ];
        try {
            [$http, $body] = $this->transport
                ? ($this->transport)($cfg['url'], $params)
                : self::http_post_form($cfg['url'], $params);
        } catch (Throwable) {
            // Network failure: order may or may not exist at the provider.
            throw new ProviderException('ارتباط با ارائه‌دهنده قطع شد؛ نتیجه نامشخص است', true);
        }
        $res = json_decode((string)$body, true);
        if (is_array($res) && !empty($res['order'])) {
            return (string)$res['order'];
        }
        if (is_array($res) && !empty($res['error'])) {
            // Definite rejection by the provider: safe to refund exactly once.
            $msg = mb_substr((string)redact_sensitive((string)$res['error']), 0, 200);
            throw new ProviderException('ارائه‌دهنده سفارش را رد کرد: ' . $msg);
        }
        if ($http >= 400 && $http < 500) {
            throw new ProviderException('ارائه‌دهنده درخواست را رد کرد (HTTP ' . $http . ')');
        }
        // 5xx / unreadable body: cannot prove the order was not placed.
        throw new ProviderException('پاسخ ارائه‌دهنده نامشخص است', true);
    }

    /** @return array{0:int,1:string} */
    private static function http_post_form(string $url, array $params): array {
        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'       => http_build_query($params),
            'timeout'       => 30,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) throw new RuntimeException('provider unreachable');
        $http = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $http = (int)$m[1];
        }
        return [$http, $body];
    }
}

function provider_for(array $service, ?callable $transport = null): ProviderAdapter {
    $code = (string)($service['code'] ?? '');
    $cfg = provider_config($code);
    if ($cfg['adapter'] === 'smm' && $cfg['connected']) {
        return new SmmProvider($code, $transport);
    }
    // Gift sending (later) must use a dedicated sales account, never the
    // owner's main account. Stars/premium/crypto adapters are not built yet.
    return new NotConnectedProvider();
}

/**
 * Deliver one paid order exactly once.
 * Claim is an atomic pending_delivery -> delivering transition, so parallel
 * workers / retries can never call the provider twice for the same order.
 * Definite provider rejection => refund exactly once.
 * Unknown outcome => parked as failed WITHOUT refund for manual checking
 * (refunding could pay the customer back for a delivered order).
 * Returns: delivered|refunded|unknown|not_pending
 */
function deliver_order(PDO $pdo, int $orderId, ?callable $transport = null): string {
    $st = $pdo->prepare("UPDATE orders SET status='delivering', updated_at=now()
                         WHERE id=? AND status='pending_delivery' RETURNING *");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) return 'not_pending'; // already claimed/delivered/refunded

    $st = $pdo->prepare('SELECT * FROM services WHERE id=?');
    $st->execute([$order['service_id']]);
    $svc = $st->fetch() ?: [];
    try {
        $ref = provider_for($svc, $transport)->deliver($order, $svc);
    } catch (ProviderException $e) {
        if ($e->outcomeUnknown) {
            $pdo->prepare("UPDATE orders SET status='failed', failure_reason=?, updated_at=now()
                           WHERE id=? AND status='delivering'")
                ->execute(['نتیجه ارائه‌دهنده نامشخص است؛ قبل از بازگشت وجه دستی بررسی شود. ' . $e->getMessage(), $orderId]);
            audit($pdo, 'order.delivery_unknown', 'order', (string)$orderId, ['service' => $svc['code'] ?? '']);
            return 'unknown';
        }
        refund_order($pdo, $orderId, 'خطای تحویل: ' . $e->getMessage());
        return 'refunded';
    } catch (Throwable $e) {
        refund_order($pdo, $orderId, 'خطای تحویل: ' . $e->getMessage());
        return 'refunded';
    }
    $pdo->prepare("UPDATE orders SET status='delivered', provider_ref=?, delivered_at=now(), updated_at=now()
                   WHERE id=? AND status='delivering'")
        ->execute([$ref, $orderId]);
    audit($pdo, 'order.delivered', 'order', (string)$orderId,
        ['service' => $svc['code'] ?? '', 'provider_ref' => $ref]);
    return 'delivered';
}
