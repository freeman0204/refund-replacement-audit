<?php
/**
 * Reads WooCommerce orders, refunds and zero-total replacement orders into the
 * normalized dataset used by RRA_Calculator. Read-only: never writes to orders.
 *
 * @package RefundReplacementAudit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collector.
 */
class RRA_Collector {

	const MAX_ORDERS       = 10000;
	const PAGE_SIZE        = 200;
	const LOOKBACK_DAYS    = 365;
	const MAX_CUSTOMER_ORD = 50;

	/**
	 * Order statuses that count as sales.
	 *
	 * @return array
	 */
	public static function statuses() {
		return apply_filters( 'rra_order_statuses', array( 'wc-completed', 'wc-processing', 'wc-on-hold', 'wc-refunded' ) );
	}

	/**
	 * Converts a WooCommerce amount to integer cents without accumulating float error.
	 *
	 * @param mixed $v Amount.
	 * @return int
	 */
	public static function cents( $v ) {
		$s   = number_format( (float) $v, 2, '.', '' );
		$neg = '-' === substr( $s, 0, 1 );
		$s   = ltrim( $s, '-' );
		list( $w, $f ) = explode( '.', $s );
		$c = (int) $w * 100 + (int) $f;
		return $neg ? -$c : $c;
	}

	/**
	 * Builds the dataset for a date range (Y-m-d, inclusive, site timezone).
	 *
	 * @param string $from From date.
	 * @param string $to   To date.
	 * @return array
	 */
	public static function collect( $from, $to ) {
		$currency = get_woocommerce_currency();
		$data     = array(
			'currency'     => $currency,
			'lines'        => array(),
			'line_order'   => array(),
			'shipping'     => array(),
			'refunds'      => array(),
			'replacements' => array(),
			'skipped'      => array(
				'other_currency' => 0,
				'capped'         => false,
			),
			'orders'       => 0,
		);

		$page        = 1;
		$replacement = array();
		do {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => self::statuses(),
					'date_created' => $from . '...' . $to,
					'limit'        => self::PAGE_SIZE,
					'page'         => $page,
					'orderby'      => 'date',
					'order'        => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				if ( $data['orders'] >= self::MAX_ORDERS ) {
					$data['skipped']['capped'] = true;
					break 2;
				}
				if ( $order->get_currency() !== $currency ) {
					++$data['skipped']['other_currency'];
					continue;
				}
				++$data['orders'];
				if ( self::is_free_order( $order ) ) {
					$replacement[] = $order;
					continue;
				}
				self::add_order( $data, $order, true );
			}
			++$page;
		} while ( count( $orders ) === self::PAGE_SIZE );

