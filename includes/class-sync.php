<?php
defined('ABSPATH') || exit;

/**
 * The stock engine. Writes ONLY the stock quantity and the in/out-of-stock flag of
 * products that already exist on the site and already manage stock. Everything it
 * changes is recorded in {prefix}nx_kvs_log so a run can be rolled back.
 */
class NX_KVS_Sync
{
    const LOCK = 'nx_kvs_sync';
    const BATCH = 200; // products looked up and primed per round of queries

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'nx_kvs_log';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE {$t} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
run_id VARCHAR(40) NOT NULL,
source VARCHAR(20) NOT NULL,
sku VARCHAR(100) NOT NULL,
product_id BIGINT UNSIGNED NOT NULL,
old_qty INT NULL,
new_qty INT NOT NULL,
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
KEY run_id (run_id),
KEY sku (sku),
KEY created_at (created_at)
) {$wpdb->get_charset_collate()};");
        NX_KVS_Convert::install();
        update_option('nx_kvs_db_version', NX_KVS_VERSION);
    }

    public static function register(): void
    {
        add_action('nx_kvs_apply_sku', [__CLASS__, 'apply_sku_job'], 10, 2);
        if (get_option('nx_kvs_db_version') !== NX_KVS_VERSION) {
            self::install();
        }
    }

    /* ------------------------------------------------------------------ */
    /* quantity maths                                                      */
    /* ------------------------------------------------------------------ */

    /** KiotViet quantity for one product according to settings (branches + metric). */
    public static function kv_qty(array $item): int
    {
        // A deactivated or explicitly non-sellable KiotViet product must no
        // longer be purchasable on the website, even when a branch still has a
        // residual physical count. Missing flags are treated as legacy/active
        // for backwards compatibility with older API responses and fixtures.
        if ((array_key_exists('isActive', $item) && $item['isActive'] === false)
            || (array_key_exists('allowsSale', $item) && $item['allowsSale'] === false)) {
            return 0;
        }

        $branches = NX_KVS_Config::branch_ids();
        $metric = NX_KVS_Config::get('metric');
        $on = 0.0;
        $avail = 0.0;

        foreach ((array) ($item['inventories'] ?? []) as $inv) {
            if ($branches && !in_array((int) ($inv['branchId'] ?? 0), $branches, true)) {
                continue;
            }
            $onHand = (float) ($inv['onHand'] ?? 0);
            $on += $onHand;
            $avail += max(0, $onHand - (float) ($inv['reserved'] ?? 0));
        }

        $q = $metric === 'onhand' ? $on : $avail;
        return max(0, (int) round($q));
    }

    public static function dup_skus(): array
    {
        global $wpdb;
        return array_flip($wpdb->get_col("SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key='_sku' AND pm.meta_value<>'' AND p.post_status<>'trash' GROUP BY pm.meta_value HAVING COUNT(*)>1"));
    }

    /**
     * Pair every KiotViet item with its WooCommerce product id, one batch at a time.
     *
     * Each batch costs a fixed number of queries: one SKU lookup, then the posts,
     * terms and meta of all matches are primed into the object cache. The
     * wc_get_product() calls in the planners are then served from that cache.
     *
     * @param array[]    $items
     * @param array|null $only SKU => anything, or null for no filter
     * @return Generator<array{0:array,1:string,2:int}> [item, SKU, product id (0 = no match)]
     */
    public static function with_product_ids(array $items, ?array $only = null): Generator
    {
        foreach (array_chunk($items, self::BATCH) as $batch) {
            $rows = [];
            foreach ($batch as $item) {
                $code = trim((string) ($item['code'] ?? ''));
                if ($code !== '' && ($only === null || isset($only[$code]))) {
                    $rows[] = [$item, $code];
                }
            }
            if (!$rows) {
                continue;
            }

            $ids = self::product_ids_by_sku(array_column($rows, 1));
            self::prime_products(array_values($ids));
            foreach ($rows as [$item, $code]) {
                yield [$item, $code, $ids[self::sku_key($code)] ?? 0];
            }
        }
    }

    /** MySQL compares SKUs case-insensitively, so the PHP side of the match must too. */
    private static function sku_key(string $sku): string
    {
        return mb_strtolower(trim($sku));
    }

    /**
     * Batch version of wc_get_product_id_by_sku().
     *
     * @param string[] $skus
     * @return array<string,int> sku_key() => product id
     */
    private static function product_ids_by_sku(array $skus): array
    {
        global $wpdb;
        $in = implode(',', array_fill(0, count($skus), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID AS id, l.sku
             FROM {$wpdb->prefix}wc_product_meta_lookup l
             INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id
             WHERE l.sku IN ({$in})
               AND p.post_type IN ('product', 'product_variation')
               AND p.post_status <> 'trash'
             ORDER BY p.ID",
            $skus
        ));

        $ids = [];
        foreach ((array) $rows as $r) {
            $ids[self::sku_key($r->sku)] ??= (int) $r->id;
        }
        return $ids;
    }

    /** Load posts, terms and meta for these products and for the parents of variations. */
    private static function prime_products(array $ids): void
    {
        if (!$ids) {
            return;
        }
        _prime_post_caches($ids, true, true);
        $parents = array_filter(array_unique(array_map('wp_get_post_parent_id', $ids)));
        if ($parents) {
            _prime_post_caches(array_values($parents), true, true);
        }
    }

    /* ------------------------------------------------------------------ */
    /* planning                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @param array[] $items KiotViet products
     * @return array{changes:array[],stats:array}
     */
    public static function plan(array $items, array $only_skus = []): array
    {
        $dups = self::dup_skus();
        $only = $only_skus ? array_flip($only_skus) : null;

        $stats = ['kv_items' => 0, 'matched' => 0, 'same' => 0, 'change' => 0, 'not_in_woo' => 0,
                  'dup_sku' => 0, 'manage_off' => 0, 'auto_manage' => 0, 'auto_manage_zero' => 0, 'auto_manage_positive' => 0,
                  'parent_managed' => 0, 'to_zero' => 0, 'from_zero' => 0, 'up' => 0, 'down' => 0, 'trashed' => 0,
                  'inactive_items' => 0, 'not_sellable_items' => 0, 'status_repair' => 0];
        $changes = [];
        $manage_off = [];

        foreach (self::with_product_ids($items, $only) as [$item, $code, $pid]) {
            $stats['kv_items']++;
            if (array_key_exists('isActive', $item) && $item['isActive'] === false) {
                $stats['inactive_items']++;
            }
            if (array_key_exists('allowsSale', $item) && $item['allowsSale'] === false) {
                $stats['not_sellable_items']++;
            }

            if (isset($dups[$code])) {
                $stats['dup_sku']++;
                continue;
            }
            if (!$pid) {
                $stats['not_in_woo']++;
                continue;
            }
            $product = wc_get_product($pid);
            if (!$product || $product->get_status() === 'trash') {
                $stats['trashed']++;
                continue;
            }
            $stats['matched']++;

            // Strict: a variation whose stock is managed on its PARENT returns the
            // string 'parent' (truthy). Writing its own quantity is silently ignored
            // by WooCommerce, so such SKUs are reported and skipped, never written.
            $managed = $product->get_manage_stock();
            if ($managed !== true) {
                if ($managed === 'parent') {
                    $stats['parent_managed']++;
                    $manage_off[] = $code;
                    continue;
                }
                $adopt = (bool) NX_KVS_Config::get('auto_manage_stock')
                    && $managed === false
                    && in_array($product->get_type(), ['simple', 'variation'], true);
                if (!$adopt) {
                    $stats['manage_off']++;
                    $manage_off[] = $code;
                    continue;
                }

                $kv = self::kv_qty($item);
                $stats['auto_manage']++;
                $stats['change']++;
                if ($kv === 0) {
                    $stats['auto_manage_zero']++;
                    $stats['to_zero']++;
                } else {
                    $stats['auto_manage_positive']++;
                }
                $changes[] = ['sku' => $code, 'product_id' => $pid, 'old' => null, 'new' => $kv, 'kv' => $kv, 'adopt' => true];
                continue;
            }

            $kv = self::kv_qty($item);
            $new = $kv; // product data only: orders are never read or subtracted
            $old = (int) $product->get_stock_quantity();
            $new_status = $new > 0 ? 'instock' : ($product->backorders_allowed() ? 'onbackorder' : 'outofstock');
            $old_status = $product->get_stock_status();

            // Quantity and stock status are separate WooCommerce fields. Repair
            // status drift even when the numeric quantity already matches.
            if ($old === $new && $old_status === $new_status) {
                $stats['same']++;
                continue;
            }

            $stats['change']++;
            if ($old === $new) {
                $stats['status_repair']++;
            } else {
                $new > $old ? $stats['up']++ : $stats['down']++;
            }
            if ($new === 0 && $old > 0) {
                $stats['to_zero']++;
            }
            if ($old <= 0 && $new > 0) {
                $stats['from_zero']++;
            }
            $changes[] = ['sku' => $code, 'product_id' => $pid, 'old' => $old, 'new' => $new, 'kv' => $kv,
                          'old_status' => $old_status, 'new_status' => $new_status];
        }

        $stats['manage_off_skus'] = array_slice($manage_off, 0, 50);
        return ['changes' => $changes, 'stats' => $stats];
    }

    /* ------------------------------------------------------------------ */
    /* running                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @param array $opts dry_run, limit, skus[], source, force_guard
     * @return array{ok:bool,message:string,run_id:string,stats:array,applied:int}
     */
    public static function run(array $opts = []): array
    {
        global $wpdb;
        $dry = !empty($opts['dry_run']);
        $source = (string) ($opts['source'] ?? 'manual');
        $run_id = gmdate('Ymd-His') . '-' . wp_generate_password(4, false);
        $fail = static fn(string $m, array $s = []) => ['ok' => false, 'message' => $m, 'run_id' => $run_id, 'stats' => $s, 'applied' => 0];

        if (!NX_KVS_Config::get('enabled') && !$dry) {
            return $fail('Đồng bộ đang TẮT (công tắc khẩn).');
        }

        // A dry run only reads, so it never needs (or competes for) the writer lock.
        $locked = false;
        if (!$dry) {
            if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::LOCK))) {
                return $fail('Một lần đồng bộ khác đang chạy.');
            }
            $locked = true;
        }

        $t0 = microtime(true);
        try {
            $items = apply_filters('nx_kvs_items', null);
            if ($items === null) {
                $items = NX_KVS_API::all_products();
            }
            if ($items === null) {
                self::record_run(['ok' => false, 'source' => $source, 'message' => 'KiotViet lỗi: ' . NX_KVS_API::$last_error, 'dry' => $dry]);
                return $fail('Không lấy được dữ liệu KiotViet: ' . NX_KVS_API::$last_error);
            }

            $t_fetch = microtime(true);
            self::remember_branches($items);
            $plan = self::plan($items, (array) ($opts['skus'] ?? []));
            $t_plan = microtime(true);
            $stats = $plan['stats'];
            $changes = $plan['changes'];

            if (!empty($opts['limit'])) {
                $changes = array_slice($changes, 0, (int) $opts['limit']);
            }

            // Safety guards: an obviously wrong feed must not empty the shop.
            $guard = empty($opts['force_guard']) && empty($opts['skus']) && empty($opts['limit']);
            if ($guard && !$dry) {
                if ($stats['to_zero'] > (int) NX_KVS_Config::get('max_to_zero')) {
                    $m = "Dừng: {$stats['to_zero']} SKU sẽ về 0 (ngưỡng " . NX_KVS_Config::get('max_to_zero') . '). Dùng --force-guard nếu chắc chắn.';
                    self::record_run(['ok' => false, 'source' => $source, 'message' => $m, 'stats' => $stats]);
                    return $fail($m, $stats);
                }
                if ($stats['change'] > (int) NX_KVS_Config::get('max_changes')) {
                    $m = "Dừng: {$stats['change']} SKU thay đổi (ngưỡng " . NX_KVS_Config::get('max_changes') . ').';
                    self::record_run(['ok' => false, 'source' => $source, 'message' => $m, 'stats' => $stats]);
                    return $fail($m, $stats);
                }
            }

            $applied = 0;
            if (!$dry) {
                foreach ($changes as $c) {
                    if (self::apply_change($c, $run_id, $source)) {
                        $applied++;
                    }
                }
            }

            $t_end = microtime(true);
            $timing = ['total_s' => round($t_end - $t0, 2), 'fetch_s' => round($t_fetch - $t0, 2), 'plan_s' => round($t_plan - $t_fetch, 2), 'apply_s' => round($t_end - $t_plan, 2)];
            $res = ['ok' => true, 'message' => $dry ? 'DRY-RUN: không ghi gì.' : "Đã cập nhật {$applied} SKU.",
                    'run_id' => $run_id, 'stats' => $stats, 'applied' => $applied, 'planned' => count($changes), 'changes' => $changes, 'timing' => $timing];
            self::record_run(['ok' => true, 'source' => $source, 'message' => $res['message'], 'stats' => $stats, 'applied' => $applied, 'run_id' => $run_id, 'dry' => $dry, 'timing' => $timing]);
            return $res;
        } finally {
            if ($locked) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK));
            }
        }
    }

    public static function apply_change(array $c, string $run_id, string $source): bool
    {
        global $wpdb;
        $product = wc_get_product((int) $c['product_id']);
        $adopt = !empty($c['adopt']);
        if (!$product) {
            return false;
        }
        if ($adopt) {
            if ($product->get_manage_stock() !== false || !in_array($product->get_type(), ['simple', 'variation'], true)) {
                return false;
            }
            if (!NX_KVS_Convert::snapshot_product($run_id, (int) $c['product_id'])) {
                return false;
            }
            $product->set_manage_stock(true);
        } elseif ($product->get_manage_stock() !== true) {
            return false;
        }

        $old = $product->get_stock_quantity();
        $new = (int) $c['new'];
        $product->set_stock_quantity($new);
        $product->set_stock_status($new > 0 ? 'instock' : ($product->backorders_allowed() ? 'onbackorder' : 'outofstock'));
        $product->save();
        // Keep the variable parent's derived stock status and caches current for
        // every variation update, not only when stock management was adopted.
        if ($product->is_type('variation')) {
            $parent_id = (int) $product->get_parent_id();
            if ($parent_id) {
                WC_Product_Variable::sync($parent_id);
                wc_delete_product_transients($parent_id);
            }
        }

        $wpdb->insert(self::table(), [
            'run_id' => $run_id, 'source' => substr($source, 0, 20), 'sku' => $c['sku'],
            'product_id' => (int) $c['product_id'], 'old_qty' => $old === null ? null : (int) $old,
            'new_qty' => $new, 'created_at' => current_time('mysql', true),
        ]);
        return true;
    }

    /** Webhook / queue job: re-read ONE SKU from KiotViet and apply it. */
    public static function apply_sku_job($code, $source = 'webhook'): void
    {
        if (!NX_KVS_Config::get('enabled')) {
            return;
        }
        $item = NX_KVS_API::product_by_code((string) $code);
        if (!$item) {
            return; // unknown / deleted in KiotViet: leave the site as it is
        }
        $plan = self::plan([$item], [(string) $code]);
        if ($plan['changes']) {
            self::apply_change($plan['changes'][0], gmdate('Ymd-His') . '-' . $source, (string) $source);
        }
    }

    public static function rollback(string $run_id): int
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE run_id=%s ORDER BY id DESC', $run_id));
        $n = 0;
        foreach ($rows as $r) {
            $p = wc_get_product((int) $r->product_id);
            // Only products that really manage their own stock are restored; the
            // product's stock-management setting itself is never changed here.
            if (!$p || $r->old_qty === null || $p->get_manage_stock() !== true) {
                continue;
            }
            $old = (int) $r->old_qty;
            $p->set_stock_quantity($old);
            $p->set_stock_status($old > 0 ? 'instock' : ($p->backorders_allowed() ? 'onbackorder' : 'outofstock'));
            $p->save();
            $n++;
        }
        // Auto-adopted products also have a raw-meta snapshot that restores
        // their original stock-management setting, quantity and status.
        $n += NX_KVS_Convert::rollback($run_id);
        return $n;
    }

    /* ------------------------------------------------------------------ */

    private static function remember_branches(array $items): void
    {
        $b = [];
        foreach ($items as $it) {
            foreach ((array) ($it['inventories'] ?? []) as $inv) {
                if (isset($inv['branchId'])) {
                    $b[(int) $inv['branchId']] = (string) ($inv['branchName'] ?? $inv['branchId']);
                }
            }
            if ($b && count($b) >= 20) {
                break;
            }
        }
        if ($b) {
            update_option('nx_kvs_branches', $b, false);
        }
    }

    private static function record_run(array $info): void
    {
        unset($info['changes']);
        $info['at'] = gmdate('Y-m-d H:i:s');
        if (isset($info['stats']['manage_off_skus'])) {
            unset($info['stats']['manage_off_skus']);
        }
        update_option('nx_kvs_last_run', $info, false);

        // Rolling history (last 100 runs) so round durations can be reviewed and averaged.
        $hist = get_option('nx_kvs_run_history', []);
        $hist = is_array($hist) ? $hist : [];
        $hist[] = [
            'at'      => $info['at'],
            'source'  => (string) ($info['source'] ?? ''),
            'dry'     => !empty($info['dry']),
            'ok'      => !empty($info['ok']),
            'applied' => (int) ($info['applied'] ?? 0),
            'changes' => (int) ($info['stats']['change'] ?? 0),
            'total_s' => $info['timing']['total_s'] ?? null,
            'fetch_s' => $info['timing']['fetch_s'] ?? null,
            'plan_s'  => $info['timing']['plan_s'] ?? null,
            'apply_s' => $info['timing']['apply_s'] ?? null,
        ];
        update_option('nx_kvs_run_history', array_slice($hist, -100), false);
        if (empty($info['dry'])) {
            update_option('nx_kvs_last_real_run', $info, false);
        }
    }
}
