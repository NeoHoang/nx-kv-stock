<?php
defined('ABSPATH') || exit;

/**
 * wp nx kvs sync [--dry-run] [--limit=N] [--sku=A,B] [--source=cron] [--force-guard]
 * wp nx kvs status
 * wp nx kvs rollback <run_id>
 * wp nx kvs config [--key=value ...]
 * wp nx kvs webhook-secret   (prints a freshly generated secret, stores it)
 */
class NX_KVS_CLI
{
    /**
     * Pull stock from KiotViet and apply it by SKU.
     *
     * ## OPTIONS
     * [--dry-run]       Compare only, write nothing.
     * [--limit=<n>]     Apply at most n SKUs (canary run).
     * [--sku=<codes>]   Comma separated SKUs to process.
     * [--source=<s>]    Label stored in the change log (cron, manual, canary…).
     * [--force-guard]   Ignore the max-to-zero / max-changes safety limits.
     * [--format=<f>]    table|json for the change list in dry-run (default table).
     */
    public function sync($args, $a)
    {
        $res = NX_KVS_Sync::run([
            'dry_run'     => isset($a['dry-run']),
            'limit'       => isset($a['limit']) ? (int) $a['limit'] : 0,
            'skus'        => isset($a['sku']) ? array_filter(array_map('trim', explode(',', $a['sku']))) : [],
            'source'      => $a['source'] ?? 'manual',
            'force_guard' => isset($a['force-guard']),
        ]);

        WP_CLI::log('[' . gmdate('Y-m-d H:i:s') . ' UTC] run_id: ' . $res['run_id']);
        WP_CLI::log('stats: ' . wp_json_encode(array_diff_key($res['stats'], ['manage_off_skus' => 1])));
        if (!empty($res['timing'])) {
            $t = $res['timing'];
            WP_CLI::log(sprintf('time: total %.2fs (KiotViet fetch %.2fs, compare %.2fs, write %.2fs)', $t['total_s'], $t['fetch_s'], $t['plan_s'], $t['apply_s']));
        }
        if (!empty($res['changes']) && isset($a['dry-run'])) {
            $rows = array_map(static fn($c) => ['sku' => $c['sku'], 'old' => $c['old'], 'new' => $c['new']], array_slice($res['changes'], 0, (int) ($a['show'] ?? 25)));
            WP_CLI\Utils\format_items($a['format'] ?? 'table', $rows, ['sku', 'old', 'new']);
        }
        if (!$res['ok']) {
            WP_CLI::error($res['message']);
        }
        WP_CLI::success($res['message'] . (isset($res['planned']) ? ' (kế hoạch: ' . $res['planned'] . ' thay đổi)' : ''));
    }

    /**
     * Move variations whose stock is managed on the parent to per-variation stock.
     *
     * ## OPTIONS
     * [--dry-run]            Show the plan only.
     * [--parent=<ids>]       Comma separated parent product ids (e.g. a canary of one).
     * [--limit-parents=<n>]  Process at most n parents.
     * [--csv=<file>]         Write the plan (one row per parent) to a CSV file.
     *
     * @subcommand convert
     */
    public function convert($args, $a)
    {
        $res = NX_KVS_Convert::run([
            'dry_run'       => isset($a['dry-run']),
            'parents'       => isset($a['parent']) ? array_filter(array_map('intval', explode(',', $a['parent']))) : [],
            'limit_parents' => isset($a['limit-parents']) ? (int) $a['limit-parents'] : 0,
        ]);
        WP_CLI::log('run_id: ' . $res['run_id']);
        if (isset($res['summary'])) {
            WP_CLI::log('summary: ' . wp_json_encode($res['summary']));
        }
        if (!empty($a['csv']) && !empty($res['plan'])) {
            $fh = fopen($a['csv'], 'w');
            fputcsv($fh, ['parent_id', 'ten_san_pham', 'bien_the_trong_kiotviet', 'bien_the_con_hang', 'tong_ton_kiotviet', 'bien_the_khong_co_trong_kiotviet', 'ton_chung_hien_tai', 'trang_thai_hien_tai', 'se_het_hang_hoan_toan']);
            foreach ($res['plan'] as $id => $g) {
                fputcsv($fh, [$id, $g['name'], count($g['kv']), $g['kv_in'], $g['kv_sum'], count($g['other']), $g['parent_qty'], $g['parent_status'], ($g['kv_sum'] === 0 && !$g['other']) ? 'CÓ' : '']);
            }
            fclose($fh);
            WP_CLI::log('csv: ' . $a['csv']);
        }
        if (!$res['ok']) {
            WP_CLI::error($res['message']);
        }
        WP_CLI::success($res['message']);
    }

    /**
     * Adopt legacy simple products and variations into KiotViet stock management.
     *
     * ## OPTIONS
     * [--dry-run]      Show the plan only; an unscoped audit is allowed.
     * [--sku=<codes>]  Comma separated SKU allow-list.
     * [--all]          Convert every eligible matched SKU. Required for an unscoped real run.
     * [--limit=<n>]    Limit the dry-run result.
     *
     * @subcommand convert-unmanaged
     */
    public function convert_unmanaged($args, $a)
    {
        $res = NX_KVS_Convert::run_unmanaged([
            'dry_run' => isset($a['dry-run']),
            'skus'    => isset($a['sku']) ? array_filter(array_map('trim', explode(',', $a['sku']))) : [],
            'limit'   => isset($a['limit']) ? (int) $a['limit'] : 0,
            'all'     => isset($a['all']),
        ]);
        WP_CLI::log('run_id: ' . $res['run_id']);
        if (isset($res['summary'])) {
            WP_CLI::log('summary: ' . wp_json_encode($res['summary']));
        }
        if (!empty($res['plan'])) {
            $rows = [];
            foreach ($res['plan'] as $sku => $row) {
                $rows[] = ['sku' => $sku, 'product_id' => $row['product_id'], 'type' => $row['type'], 'old_status' => $row['status'], 'new_qty' => $row['qty']];
            }
            \WP_CLI\Utils\format_items('table', $rows, ['sku', 'product_id', 'type', 'old_status', 'new_qty']);
        }
        if (!$res['ok']) {
            WP_CLI::error($res['message']);
        }
        WP_CLI::success($res['message']);
    }

