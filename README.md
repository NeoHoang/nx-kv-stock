# nx-kv-stock

A WooCommerce plugin that keeps stock quantities in line with KiotViet, a Vietnamese point-of-sale system. The sync is one-way and matches products by SKU. It never changes names, prices, categories, images or publish status.

Written by Phúc Thái Tech, working with Claude Code and Codex.

## Where to start reading

| File | What it does |
| --- | --- |
| `includes/class-sync.php` | Plans the changes, applies them, logs them and rolls them back |
| `includes/class-webhook.php` | Checks the webhook signature, drops duplicates and queues the work |
| `includes/class-api.php` | KiotViet API client with retries and paging |
| `includes/class-convert.php` | One-off migration from shared parent stock to per-variation stock |
| `includes/class-cli.php` | WP-CLI commands |
| `includes/class-admin.php` | Settings page and recent change log |

## Design notes

- **Plan first, then write.** `plan()` only reads, so `--dry-run` shows what a real run would do.
- **No N+1 queries when planning.** Products are looked up in batches of 200, and their posts, terms and meta are loaded into the cache together. On a test store with 1,305 feed items, planning went from 8,721 queries to 46 with the same result.
- **An incomplete feed is refused.** If a page fails, or more than 2% of the products are missing, nothing is written.
- **Safety limits.** A run stops if too many SKUs would change or drop to zero.
- **One writer at a time.** Full runs take a MySQL `GET_LOCK`.
- **Webhooks carry no trusted numbers.** The handler queues SKUs, and the job reads the current quantity from KiotViet again.
- **Rollback.** Every run has an id, and `wp nx kvs rollback <run_id>` restores the earlier quantities.

## Known limits

- Writes still go through `WC_Product::save()` one product at a time, so that WooCommerce hooks run.
- Webhook jobs do not take the lock used by full runs.
- There are no automated tests in this repository.

## Setup

Define `NX_KV_CLIENT_ID`, `NX_KV_CLIENT_SECRET` and `NX_KV_RETAILER` in `wp-config.php`. No credentials are stored in this code. Then run:

```
wp nx kvs sync --dry-run
wp nx kvs sync --limit=10
```

Admin screens and messages are in Vietnamese.
