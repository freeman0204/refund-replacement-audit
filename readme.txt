=== Refund & Replacement Audit for WooCommerce ===
Contributors: artflowdev
Tags: woocommerce, refunds, profit, cost of goods, variations
Requires at least: 6.2
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See where partial refunds, amount-only refunds, free replacement orders and returns distort margin per variation (SKU, size, color).

== Description ==

Built for clothing and footwear stores. WooCommerce shows sales per product, but the real margin of a size or color is hidden by:

* partial refunds tied to one item in a multi-item order,
* refunds entered as an amount only, with no item selected,
* free replacements sent as a separate order at 100% discount,
* returns that went back on the shelf versus returns that did not.

The plugin adds **WooCommerce → Refund Audit** with two views:

* **SKU Summary** — per variation: revenue after discounts, refunds, cost of goods of the original sales, restored cost (only for restocked units), replacement cost and estimated margin. Shipping is reported separately.
* **Needs Review** — every item the plugin will not guess: amount-only refunds (link to an item or book as a shipping refund), free orders with no link to the original item (pick from candidates — a matching SKU alone is not treated as proof), and items with no recorded cost. While anything is open the report is marked preliminary and the open amounts are shown outside the SKU rows.

After review, download the final report as CSV.

**Read-only.** The plugin never changes orders, refunds or stock. Review decisions are stored in one plugin option.

**Where cost comes from:** WooCommerce Cost of Goods Sold (order item, then product), Cost of Goods for WooCommerce (SkyVerge) and Cost of Goods by WPFactory order meta, or a cost you enter for that item in Needs Review.

**Restored cost:** only for units WooCommerce restocked when the refund was made ("Restock refunded items", product with stock management), or units you mark as returned to sellable stock while reviewing an amount-only refund.

**Free replacements:** an order in which every product line totals 0 is treated as a free order. If its item has the meta key `_rra_original_item_id` (an order item ID), the cost is booked to that original item automatically. Otherwise it waits in Needs Review.

**Demo data:** the Demo data tab creates 7 hidden products and 9 fictional orders covering every case, with emails muted. Delete removes exactly what it created. Use on a test site.

All arithmetic is in integer cents, in the store currency, excluding tax. Orders in other currencies are skipped and counted. This is an operational estimate, not accounting profit.

== Installation ==

1. Upload the `refund-replacement-audit` folder to `/wp-content/plugins/` or install the zip via Plugins → Add New → Upload.
2. Activate it. WooCommerce must be active.
3. Open WooCommerce → Refund Audit.

== Frequently Asked Questions ==

= Does it change my orders? =
No. It only reads orders. Decisions live in the `rra_decisions` option and are removed on uninstall.

= Which orders are included? =
Orders created in the selected date range with status completed, processing, on hold or refunded (filter `rra_order_statuses`). Refunds of those orders are included whatever their date.

= Is it compatible with HPOS? =
Yes, it uses the WooCommerce order API and declares HPOS compatibility.

== Changelog ==

= 1.0.0 =
* First release.