		foreach ( $replacement as $order ) {
			self::add_replacement_order( $data, $order );
		}
		return $data;
	}

	/**
	 * A free order: has product lines and every product line total is zero.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_free_order( $order ) {
		$items = $order->get_items( 'line_item' );
		if ( ! $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( 0 !== self::cents( $item->get_total() ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Customer key: account id or hashed billing email.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function customer_key( $order ) {
		$id = (int) $order->get_customer_id();
		if ( $id > 0 ) {
			return 'u' . $id;
		}
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		return '' === $email ? '' : 'e' . md5( $email );
	}

	/**
	 * Product description of an order item.
	 *
	 * @param WC_Order_Item_Product $item Item.
	 * @return array
	 */
	public static function describe_item( $item ) {
		$product = $item->get_product();
		$key     = $item->get_variation_id() ? 'v' . $item->get_variation_id() : 'p' . $item->get_product_id();
		$sku     = $product ? (string) $product->get_sku() : '';
		$name    = $item->get_name();
		$variant = '';
		if ( $product && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$name = $parent->get_name();
			}
			$variant = wp_strip_all_tags( wc_get_formatted_variation( $product, true, true, false ) );
		} elseif ( $item->get_variation_id() ) {
			$parts = array();
			foreach ( $item->get_formatted_meta_data( '_', true ) as $m ) {
				$parts[] = wp_strip_all_tags( $m->display_key . ': ' . $m->display_value );
			}
			$variant = implode( ', ', $parts );
		}
		if ( '' === $sku ) {
			$sku = '(no SKU) #' . ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
		}
		return array(
			'key'     => $key,
			'sku'     => $sku,
			'product' => html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ),
			'variant' => html_entity_decode( $variant, ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * Unit cost recorded for an item, in cents, plus its source. Null when unknown.
	 *
	 * Order: native WooCommerce COGS on the order item, Cost of Goods (SkyVerge) and
	 * WPFactory item meta, then the product's current cost (native, plugin meta, or this plugin's demo meta).
	 *
	 * @param WC_Order_Item_Product $item Item.
	 * @return array [ cents|null, source ]
	 */
	public static function unit_cost( $item ) {
		$qty = max( 1, abs( (int) $item->get_quantity() ) );
		try {
			if ( method_exists( $item, 'get_cogs_value' ) ) {
				$v = (float) $item->get_cogs_value();
				if ( $v > 0 ) {
					return array( (int) round( self::cents( $v ) / $qty ), 'WooCommerce COGS (order)' );
				}
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// COGS feature disabled: fall through.
		}
		$total = $item->get_meta( '_wc_cog_item_total_cost', true );
		if ( '' !== $total && null !== $total && (float) $total > 0 ) {
			return array( (int) round( self::cents( $total ) / $qty ), 'Cost of Goods (order)' );
		}
		foreach ( array( '_wc_cog_item_cost' => 'Cost of Goods (order)', '_alg_wc_cog_item_cost' => 'WPFactory COGS (order)' ) as $meta => $label ) {
			$v = $item->get_meta( $meta, true );
			if ( '' !== $v && null !== $v && (float) $v > 0 ) {
				return array( self::cents( $v ), $label );
			}
		}
		$product = $item->get_product();
		if ( $product ) {
			try {
				if ( method_exists( $product, 'get_cogs_value' ) ) {
					$v = (float) $product->get_cogs_value();
					if ( $v > 0 ) {
						return array( self::cents( $v ), 'WooCommerce COGS (current product cost)' );
					}
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fall through.
			}
			foreach ( array( '_wc_cog_cost', '_alg_wc_cog_cost', '_rra_unit_cost' ) as $meta ) {
				$v = $product->get_meta( $meta, true );
				if ( '' !== $v && null !== $v && (float) $v > 0 ) {
					return array( self::cents( $v ), 'Product cost (current)' );
				}
			}
		}
		return array( null, 'Missing' );
	}

	/**
	 * Adds an order's lines (and, for in-range orders, shipping and refunds).
	 *
	 * @param array    $data     Dataset (by reference).
	 * @param WC_Order $order    Order.
	 * @param bool     $in_range Whether the order counts in the report.
	 */
	public static function add_order( &$data, $order, $in_range ) {
		$oid   = (string) $order->get_id();
		$date  = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '';
		$cust  = self::customer_key( $order );
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$id = (string) $item->get_id();
			if ( isset( $data['lines'][ $id ] ) ) {
				$lines[ $id ] = true;
				if ( $in_range ) {
					$data['lines'][ $id ]['in_range'] = true;
				}
				continue;
			}
			$d                         = self::describe_item( $item );
			list( $cost, $src )        = self::unit_cost( $item );
			$data['lines'][ $id ]      = array(
				'id'            => $id,
				'order'         => $oid,
				'order_number'  => (string) $order->get_order_number(),
				'date'          => $date,
				'customer'      => $cust,
				'key'           => $d['key'],
				'sku'           => $d['sku'],
				'product'       => $d['product'],
				'variant'       => $d['variant'],
				'qty'           => (int) $item->get_quantity(),
				'net'           => self::cents( $item->get_total() ),
				'unit_cost'     => $cost,
				'cost_source'   => $src,
				'in_range'      => (bool) $in_range,
				'restocked_qty' => (int) $item->get_meta( '_restock_refunded_items', true ),
			);
			$data['line_order'][]      = $id;
			$lines[ $id ]              = true;
		}
		if ( ! $in_range ) {
			return;
		}
		$data['shipping'][ $oid ] = self::cents( $order->get_shipping_total() );

		foreach ( $order->get_refunds() as $refund ) {
			$rid       = (string) $refund->get_id();
			$rdate     = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : $date;
			$itemized  = 0;
			$base      = array(
				'order'        => $oid,
				'order_number' => (string) $order->get_order_number(),
				'date'         => $rdate,
				'reason'       => (string) $refund->get_reason(),
			);
			foreach ( $refund->get_items( 'line_item' ) as $ri ) {
				$orig      = (string) $ri->get_meta( '_refunded_item_id', true );
				$amount    = abs( self::cents( $ri->get_total() ) );
				$tax       = abs( self::cents( $ri->get_total_tax() ) );
				$itemized += $amount + $tax;
				if ( 0 === $amount ) {
					continue;
				}
				$data['refunds'][] = $base + array(
					'id'       => 'R' . $rid . '-I' . $orig,
					'line_ref' => isset( $lines[ $orig ] ) ? $orig : '',
					'amount'   => $amount,
					'qty'      => abs( (int) $ri->get_quantity() ),
				);
			}
			$ship_refund = 0;
			foreach ( $refund->get_items( 'shipping' ) as $si ) {
				$ship_refund += abs( self::cents( $si->get_total() ) );
				$itemized    += abs( self::cents( $si->get_total() ) ) + abs( self::cents( $si->get_total_tax() ) );
			}
			if ( $ship_refund > 0 ) {
				$data['refunds'][] = $base + array(
					'id'       => 'R' . $rid . '-S',
					'line_ref' => 'shipping',
					'amount'   => $ship_refund,
					'qty'      => 0,
				);
			}
			foreach ( $refund->get_items( 'fee' ) as $fi ) {
				$itemized += abs( self::cents( $fi->get_total() ) ) + abs( self::cents( $fi->get_total_tax() ) );
			}
			$leftover = abs( self::cents( $refund->get_amount() ) ) - $itemized;
			if ( $leftover > 0 ) {
				$data['refunds'][] = $base + array(
					'id'       => 'R' . $rid . '-A',
					'line_ref' => '',
					'amount'   => $leftover,
					'qty'      => 0,
				);
			}
		}
	}

	/**
	 * Adds a free (zero-total) order as replacement items and loads candidate original lines.
	 *
	 * @param array    $data  Dataset (by reference).
	 * @param WC_Order $order Order.
	 */
	public static function add_replacement_order( &$data, $order ) {
		$oid  = (string) $order->get_id();
		$date = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '';
		$cust = self::customer_key( $order );

		// Candidate lines: earlier orders of the same customer (also outside the report range).
		$history = array();
		if ( '' !== $cust && $order->get_date_created() ) {
			$args = array(
				'type'         => 'shop_order',
				'status'       => self::statuses(),
				'limit'        => self::MAX_CUSTOMER_ORD,
				'date_created' => gmdate( 'Y-m-d', $order->get_date_created()->getTimestamp() - self::LOOKBACK_DAYS * DAY_IN_SECONDS ) . '...' . $order->get_date_created()->date( 'Y-m-d' ),
				'exclude'      => array( $order->get_id() ),
			);
			if ( $order->get_customer_id() ) {
				$args['customer_id'] = $order->get_customer_id();
			} else {
				$args['billing_email'] = $order->get_billing_email();
			}
			$history = wc_get_orders( $args );
		}
		foreach ( $history as $h ) {
			if ( $h->get_currency() !== $data['currency'] || self::is_free_order( $h ) ) {
				continue;
			}
			self::add_order( $data, $h, false );
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$d                  = self::describe_item( $item );
			list( $cost, $src ) = self::unit_cost( $item );
			$link               = (string) $item->get_meta( '_rra_original_item_id', true );
			$rp                 = array(
				'id'           => (string) $item->get_id(),
				'order'        => $oid,
				'order_number' => (string) $order->get_order_number(),
				'date'         => $date,
				'customer'     => $cust,
				'key'          => $d['key'],
				'sku'          => $d['sku'],
				'product'      => $d['product'],
				'variant'      => $d['variant'],
				'qty'          => (int) $item->get_quantity(),
				'unit_cost'    => $cost,
				'cost_source'  => $src,
				'line_ref'     => '',
				'candidates'   => array(),
			);
			if ( '' !== $link ) {
				if ( ! isset( $data['lines'][ $link ] ) ) {
					$orig_order_id = function_exists( 'wc_get_order_id_by_order_item_id' ) ? wc_get_order_id_by_order_item_id( (int) $link ) : 0;
					$orig          = $orig_order_id ? wc_get_order( $orig_order_id ) : null;
					if ( $orig ) {
						self::add_order( $data, $orig, false );
					}
				}
				if ( isset( $data['lines'][ $link ] ) ) {
					$rp['line_ref'] = $link;
				}
			}
			foreach ( $data['line_order'] as $lid ) {
				$l = $data['lines'][ $lid ];
				if ( $l['order'] === $oid || ( '' !== $date && $l['date'] > $date ) ) {
					continue;
				}
				if ( ( '' !== $cust && $l['customer'] === $cust ) || $l['key'] === $d['key'] ) {
					$rp['candidates'][] = (string) $lid;
				}
			}
			$data['replacements'][] = $rp;
		}
	}
}
