# Refund & Replacement Audit for WooCommerce

**Free WooCommerce plugin for clothing and footwear stores.** See the real margin for every size and color after partial refunds, amount-only refunds, free replacement orders and returns that never went back on sale.

![Refund & Replacement Audit](docs/banner.png)

## Why

WooCommerce reports a sale per product. It doesn't tell you that:

- a partial refund hit only one item of a multi-item order,
- a refund was typed in as an amount, with no item selected,
- a free replacement went out as a separate 100%-discount order,
- a returned item was refunded but never put back on sale.

So a size or color can look profitable while it actually loses money.

## What it does

**WooCommerce → Refund Audit**

- **SKU Summary** — per variation: revenue after discounts, refunds, cost of goods of the original sales, restored cost (restocked units only), replacement cost and estimated margin. Shipping is shown separately.
- **Needs Review** — everything the plugin won't guess: amount-only refunds (link to an item or book as a shipping refund), free orders without a link to the original item (pick from candidates — a matching SKU alone is not treated as proof), and items with no recorded cost. Until they are resolved, the report is marked *preliminary* and those amounts stay outside the SKU rows.
- **Download CSV** — the final report with an allocation log.
- **Demo data** — 7 hidden products and 9 fictional orders that cover every case. Emails are muted, one click removes everything.

![SKU Summary](docs/screenshot-sku-summary.png)

**Read-only:** it never changes orders, refunds or stock. Review decisions are stored in one plugin option. HPOS compatible.

## Install

1. Click **Code → Download ZIP** on this page.
2. In WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, **Activate**.
3. Open **WooCommerce → Refund Audit**. On a test site, try **Demo data → Create demo orders** first.

Requires WordPress 6.2+, WooCommerce 8+, PHP 7.4+.

## How it calculates

```
estimated margin = revenue after discounts − refunds − COGS of sales
                   + restored COGS − replacement COGS
```

- Integer-cent arithmetic, store currency only (other currencies are skipped and counted), amounts excluding tax.
- **Cost of goods:** WooCommerce Cost of Goods Sold, Cost of Goods (SkyVerge) or WPFactory order meta, or a cost you enter in Needs Review.
- **Restored cost:** only units WooCommerce restocked when refunding ("Restock refunded items" on a stock-managed product), or units you mark as back in sellable stock.
- **Free replacements:** an order where every product line totals 0. If an item has the meta `_rra_original_item_id` (an order item ID), its cost goes to that original item automatically; otherwise it waits in Needs Review. The cost is booked to the **original** item's variation, not to the replacement's.
- Each refund and replacement is counted exactly once.

This is an operational estimate of contribution margin, **not accounting profit**.

## Tests

```
php tests/test-plugin.php
```

Runs the collector and calculator against stubbed WooCommerce orders for all four scenarios (55 checks).

## License

GPL-2.0-or-later. Made by [artflow](https://artflow.dev) — WordPress, WooCommerce and Shopify development.
