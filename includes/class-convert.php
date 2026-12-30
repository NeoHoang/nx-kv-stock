<?php
defined('ABSPATH') || exit;

/**
 * One-off migration: variations whose stock is managed on the PARENT product
 * (one shared number) become self-managed, so KiotViet can drive them SKU by SKU.
 *
 *  - KiotViet-matched variations: manage_stock = yes, quantity = KiotViet quantity.
 *  - Variations NOT in KiotViet (no SKU match): stay unmanaged and keep the
 *    availability customers see today (in/out of stock is frozen as it is now).
 *  - The parent stops managing stock; WooCommerce derives its status from children.
 *
 * Every touched post's raw stock meta is snapshotted first, so a run can be rolled back exactly.
 */
class NX_KVS_Convert
{
    const KEYS = ['_manage_stock', '_stock', '_stock_status', '_backorders'];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'nx_kvs_convert_log';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE {$t} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
run_id VARCHAR(40) NOT NULL,
post_id BIGINT UNSIGNED NOT NULL,
snapshot LONGTEXT NOT NULL,
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
KEY run_id (run_id),
KEY post_id (post_id)
) {$wpdb->get_charset_collate()};");
    }

    /** Raw meta snapshot of one post (absent keys are recorded as null). */
    private static function snapshot(int $post_id): array
    {
        $s = [];
        foreach (self::KEYS as $k) {
            $s[$k] = metadata_exists('post', $post_id, $k) ? get_post_meta($post_id, $k, true) : null;
        }
        return $s;
    }

    /** Store one exact raw-meta snapshot for a sync run before auto-adoption. */
    public static function snapshot_product(string $run_id, int $post_id): bool
    {
        global $wpdb;
        return $wpdb->insert(self::table(), [
            'run_id' => $run_id,
            'post_id' => $post_id,
            'snapshot' => wp_json_encode(self::snapshot($post_id)),
            'created_at' => current_time('mysql', true),
        ]) !== false;
    }

    /**
     * Build the plan: parent_id => [kv => [variation_id => qty], other => [variation_id, …]].
     */
    public static function plan(array $items): array
    {
        $dups = NX_KVS_Sync::dup_skus();

        $parents = [];
        foreach (NX_KVS_Sync::with_product_ids($items) as [$item, $code, $pid]) {
            if (!$pid || isset($dups[$code])) {
                continue;
            }
            $p = wc_get_product($pid);
            if (!$p || !$p->is_type('variation') || $p->get_manage_stock() !== 'parent') {
                continue;
            }
            $par = (int) $p->get_parent_id();
            $parents[$par]['kv'][$pid] = ['sku' => $code, 'qty' => NX_KVS_Sync::kv_qty($item)];
        }

        foreach ($parents as $par => &$g) {
            $parent = wc_get_product($par);
            $g['name'] = $parent ? $parent->get_name() : '?';
            $g['parent_qty'] = $parent ? $parent->get_stock_quantity() : null;
            $g['parent_status'] = $parent ? $parent->get_stock_status() : '?';
            $g['other'] = [];
            if ($parent) {
                $children = $parent->get_children();
                _prime_post_caches($children, true, true);
                foreach ($children as $cid) {
                    if (isset($g['kv'][$cid])) {
                        continue;
                    }
                    // A child that already manages its OWN stock is left completely alone;
                    // only children that rely on the parent's shared number are frozen.
                    $child = wc_get_product((int) $cid);
                    if ($child && $child->get_manage_stock() === 'parent') {
                        $g['other'][] = (int) $cid;
                    }
                }
            }
            $g['kv_sum'] = array_sum(array_column($g['kv'], 'qty'));
            $g['kv_in'] = count(array_filter(array_column($g['kv'], 'qty')));
        }
        unset($g);

        ksort($parents);
        return $parents;
    }

    /**
     * Plan a one-off adoption of sellable products that currently do not manage
     * stock. Variable parent products are containers, not directly purchasable
     * SKUs, so their availability must continue to be derived from children.
     * This is deliberately separate from the scheduled sync: a cron run must
     * never turn stock management on for hundreds of legacy products.
     *
     * @return array<string,array{product_id:int,name:string,qty:int,status:string}>
     */
    public static function plan_unmanaged(array $items, array $only_skus = []): array
    {
        $only = $only_skus ? array_flip($only_skus) : null;
        $dups = NX_KVS_Sync::dup_skus();
        $plan = [];

        foreach (NX_KVS_Sync::with_product_ids($items, $only) as [$item, $code, $pid]) {
            if (isset($dups[$code])) {
                continue;
            }
            $product = $pid ? wc_get_product($pid) : false;
            if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $product->get_status() === 'trash' || $product->get_manage_stock() !== false) {
                continue;
            }
            $plan[$code] = [
                'product_id' => $pid,
                'name'       => $product->get_name(),
                'type'       => $product->get_type(),
                'parent_id'  => $product->is_type('variation') ? (int) $product->get_parent_id() : 0,
                'qty'        => NX_KVS_Sync::kv_qty($item),
                'status'     => $product->get_stock_status(),
            ];
        }

        ksort($plan);
        return $plan;
    }

    /**
     * Adopt selected legacy simple products into KiotViet-managed stock.
     * A real run requires an explicit SKU allow-list; an unscoped run is only
     * available as a dry-run audit.
     */
    public static function run_unmanaged(array $opts = []): array
    {
        global $wpdb;
        $dry = !empty($opts['dry_run']);
        $skus = array_values(array_unique(array_filter(array_map('trim', (array) ($opts['skus'] ?? [])))));
        $run_id = 'unmanaged-' . gmdate('Ymd-His') . '-' . wp_generate_password(4, false);

        if (!$dry && !$skus && empty($opts['all'])) {
            return ['ok' => false, 'message' => 'Chạy thật bắt buộc phải có --sku hoặc --all.', 'run_id' => $run_id];
        }
        if (!$dry && !NX_KVS_Config::get('enabled')) {
            return ['ok' => false, 'message' => 'Đồng bộ đang TẮT (công tắc khẩn).', 'run_id' => $run_id];
        }

        $items = apply_filters('nx_kvs_items', null);
        if ($items === null) {
            $items = NX_KVS_API::all_products();
        }
        if ($items === null) {
            return ['ok' => false, 'message' => 'Không lấy được dữ liệu KiotViet: ' . NX_KVS_API::$last_error, 'run_id' => $run_id];
        }

        $plan = self::plan_unmanaged($items, $skus);
        if (!empty($opts['limit'])) {
            $plan = array_slice($plan, 0, (int) $opts['limit'], true);
        }
        $summary = [
            'products' => count($plan),
            'simple' => count(array_filter($plan, static fn($row) => $row['type'] === 'simple')),
            'variations' => count(array_filter($plan, static fn($row) => $row['type'] === 'variation')),
            'zero' => count(array_filter($plan, static fn($row) => (int) $row['qty'] === 0)),
            'positive' => count(array_filter($plan, static fn($row) => (int) $row['qty'] > 0)),
        ];

        if ($dry) {
            return ['ok' => true, 'message' => 'DRY-RUN: không ghi gì.', 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => 0];
        }
        if ($skus && count($plan) !== count($skus)) {
            return ['ok' => false, 'message' => 'Một hoặc nhiều SKU không hợp lệ, không phải sản phẩm đơn, đã quản lý tồn, hoặc không có trên KiotViet. Không ghi gì.', 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => 0];
        }
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 60)', NX_KVS_Sync::LOCK))) {
            return ['ok' => false, 'message' => 'Một lần đồng bộ khác đang chạy.', 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => 0];
        }

        $applied = 0;
        $parents = [];
        try {
            // Snapshot every product before the first write. A snapshot failure
            // aborts the whole batch, so a broad conversion is always reversible.
            $now = current_time('mysql', true);
            foreach ($plan as $row) {
                $pid = (int) $row['product_id'];
                $ok = $wpdb->insert(self::table(), ['run_id' => $run_id, 'post_id' => $pid, 'snapshot' => wp_json_encode(self::snapshot($pid)), 'created_at' => $now]);
                if ($ok === false) {
                    $wpdb->delete(self::table(), ['run_id' => $run_id]);
                    return ['ok' => false, 'message' => 'Không tạo đủ snapshot; đã dừng trước khi ghi dữ liệu.', 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => 0];
                }
            }
            foreach ($plan as $sku => $row) {
                if (!self::apply_unmanaged($sku, $row, $run_id)) {
                    throw new RuntimeException('Không thể cập nhật SKU trong kế hoạch.');
                }
                $applied++;
                if (!empty($row['parent_id'])) {
                    $parents[(int) $row['parent_id']] = true;
                }
            }
            foreach (array_keys($parents) as $parent_id) {
                WC_Product_Variable::sync((int) $parent_id);
                wc_delete_product_transients((int) $parent_id);
            }
        } catch (Throwable $e) {
            self::rollback($run_id);
            return ['ok' => false, 'message' => 'Chuyển đổi thất bại; snapshot đã được hoàn tác.', 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => 0];
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', NX_KVS_Sync::LOCK));
        }

        update_option('nx_kvs_last_unmanaged_convert', ['run_id' => $run_id, 'at' => gmdate('Y-m-d H:i:s'), 'summary' => $summary, 'applied' => $applied], false);
        return ['ok' => true, 'message' => "Đã chuyển {$applied} SKU bán được sang quản lý tồn theo KiotViet.", 'run_id' => $run_id, 'summary' => $summary, 'plan' => $plan, 'applied' => $applied];
    }

    private static function apply_unmanaged(string $sku, array $row, string $run_id): bool
    {
        global $wpdb;
        $pid = (int) $row['product_id'];
        $product = wc_get_product($pid);
        if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $product->get_manage_stock() !== false) {
            return false;
        }

        $now = current_time('mysql', true);
        $qty = (int) $row['qty'];
        $old = $product->get_stock_quantity();
        $product->set_manage_stock(true);
        $product->set_stock_quantity($qty);
        $product->set_stock_status($qty > 0 ? 'instock' : ($product->backorders_allowed() ? 'onbackorder' : 'outofstock'));
        $product->save();
        wc_delete_product_transients($pid);

        $wpdb->insert(NX_KVS_Sync::table(), [
            'run_id' => $run_id, 'source' => 'convert-unmanaged', 'sku' => $sku, 'product_id' => $pid,
            'old_qty' => $old === null ? null : (int) $old, 'new_qty' => $qty, 'created_at' => $now,
        ]);
        return true;
    }

    /**
     * @param array $opts dry_run, parents[] (ids), limit_parents
     */
    public static function run(array $opts = []): array
    {
        global $wpdb;
        $dry = !empty($opts['dry_run']);
        $run_id = 'conv-' . gmdate('Ymd-His') . '-' . wp_generate_password(4, false);

        if (!$dry && !NX_KVS_Config::get('enabled')) {
            return ['ok' => false, 'message' => 'Đồng bộ đang TẮT (công tắc khẩn).', 'run_id' => $run_id];
        }

        $items = apply_filters('nx_kvs_items', null);
        if ($items === null) {
            $items = NX_KVS_API::all_products();
        }
        if ($items === null) {
            return ['ok' => false, 'message' => 'Không lấy được dữ liệu KiotViet: ' . NX_KVS_API::$last_error, 'run_id' => $run_id];
        }

        $plan = self::plan($items);
        if (!empty($opts['parents'])) {
            $plan = array_intersect_key($plan, array_flip(array_map('intval', $opts['parents'])));
        }
        if (!empty($opts['limit_parents'])) {
            $plan = array_slice($plan, 0, (int) $opts['limit_parents'], true);
        }

        $sum = ['parents' => count($plan), 'kv_variations' => 0, 'other_variations' => 0, 'kv_in_stock' => 0, 'kv_zero' => 0,
                'parents_all_zero' => 0, 'parents_currently_instock_but_all_zero' => 0];
        foreach ($plan as $g) {
            $sum['kv_variations'] += count($g['kv']);
            $sum['other_variations'] += count($g['other']);
            $sum['kv_in_stock'] += $g['kv_in'];
            $sum['kv_zero'] += count($g['kv']) - $g['kv_in'];
            if ($g['kv_sum'] === 0 && !$g['other']) {
                $sum['parents_all_zero']++;
                if ($g['parent_status'] === 'instock') {
                    $sum['parents_currently_instock_but_all_zero']++;
                }
            }
        }

        if ($dry) {
            return ['ok' => true, 'message' => 'DRY-RUN: không ghi gì.', 'run_id' => $run_id, 'summary' => $sum, 'plan' => $plan, 'applied' => 0];
        }

        // Same lock the scheduled sync uses, so the two can never interleave.
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 60)', NX_KVS_Sync::LOCK))) {
            return ['ok' => false, 'message' => 'Một lần đồng bộ khác đang chạy.', 'run_id' => $run_id];
        }
        $applied = 0;
        try {
            foreach ($plan as $par => $g) {
                if (self::apply_parent((int) $par, $g, $run_id)) {
                    $applied++;
                }
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', NX_KVS_Sync::LOCK));
        }
        update_option('nx_kvs_last_convert', ['run_id' => $run_id, 'at' => gmdate('Y-m-d H:i:s'), 'summary' => $sum, 'applied' => $applied], false);
        return ['ok' => true, 'message' => "Đã chuyển {$applied} sản phẩm cha.", 'run_id' => $run_id, 'summary' => $sum, 'applied' => $applied, 'plan' => $plan];
    }

    private static function apply_parent(int $par, array $g, string $run_id): bool
    {
        global $wpdb;
        $parent = wc_get_product($par);
        if (!$parent || !$parent->is_type('variable')) {
            return false;
        }

        // 1) snapshot (parent + every child we may touch) BEFORE writing anything
        $touch = array_merge([$par], array_keys($g['kv']), $g['other']);
        $now = current_time('mysql', true);
        foreach ($touch as $pid) {
            $wpdb->insert(self::table(), ['run_id' => $run_id, 'post_id' => (int) $pid, 'snapshot' => wp_json_encode(self::snapshot((int) $pid)), 'created_at' => $now]);
        }

        // 2) children that KiotViet knows: own stock = KiotViet quantity
        foreach ($g['kv'] as $vid => $row) {
            $v = wc_get_product((int) $vid);
            if (!$v) {
                continue;
            }
            $q = (int) $row['qty'];
            $v->set_manage_stock(true);
            $v->set_stock_quantity($q);
            $v->set_stock_status($q > 0 ? 'instock' : ($v->backorders_allowed() ? 'onbackorder' : 'outofstock'));
            $v->save();
            $wpdb->insert(NX_KVS_Sync::table(), ['run_id' => $run_id, 'source' => 'convert', 'sku' => $row['sku'], 'product_id' => (int) $vid,
                'old_qty' => $g['parent_qty'] === null ? null : (int) $g['parent_qty'], 'new_qty' => $q, 'created_at' => $now]);
        }

        // 3) children KiotViet does not know: keep exactly what shoppers see today
        foreach ($g['other'] as $vid) {
            $v = wc_get_product((int) $vid);
            if (!$v) {
                continue;
            }
            $visible_in = $v->is_in_stock(); // effective availability while the parent still manages stock
            $v->set_manage_stock(false);
            $v->set_stock_status($visible_in ? 'instock' : 'outofstock');
            $v->save();
        }

        // 4) the parent stops managing stock; WooCommerce derives its status from the children
        $parent = wc_get_product($par);
        $parent->set_manage_stock(false);
        $parent->save();
        if (class_exists('WC_Product_Variable')) {
            WC_Product_Variable::sync($par);
        }
        wc_delete_product_transients($par);
        return true;
    }

    public static function rollback(string $run_id): int
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE run_id=%s ORDER BY id DESC', $run_id));
        $parents = [];
        $n = 0;
        foreach ($rows as $r) {
            $pid = (int) $r->post_id;
            $snap = json_decode($r->snapshot, true);
            if (!is_array($snap)) {
                continue;
            }
            foreach (self::KEYS as $k) {
                if (array_key_exists($k, $snap) && $snap[$k] !== null) {
                    update_post_meta($pid, $k, $snap[$k]);
                } else {
                    delete_post_meta($pid, $k);
                }
            }
            clean_post_cache($pid);
            wc_delete_product_transients($pid);
            $post = get_post($pid);
            if ($post && $post->post_type === 'product_variation') {
                $parents[(int) $post->post_parent] = 1;
            }
            $n++;
        }
        foreach (array_keys($parents) as $par) {
            WC_Product_Variable::sync($par);
            wc_delete_product_transients($par);
        }
        $wpdb->delete(NX_KVS_Sync::table(), ['run_id' => $run_id]);
        return $n;
    }
}