    /** @subcommand convert-rollback */
    public function convert_rollback($args)
    {
        if (empty($args[0])) {
            WP_CLI::error('Usage: wp nx kvs convert-rollback <run_id>');
        }
        $n = NX_KVS_Convert::rollback($args[0]);
        WP_CLI::success("Đã hoàn tác {$n} bản ghi của {$args[0]}.");
    }

    /**
     * Duration of recent runs and averages per source.
     *
     * [--last=<n>]  How many recent runs to list (default 15).
     */
    public function timings($args, $a)
    {
        $hist = get_option('nx_kvs_run_history', []);
        $hist = is_array($hist) ? array_values(array_filter($hist, static fn($h) => $h['total_s'] !== null)) : [];
        if (!$hist) {
            WP_CLI::log('Chưa có dữ liệu thời gian.');
            return;
        }
        $last = array_slice($hist, -(int) ($a['last'] ?? 15));
        \WP_CLI\Utils\format_items('table', array_map(static fn($h) => [
            'at (UTC)' => $h['at'], 'source' => $h['source'] . ($h['dry'] ? ' (dry)' : ''), 'changes' => $h['changes'],
            'applied' => $h['applied'], 'total_s' => $h['total_s'], 'fetch_s' => $h['fetch_s'], 'compare_s' => $h['plan_s'], 'write_s' => $h['apply_s'],
        ], $last), ['at (UTC)', 'source', 'changes', 'applied', 'total_s', 'fetch_s', 'compare_s', 'write_s']);

        $by = [];
        foreach ($hist as $h) {
            $by[$h['source'] . ($h['dry'] ? ' (dry)' : '')][] = (float) $h['total_s'];
        }
        foreach ($by as $src => $v) {
            sort($v);
            WP_CLI::log(sprintf('%s: n=%d avg=%.2fs min=%.2fs max=%.2fs p95=%.2fs', $src, count($v), array_sum($v) / count($v), $v[0], end($v), $v[(int) floor(0.95 * (count($v) - 1))]));
        }
    }

    public function status()
    {
        WP_CLI::log('enabled: ' . (NX_KVS_Config::get('enabled') ? 'yes' : 'NO (kill switch)'));
        WP_CLI::log('metric: ' . NX_KVS_Config::get('metric') . ' | branches: ' . (NX_KVS_Config::get('branch_ids') ?: 'all'));
        WP_CLI::log('guards: max_to_zero=' . NX_KVS_Config::get('max_to_zero') . ' max_changes=' . NX_KVS_Config::get('max_changes'));
        WP_CLI::log('auto_manage_stock: ' . (NX_KVS_Config::get('auto_manage_stock') ? 'yes' : 'no'));
        WP_CLI::log('last_run: ' . wp_json_encode(get_option('nx_kvs_last_run')));
        WP_CLI::log('last_real_run: ' . wp_json_encode(get_option('nx_kvs_last_real_run')));
        WP_CLI::log('webhook: ' . (NX_KVS_Config::get('webhook_secret') ? 'secret set' : 'NOT configured') . ' stats=' . wp_json_encode(get_option('nx_kvs_webhook_stats')));
        WP_CLI::log('branches seen: ' . wp_json_encode(get_option('nx_kvs_branches'), JSON_UNESCAPED_UNICODE));
    }

    /** @subcommand rollback */
    public function rollback($args)
    {
        if (empty($args[0])) {
            WP_CLI::error('Usage: wp nx kvs rollback <run_id>');
        }
        $n = NX_KVS_Sync::rollback($args[0]);
        WP_CLI::success("Đã hoàn tác {$n} SKU của lần chạy {$args[0]}.");
    }

    /** Set options: wp nx kvs config --enabled=0 --metric=onhand --branch_ids=123,456 */
    public function config($args, $a)
    {
        $allowed = array_keys(NX_KVS_Config::DEFAULTS);
        foreach ($a as $k => $v) {
            if ($k === 'webhook_secret' || !in_array($k, $allowed, true)) {
                WP_CLI::warning("bỏ qua: $k");
                continue;
            }
            update_option('nx_kvs_' . $k, in_array($k, ['enabled', 'max_to_zero', 'max_changes', 'auto_manage_stock'], true) ? (int) $v : $v);
            WP_CLI::log("$k = $v");
        }
    }

    /** @subcommand webhook-secret */
    public function webhook_secret()
    {
        $s = wp_generate_password(40, false);
        update_option('nx_kvs_webhook_secret', $s, false);
        WP_CLI::log('Secret mới (dán vào KiotViet khi đăng ký webhook):');
        WP_CLI::log($s);
    }
}

WP_CLI::add_command('nx kvs', 'NX_KVS_CLI');
