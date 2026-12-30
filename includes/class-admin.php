<?php
defined('ABSPATH') || exit;

/** WooCommerce → "Đồng bộ KiotViet": status, kill switch, settings, change log. */
class NX_KVS_Admin
{
    const SLUG = 'nx-kvs';

    public static function register(): void
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_nx_kvs_save', [__CLASS__, 'save']);
    }

    public static function menu(): void
    {
        add_submenu_page('woocommerce', 'Đồng bộ tồn kho KiotViet', 'Đồng bộ KiotViet', 'manage_woocommerce', self::SLUG, [__CLASS__, 'render']);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('Không có quyền.', 403);
        }
        check_admin_referer('nx_kvs_save');

        update_option('nx_kvs_enabled', !empty($_POST['enabled']) ? 1 : 0);
        $metric = isset($_POST['metric']) && $_POST['metric'] === 'onhand' ? 'onhand' : 'available';
        update_option('nx_kvs_metric', $metric);

        $branches = isset($_POST['branch_ids']) && is_array($_POST['branch_ids']) ? array_map('intval', $_POST['branch_ids']) : [];
        update_option('nx_kvs_branch_ids', implode(',', array_filter($branches)));

        update_option('nx_kvs_max_to_zero', max(0, (int) ($_POST['max_to_zero'] ?? 300)));
        update_option('nx_kvs_max_changes', max(0, (int) ($_POST['max_changes'] ?? 1500)));

        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'saved' => 1], admin_url('admin.php')));
        exit;
    }

    public static function render(): void
    {
        global $wpdb;
        if (!current_user_can('manage_woocommerce')) {
            wp_die('Không có quyền.', 403);
        }

        $last = get_option('nx_kvs_last_real_run');
        $last_any = get_option('nx_kvs_last_run');
        $branches = get_option('nx_kvs_branches', []);
        $sel = NX_KVS_Config::branch_ids();
        $log = $wpdb->get_results('SELECT * FROM ' . NX_KVS_Sync::table() . ' ORDER BY id DESC LIMIT 60');
        $ws = get_option('nx_kvs_webhook_stats', []);

        echo '<div class="wrap"><h1>Đồng bộ tồn kho KiotViet → Website</h1>';
        if (!empty($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Đã lưu cài đặt.</p></div>';
        }
        echo '<p class="description">Chỉ đồng bộ <strong>số lượng tồn</strong> (theo SKU) và trạng thái còn/hết hàng. Không đổi tên, giá, danh mục, ảnh hay đơn hàng.</p>';

        echo '<h2>Trạng thái</h2><table class="widefat striped" style="max-width:780px"><tbody>';
        printf('<tr><th>Công tắc</th><td>%s</td></tr>', NX_KVS_Config::get('enabled') ? '<b style="color:#1a7f37">BẬT</b>' : '<b style="color:#b32d2e">TẮT — không ghi gì</b>');
        printf('<tr><th>Lần chạy thật gần nhất</th><td>%s</td></tr>', $last ? esc_html(sprintf('%s UTC · %s · %s', $last['at'] ?? '', $last['source'] ?? '', $last['message'] ?? '')) : '—');
        printf('<tr><th>Lần chạy gần nhất (kể cả thử)</th><td>%s</td></tr>', $last_any ? esc_html(sprintf('%s UTC · %s', $last_any['at'] ?? '', $last_any['message'] ?? '')) : '—');
        printf('<tr><th>Thống kê lần gần nhất</th><td><code>%s</code></td></tr>', esc_html(wp_json_encode($last_any['stats'] ?? [])));
        printf('<tr><th>Webhook</th><td>%s · <code>%s</code></td></tr>', NX_KVS_Config::get('webhook_secret') ? 'đã cấu hình khóa' : '<b>chưa cấu hình</b>', esc_html(rest_url('nx-kvs/v1/webhook')));
        printf('<tr><th>Webhook đã nhận</th><td><code>%s</code></td></tr>', esc_html(wp_json_encode($ws)));
        echo '</tbody></table>';

        echo '<h2>Cài đặt</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="nx_kvs_save">';
        wp_nonce_field('nx_kvs_save');
        echo '<table class="form-table"><tbody>';
        printf('<tr><th>Bật đồng bộ</th><td><label><input type="checkbox" name="enabled" value="1"%s> Cho phép ghi tồn kho (bỏ chọn = công tắc khẩn, dừng ngay)</label></td></tr>', NX_KVS_Config::get('enabled') ? ' checked' : '');
        echo '<tr><th>Chi nhánh tính tồn</th><td>';
        if ($branches) {
            foreach ($branches as $id => $name) {
                printf('<label style="display:block"><input type="checkbox" name="branch_ids[]" value="%d"%s> %s <small>(#%d)</small></label>', $id, in_array((int) $id, $sel, true) ? ' checked' : '', esc_html($name), $id);
            }
            echo '<p class="description">Không chọn chi nhánh nào = cộng tất cả chi nhánh.</p>';
        } else {
            echo '<em>Chạy đồng bộ (hoặc dry-run) một lần để lấy danh sách chi nhánh.</em>';
        }
        echo '</td></tr>';
        printf('<tr><th>Cách tính</th><td><label><input type="radio" name="metric" value="available"%s> Tồn khả dụng (tồn − hàng KiotViet đã đặt)</label><br><label><input type="radio" name="metric" value="onhand"%s> Tồn thực tế</label></td></tr>', NX_KVS_Config::get('metric') === 'available' ? ' checked' : '', NX_KVS_Config::get('metric') === 'onhand' ? ' checked' : '');
        printf('<tr><th>Ngưỡng an toàn</th><td>Dừng nếu quá <input type="number" name="max_to_zero" value="%d" min="0" style="width:80px"> SKU sắp về 0, hoặc quá <input type="number" name="max_changes" value="%d" min="0" style="width:90px"> SKU thay đổi trong 1 lần.</td></tr>', (int) NX_KVS_Config::get('max_to_zero'), (int) NX_KVS_Config::get('max_changes'));
        echo '</tbody></table><p><button class="button button-primary">Lưu cài đặt</button></p></form>';

        echo '<h2>60 thay đổi gần nhất</h2><table class="widefat striped"><thead><tr><th>Thời gian (UTC)</th><th>SKU</th><th>Cũ</th><th>Mới</th><th>Nguồn</th><th>Lần chạy</th></tr></thead><tbody>';
        if (!$log) {
            echo '<tr><td colspan="6">Chưa có thay đổi nào.</td></tr>';
        }
        foreach ($log as $r) {
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td><b>%d</b></td><td>%s</td><td><small>%s</small></td></tr>', esc_html($r->created_at), esc_html($r->sku), $r->old_qty === null ? '—' : (int) $r->old_qty, (int) $r->new_qty, esc_html($r->source), esc_html($r->run_id));
        }
        echo '</tbody></table></div>';
    }
}
