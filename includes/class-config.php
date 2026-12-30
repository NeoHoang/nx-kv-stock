<?php
defined('ABSPATH') || exit;

/**
 * Settings. Credentials come from the NX_KV_* constants in wp-config.php (same
 * ones the old plugin used) and fall back to the old nx_kv_* options.
 */
class NX_KVS_Config
{
    const DEFAULTS = [
        'enabled'         => 1,                         // kill switch (0 = nothing is ever written)
        'metric'          => 'available',               // available = onHand - reserved ; onhand = onHand
        'branch_ids'      => '',                        // csv of KiotViet branch ids; '' = all branches summed
        'max_to_zero'     => 300,                       // abort a run if more SKUs than this would become 0
        'max_changes'     => 1500,                      // abort a run if more SKUs than this would change
        'auto_manage_stock' => 0,                       // adopt matched sellable SKUs that have stock management off
        'webhook_secret'  => '',
    ];

    public static function get(string $key)
    {
        $default = self::DEFAULTS[$key] ?? null;
        $val = get_option('nx_kvs_' . $key, $default);
        return $val;
    }

    public static function credential(string $key): string
    {
        $map = ['client_id' => 'NX_KV_CLIENT_ID', 'client_secret' => 'NX_KV_CLIENT_SECRET', 'retailer' => 'NX_KV_RETAILER'];
        if (isset($map[$key]) && defined($map[$key])) {
            return (string) constant($map[$key]);
        }
        return (string) get_option('nx_kv_' . $key, '');
    }

    /** @return int[] */
    public static function branch_ids(): array
    {
        $raw = (string) self::get('branch_ids');
        $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', $raw)));
        return array_values($ids);
    }
}
