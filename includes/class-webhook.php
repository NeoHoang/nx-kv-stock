<?php
defined('ABSPATH') || exit;

/**
 * POST /wp-json/nx-kvs/v1/webhook — KiotViet "stock.update" notifications.
 *
 * The handler only authenticates, de-duplicates and QUEUES (Action Scheduler), then
 * answers 200 immediately. The queued job re-reads the authoritative quantity of
 * each SKU from KiotViet and writes an absolute value, so retries, duplicates and
 * out-of-order deliveries cannot corrupt stock.
 */
class NX_KVS_Webhook
{
    public static function register(): void
    {
        add_action('rest_api_init', static function () {
            register_rest_route('nx-kvs/v1', '/webhook', [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'handle'],
                'permission_callback' => '__return_true', // authenticated by signature below
            ]);
        });
    }

    /** Constant-time check of the X-Hub-Signature header (sha1=/sha256= hex, or bare hex/base64). */
    public static function signature_ok(string $body, string $header, string $secret): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $algo = 'sha256';
        $sig = trim($header);
        if (preg_match('/^(sha1|sha256)=(.+)$/i', $sig, $m)) {
            $algo = strtolower($m[1]);
            $sig = trim($m[2]);
        }
        foreach (array_unique([$algo, 'sha256', 'sha1']) as $a) {
            $raw = hash_hmac($a, $body, $secret, true);
            if (hash_equals(bin2hex($raw), strtolower($sig)) || hash_equals(base64_encode($raw), $sig)) {
                return true;
            }
        }
        return false;
    }

    public static function handle(WP_REST_Request $req)
    {
        $secret = (string) NX_KVS_Config::get('webhook_secret');
        $body = $req->get_body();
        $sig = (string) $req->get_header('x_hub_signature');
        if ($sig === '') {
            $sig = (string) $req->get_header('x_hub_signature_256');
        }

        if ($secret === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'webhook not configured'], 503);
        }
        if (!self::signature_ok($body, $sig, $secret)) {
            self::count('bad_signature');
            return new WP_REST_Response(['ok' => false], 401);
        }
        if (!NX_KVS_Config::get('enabled')) {
            return new WP_REST_Response(['ok' => true, 'queued' => 0, 'note' => 'disabled'], 200);
        }

        $j = json_decode($body, true);
        $event_id = is_array($j) ? (string) ($j['Id'] ?? '') : '';
        if ($event_id !== '') {
            $key = 'nx_kvs_evt_' . md5($event_id);
            if (get_transient($key)) {
                return new WP_REST_Response(['ok' => true, 'queued' => 0, 'note' => 'duplicate'], 200);
            }
            set_transient($key, 1, 15 * MINUTE_IN_SECONDS);
        }

        $codes = [];
        foreach ((array) ($j['Notifications'] ?? []) as $n) {
            foreach ((array) ($n['Data'] ?? []) as $d) {
                $c = trim((string) ($d['ProductCode'] ?? ($d['Code'] ?? '')));
                if ($c !== '') {
                    $codes[$c] = 1;
                }
            }
        }

        $queued = 0;
        foreach (array_keys($codes) as $code) {
            if (function_exists('as_enqueue_async_action')) {
                as_enqueue_async_action('nx_kvs_apply_sku', [(string) $code, 'webhook'], 'nx-kvs');
            } else {
                wp_schedule_single_event(time() + 5, 'nx_kvs_apply_sku', [(string) $code, 'webhook']);
            }
            $queued++;
        }
        self::count('ok', $queued);

        return new WP_REST_Response(['ok' => true, 'queued' => $queued], 200);
    }

    private static function count(string $what, int $n = 1): void
    {
        $s = get_option('nx_kvs_webhook_stats', []);
        $s = is_array($s) ? $s : [];
        $s[$what] = (int) ($s[$what] ?? 0) + $n;
        $s['last_' . $what] = gmdate('Y-m-d H:i:s');
        update_option('nx_kvs_webhook_stats', $s, false);
    }
}
