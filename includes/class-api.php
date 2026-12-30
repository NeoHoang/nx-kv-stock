<?php
defined('ABSPATH') || exit;

/**
 * Minimal KiotViet public API client (read-only). Filterable for tests.
 */
class NX_KVS_API
{
    const BASE  = 'https://public.kiotapi.com';
    const TOKEN = 'https://id.kiotviet.vn/connect/token';

    /** @var string|null last error message */
    public static $last_error = null;

    private static function token(): string
    {
        $cached = get_transient('nx_kvs_token');
        if ($cached) {
            return (string) $cached;
        }

        $id = NX_KVS_Config::credential('client_id');
        $secret = NX_KVS_Config::credential('client_secret');
        if ($id === '' || $secret === '') {
            self::$last_error = 'Missing KiotViet client_id/client_secret';
            return '';
        }

        $r = wp_remote_post(self::TOKEN, ['timeout' => 25, 'body' => [
            'grant_type' => 'client_credentials', 'client_id' => $id,
            'client_secret' => $secret, 'scopes' => 'PublicApi.Access',
        ]]);
        if (is_wp_error($r)) {
            self::$last_error = 'token: ' . $r->get_error_message();
            return '';
        }
        if (wp_remote_retrieve_response_code($r) !== 200) {
            self::$last_error = 'token HTTP ' . wp_remote_retrieve_response_code($r);
            return '';
        }
        $body = json_decode(wp_remote_retrieve_body($r), true);
        $token = (string) ($body['access_token'] ?? '');
        if ($token) {
            $ttl = max(300, (int) ($body['expires_in'] ?? 86400) - 600);
            set_transient('nx_kvs_token', $token, $ttl);
        }
        return $token;
    }

    /** GET with a few retries (429 / 5xx / network). Returns decoded array or null. */
    public static function get(string $path, array $query = []): ?array
    {
        self::$last_error = null;
        $token = self::token();
        if ($token === '') {
            return null;
        }

        $url = add_query_arg($query, self::BASE . $path);
        $args = ['timeout' => 40, 'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Retailer'      => NX_KVS_Config::credential('retailer'),
            'Content-Type'  => 'application/json',
        ]];

        for ($try = 1; $try <= 4; $try++) {
            $r = wp_remote_get($url, $args);
            if (is_wp_error($r)) {
                self::$last_error = $r->get_error_message();
            } else {
                $code = (int) wp_remote_retrieve_response_code($r);
                if ($code === 200) {
                    $j = json_decode(wp_remote_retrieve_body($r), true);
                    return is_array($j) ? $j : null;
                }
                if ($code === 401) {
                    delete_transient('nx_kvs_token');
                    $token = self::token();
                    $args['headers']['Authorization'] = 'Bearer ' . $token;
                }
                if ($code === 404) {
                    self::$last_error = 'HTTP 404';
                    return null; // not found is final
                }
                self::$last_error = 'HTTP ' . $code;
            }
            usleep($try * 700000);
        }
        return null;
    }

    /**
     * Every KiotViet product with inventories, paged.
     *
     * Do not filter this feed to isActive=true. KiotViet removes a product from
     * the active feed as soon as staff deactivate it. If we only read that feed,
     * WooCommerce keeps the product's last positive quantity forever because the
     * SKU simply disappears from the next sync. Inactive/non-sellable products
     * are deliberately included and NX_KVS_Sync::kv_qty() maps them to zero.
     *
     * @return array<int,array>|null null on failure (never a partial list)
     */
    public static function all_products(): ?array
    {
        $items = [];
        $off = 0;
        $page = 100;
        $total = null;
        $guard = 0;

        do {
            $j = self::get('/products', [
                'pageSize' => $page, 'currentItem' => $off,
                'includeInventory' => 'true',
            ]);
            if ($j === null) {
                return null; // a partial list could zero real stock — refuse
            }
            $total = (int) ($j['total'] ?? 0);
            foreach ((array) ($j['data'] ?? []) as $p) {
                $items[] = $p;
            }
            $off += $page;
            usleep(120000);
        } while ($off < $total && ++$guard < 200);

        if ($total > 0 && count($items) < $total * 0.98) {
            self::$last_error = 'incomplete list: ' . count($items) . '/' . $total;
            return null;
        }
        return $items;
    }

    public static function product_by_code(string $code): ?array
    {
        $j = self::get('/products/code/' . rawurlencode($code), ['includeInventory' => 'true']);
        return $j && isset($j['code']) ? $j : null;
    }
}
