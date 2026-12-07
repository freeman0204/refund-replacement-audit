<?php
/**
 * Fictional demo products and orders for trying the report on a test site.
 * Everything created is tracked by id and removed by RRA_Demo::delete().
 *
 * @package RefundReplacementAudit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Demo data.
 */
class RRA_Demo {

	const OPTION = 'rra_demo_ids';

	/**
	 * Whether demo data exists.
	 *
	 * @return bool
	 */
	public static function exists() {
		$ids = get_option( self::OPTION, array() );
		return ! empty( $ids['orders'] ) || ! empty( $ids['products'] );
	}

	/**
	 * Creates a hidden variable product with the given variations.
	 *
	 * @param string $name       Product name.
	 * @param array  $variations [ [ size, color, sku, price, cost ] ].
	 * @param array  $ids        Created ids (by reference).
	 * @return WC_Product_Variation[] Keyed by SKU.
	 */
	private static function product( $name, $variations, &$ids ) {
		$product = new WC_Product_Variable();
		$product->set_name( $name . ' (Audit demo)' );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$attrs = array();
		foreach ( array( 'Size' => 0, 'Color' => 1 ) as $label => $i ) {
			$a = new WC_Product_Attribute();
			$a->set_id( 0 );
			$a->set_name( $label );
			$a->set_options( array_values( array_unique( array_column( $variations, $i ) ) ) );
			$a->set_visible( true );
			$a->set_variation( true );
			$attrs[] = $a;
		}
		$product->set_attributes( $attrs );
		$product->update_meta_data( '_rra_demo', '1' );
		$product->save();
		$ids['products'][] = $product->get_id();

		$out = array();
		foreach ( $variations as $v ) {
			$var = new WC_Product_Variation();
			$var->set_parent_id( $product->get_id() );
			$var->set_attributes(
				array(
					'size'  => $v[0],
					'color' => $v[1],
				)
			);
			$var->set_sku( self::unique_sku( $v[2] ) );
			$var->set_regular_price( $v[3] );
			$var->set_manage_stock( true );
			$var->set_stock_quantity( 50 );
			$var->update_meta_data( '_rra_unit_cost', $v[4] );
			if ( method_exists( $var, 'set_cogs_value' ) ) {
				try {
					$var->set_cogs_value( (float) $v[4] );
				} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// COGS feature disabled; the _rra_unit_cost meta is used instead.
				}
			}
			$var->update_meta_data( '_rra_demo', '1' );
			$var->save();
			$out[ $v[2] ] = $var;
		}
		WC_Product_Variable::sync( $product->get_id() );
		return $out;
	}

	/**
	 * Avoids clashing with SKUs that already exist in the store.
	 *
	 * @param string $sku Wanted SKU.
	 * @return string
	 */
	private static function unique_sku( $sku ) {
		$candidate = 'DEMO-' . $sku;
		$n         = 2;
		while ( wc_get_product_id_by_sku( $candidate ) ) {
			$candidate = 'DEMO-' . $sku . '-' . $n++;
		}
		return $candidate;
	}

	/**
	 * Creates one completed order.
	 *
	 * @param string $email    Customer email.
	 * @param string $name     Customer first name.
	 * @param int    $days_ago Age in days.
	 * @param array  $lines    [ [ variation, qty, subtotal, total ] ].
	 * @param string $shipping Shipping amount.
	 * @param array  $ids      Created ids (by reference).
	 * @return array [ order, item ids in line order ]
	 */
	private static function order( $email, $name, $days_ago, $lines, $shipping, &$ids ) {
		$order = wc_create_order( array( 'customer_id' => 0 ) );
		$order->set_billing_first_name( $name );
		$order->set_billing_last_name( 'Demo' );
		$order->set_billing_email( $email );
		$order->set_currency( get_woocommerce_currency() );
		$items = array();
		foreach ( $lines as $l ) {
			$items[] = $order->add_product(
				$l[0],
				$l[1],
				array(
					'subtotal' => $l[2],
					'total'    => $l[3],
				)
			);
		}
		if ( (float) $shipping > 0 ) {
			$s = new WC_Order_Item_Shipping();
			$s->set_method_title( 'Flat rate' );
			$s->set_method_id( 'flat_rate' );
			$s->set_total( $shipping );
			$order->add_item( $s );
		}
		$order->set_date_created( time() - $days_ago * DAY_IN_SECONDS );
		$order->update_meta_data( '_rra_demo', '1' );
		$order->calculate_totals( false );
		$order->set_status( 'completed', 'Audit demo order.' );
		$order->save();
		$ids['orders'][] = $order->get_id();
		update_option( self::OPTION, $ids, false );
		return array( $order, $items );
	}

	/**
	 * Creates a refund.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $amount   Amount.
	 * @param array    $items    [ item_id => [ qty, total ] ].
	 * @param bool     $restock  Restock.
	 * @param string   $reason   Reason.
	 * @param int      $days_ago Age.
	 */
	private static function refund( $order, $amount, $items, $restock, $reason, $days_ago ) {
		$line_items = array();
		foreach ( $items as $id => $v ) {
			$line_items[ $id ] = array(
				'qty'          => $v[0],
				'refund_total' => $v[1],
				'refund_tax'   => array(),
			);
		}
		$refund = wc_create_refund(
			array(
				'amount'         => $amount,
				'reason'         => $reason,
				'order_id'       => $order->get_id(),
				'line_items'     => $line_items,
				'refund_payment' => false,
				'restock_items'  => $restock,
			)
		);
		if ( is_wp_error( $refund ) ) {
			throw new RuntimeException( esc_html( $refund->get_error_message() ) );
		}
		$refund->set_date_created( time() - $days_ago * DAY_IN_SECONDS );
		$refund->save();
	}

	/**
	 * Creates the full demo set.
	 *
	 * @return int Number of orders.
	 * @throws RuntimeException On failure.
	 */
	public static function create() {
		if ( self::exists() ) {
			throw new RuntimeException( 'Demo data already exists. Delete it first.' );
		}
		$ids = array(
			'orders'   => array(),
			'products' => array(),
		);
		update_option( self::OPTION, $ids, false );

		// Silence all WooCommerce emails while creating fictional orders.
		$mute = array();
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$hook   = 'woocommerce_email_enabled_' . $email->id;
			$mute[] = $hook;
			add_filter( $hook, '__return_false', 999 );
		}

		try {
			$tee   = self::product( 'Classic Tee', array( array( 'M', 'Black', 'TEE-CLS-BLK-M', '30', '11.50' ) ), $ids );
			$jeans = self::product( 'Straight Jeans', array( array( '32', 'Indigo', 'JNS-STR-IND-32', '80', '31' ) ), $ids );
			$snk   = self::product( 'Runner Sneaker', array( array( '42', 'White', 'SNK-RUN-WHT-42', '120', '48' ) ), $ids );
			$sock  = self::product( 'Crew Socks 3-pack', array( array( 'L', 'Grey', 'SCK-CRW-GRY-L', '12', '3.20' ) ), $ids );
			$hood  = self::product( 'Zip Hoodie', array( array( 'L', 'Olive', 'HOD-ZIP-OLV-L', '70', '26' ) ), $ids );
			$dress = self::product(
				'Wrap Dress',
				array(
					array( 'S', 'Red', 'DRS-WRP-RED-S', '95', '38' ),
					array( 'M', 'Red', 'DRS-WRP-RED-M', '95', '38' ),
				),
				$ids
			);
			$boot  = self::product( 'Chelsea Boot', array( array( '41', 'Brown', 'BOT-CHL-BRN-41', '150', '62' ) ), $ids );
			update_option( self::OPTION, $ids, false );

			// 1 + 4a: two SKUs, partial refund tied to the tee, item restocked.
			list( $o1, $i1 ) = self::order( 'olivia.demo@example.com', 'Olivia', 25, array( array( $tee['TEE-CLS-BLK-M'], 2, '60', '54' ), array( $jeans['JNS-STR-IND-32'], 1, '80', '80' ) ), '5', $ids );
			self::refund( $o1, '27', array( $i1[0] => array( 1, '27' ) ), true, 'Demo: one tee returned, back in stock', 18 );

			// 2: amount-only refund, no item attached.
			list( $o2 ) = self::order( 'marcus.demo@example.com', 'Marcus', 24, array( array( $snk['SNK-RUN-WHT-42'], 1, '120', '120' ), array( $sock['SCK-CRW-GRY-L'], 2, '24', '20' ) ), '7.50', $ids );
			self::refund( $o2, '15', array(), false, 'Demo: goodwill refund, amount only', 17 );

			// 3a: free replacement with an explicit link to the original item.
			list( , $i3 ) = self::order( 'priya.demo@example.com', 'Priya', 23, array( array( $hood['HOD-ZIP-OLV-L'], 1, '70', '63' ) ), '0', $ids );
			list( $r1 )   = self::order( 'priya.demo@example.com', 'Priya', 15, array( array( $hood['HOD-ZIP-OLV-L'], 1, '70', '0' ) ), '0', $ids );
			foreach ( $r1->get_items() as $item ) {
				$item->update_meta_data( '_rra_original_item_id', (string) $i3[0] );
				$item->save();
			}

			// 3b: free replacement without a link; same SKU bought by another customer too.
			self::order( 'hannah.demo@example.com', 'Hannah', 24, array( array( $dress['DRS-WRP-RED-S'], 1, '95', '95' ) ), '0', $ids );
			self::order( 'hannah.demo@example.com', 'Hannah', 21, array( array( $dress['DRS-WRP-RED-M'], 1, '95', '85.50' ) ), '0', $ids );
			self::order( 'leo.demo@example.com', 'Leo', 20, array( array( $dress['DRS-WRP-RED-M'], 1, '95', '95' ) ), '0', $ids );
			self::order( 'hannah.demo@example.com', 'Hannah', 12, array( array( $dress['DRS-WRP-RED-M'], 1, '95', '0' ) ), '0', $ids );

			// 4b: full refund, item returned but NOT restocked.
			list( $o7, $i7 ) = self::order( 'sam.demo@example.com', 'Sam', 22, array( array( $boot['BOT-CHL-BRN-41'], 1, '150', '135' ) ), '6', $ids );
			self::refund( $o7, '135', array( $i7[0] => array( 1, '135' ) ), false, 'Demo: returned damaged, not restocked', 14 );
		} finally {
			foreach ( $mute as $hook ) {
				remove_filter( $hook, '__return_false', 999 );
			}
			update_option( self::OPTION, $ids, false );
		}
		return count( $ids['orders'] );
	}

	/**
	 * Deletes everything created by create().
	 *
	 * @return int Number of objects deleted.
	 */
	public static function delete() {
		$ids = get_option( self::OPTION, array() );
		$n   = 0;
		foreach ( isset( $ids['orders'] ) ? $ids['orders'] : array() as $id ) {
			$order = wc_get_order( $id );
			if ( $order && '1' === (string) $order->get_meta( '_rra_demo', true ) ) {
				foreach ( $order->get_refunds() as $refund ) {
					$refund->delete( true );
				}
				$order->delete( true );
				++$n;
			}
		}
		foreach ( isset( $ids['products'] ) ? $ids['products'] : array() as $id ) {
			$product = wc_get_product( $id );
			if ( $product && '1' === (string) $product->get_meta( '_rra_demo', true ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child ) {
						$child->delete( true );
					}
				}
				$product->delete( true );
				++$n;
			}
		}
		delete_option( self::OPTION );
		return $n;
	}
}
