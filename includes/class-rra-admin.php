<?php
/**
 * Admin screen: WooCommerce → Refund Audit.
 *
 * @package RefundReplacementAudit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and actions.
 */
class RRA_Admin {

	const OPTION = 'rra_decisions';
	const CAP    = 'manage_woocommerce';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'decide', 'reset', 'export', 'demo_create', 'demo_delete' ) as $a ) {
			add_action( 'admin_post_rra_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Refund & Replacement Audit', 'refund-replacement-audit' ), __( 'Refund Audit', 'refund-replacement-audit' ), self::CAP, 'rra-audit', array( __CLASS__, 'render' ) );
	}

	/**
	 * Styles, only on our screen.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'rra-audit' ) ) {
			return;
		}
		wp_enqueue_style( 'rra-admin', plugins_url( 'assets/admin.css', RRA_FILE ), array(), RRA_VERSION );
	}

	// ---------- state helpers ----------

	/**
	 * Stored decisions.
	 *
	 * @return array
	 */
	public static function decisions() {
		return RRA_Calculator::normalize_decisions( get_option( self::OPTION, array() ) );
	}

	/**
	 * Date range from the request, defaulting to the last 90 days.
	 *
	 * @param array $src Source array.
	 * @return array [ from, to ]
	 */
	public static function range( $src ) {
		$valid = function ( $d ) {
			return is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && checkdate( (int) substr( $d, 5, 2 ), (int) substr( $d, 8, 2 ), (int) substr( $d, 0, 4 ) );
		};
		$to   = isset( $src['to'] ) ? sanitize_text_field( wp_unslash( $src['to'] ) ) : '';
		$from = isset( $src['from'] ) ? sanitize_text_field( wp_unslash( $src['from'] ) ) : '';
		if ( ! $valid( $to ) ) {
			$to = wp_date( 'Y-m-d' );
		}
		if ( ! $valid( $from ) ) {
			$from = wp_date( 'Y-m-d', strtotime( '-90 days' ) );
		}
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		return array( $from, $to );
	}

	/**
	 * Screen URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'rra-audit' ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Stores a one-time notice for the current user.
	 *
	 * @param string $type success|error.
	 * @param string $msg  Message.
	 */
	public static function notice( $type, $msg ) {
		set_transient( 'rra_notice_' . get_current_user_id(), array( $type, $msg ), 120 );
	}

	/**
	 * Common guard for admin-post actions.
	 *
	 * @param string $action Action name.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'refund-replacement-audit' ), 403 );
		}
		check_admin_referer( 'rra_' . $action );
	}

	/**
	 * Redirects back to the screen.
	 *
	 * @param array $args Args.
	 */
	private static function back( $args ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Parses a money input like "12.50" into cents, or null.
	 *
	 * @param string $s Input.
	 * @return int|null
	 */
	public static function parse_money( $s ) {
		$s = trim( str_replace( ',', '.', (string) $s ) );
		if ( ! preg_match( '/^\d{1,9}(\.\d{1,2})?$/', $s ) ) {
			return null;
		}
		$p = explode( '.', $s );
		return (int) $p[0] * 100 + (int) str_pad( isset( $p[1] ) ? $p[1] : '0', 2, '0' );
	}

	// ---------- actions ----------

	/**
	 * Saves or clears one review decision.
	 */
	public static function action_decide() {
		self::guard( 'decide' );
		list( $from, $to ) = self::range( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$kind   = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$id     = isset( $_POST['record'] ) ? sanitize_text_field( wp_unslash( $_POST['record'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$undo   = ! empty( $_POST['undo'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$target = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$args   = array(
			'tab'  => 'review',
			'from' => $from,
			'to'   => $to,
		);
		try {
			$restock = 0;
			if ( $undo ) {
				$target = null;
			} elseif ( 'cost' === $kind ) {
				$cost = self::parse_money( isset( $_POST['cost'] ) ? sanitize_text_field( wp_unslash( $_POST['cost'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				if ( null === $cost ) {
					throw new InvalidArgumentException( __( 'Enter the unit cost as a number with up to 2 decimals, for example 12.50.', 'refund-replacement-audit' ) );
				}
				$target = $cost;
			} elseif ( '' === $target ) {
				throw new InvalidArgumentException( __( 'Choose an option first.', 'refund-replacement-audit' ) );
			} elseif ( 'refund' === $kind && isset( $_POST['restock'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$restock = absint( $_POST['restock'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			$data      = RRA_Collector::collect( $from, $to );
			$decisions = RRA_Calculator::apply_decision( $data, self::decisions(), $kind, $id, $target, $restock );
			update_option( self::OPTION, $decisions, false );
			self::notice( 'success', $undo ? __( 'Decision removed. The report was recalculated.', 'refund-replacement-audit' ) : __( 'Saved. The report was recalculated.', 'refund-replacement-audit' ) );
		} catch ( InvalidArgumentException $e ) {
			self::notice( 'error', $e->getMessage() );
		}
		self::back( $args );
	}

	/**
	 * Clears all decisions.
	 */
	public static function action_reset() {
		self::guard( 'reset' );
		delete_option( self::OPTION );
		self::notice( 'success', __( 'All review decisions were cleared.', 'refund-replacement-audit' ) );
		list( $from, $to ) = self::range( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::back(
			array(
				'tab'  => 'review',
				'from' => $from,
				'to'   => $to,
			)
		);
	}

	/**
	 * Streams the CSV report.
	 */
	public static function action_export() {
		self::guard( 'export' );
		list( $from, $to ) = self::range( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$data   = RRA_Collector::collect( $from, $to );
		$report = RRA_Calculator::report( $data, self::decisions() );
		$csv    = RRA_Calculator::csv( RRA_Calculator::export_rows( $report, 'Orders created ' . $from . ' to ' . $to ) );
		$name   = 'refund-audit-' . $from . '-to-' . $to . ( $report['preliminary'] ? '-PRELIMINARY' : '-final' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo "\xEF\xBB\xBF" . $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells encoded by RRA_Calculator::csv_cell().
		exit;
	}

	/**
	 * Creates demo products and orders.
	 */
	public static function action_demo_create() {
		self::guard( 'demo_create' );
		try {
			$n = RRA_Demo::create();
			self::notice( 'success', sprintf( /* translators: %d: number of orders */ __( 'Demo data created: %d fictional orders. Nothing was emailed.', 'refund-replacement-audit' ), $n ) );
		} catch ( Throwable $e ) {
			self::notice( 'error', __( 'Could not create demo data: ', 'refund-replacement-audit' ) . $e->getMessage() );
		}
		self::back( array( 'tab' => 'summary' ) );
	}

	/**
	 * Deletes demo products and orders.
	 */
	public static function action_demo_delete() {
		self::guard( 'demo_delete' );
		$n = RRA_Demo::delete();
		self::notice( 'success', sprintf( /* translators: %d: number of items */ __( 'Demo data deleted (%d orders and products).', 'refund-replacement-audit' ), $n ) );
		self::back( array( 'tab' => 'demo' ) );
	}

	// ---------- rendering ----------

	/**
	 * Hidden fields shared by forms.
	 *
	 * @param string $action Action.
	 * @param string $from   From.
	 * @param string $to     To.
	 */
	private static function form_fields( $action, $from, $to ) {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'rra_' . $action ) . '">';
		echo '<input type="hidden" name="from" value="' . esc_attr( $from ) . '">';
		echo '<input type="hidden" name="to" value="' . esc_attr( $to ) . '">';
		wp_nonce_field( 'rra_' . $action );
	}

	/**
	 * Money with currency.
	 *
	 * @param int    $c   Cents.
	 * @param string $cur Currency.
	 * @return string
	 */
	private static function m( $c, $cur ) {
		return $cur . ' ' . RRA_Calculator::money( $c );
	}

	/**
	 * Numeric table cell.
	 *
	 * @param int $c Cents.
	 */
	private static function td( $c ) {
		echo '<td class="num' . ( $c < 0 ? ' neg' : '' ) . '">' . esc_html( RRA_Calculator::money( $c ) ) . '</td>';
	}

	/**
	 * Page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		list( $from, $to ) = self::range( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$tab               = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'summary'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'summary', 'review', 'demo' ), true ) ) {
			$tab = 'summary';
		}
		$data      = RRA_Collector::collect( $from, $to );
		$decisions = self::decisions();
		$report    = RRA_Calculator::report( $data, $decisions );
		$items     = RRA_Calculator::review_items( $data, $decisions );
		$open      = 0;
		foreach ( $items as $it ) {
			if ( null === $it['decision'] ) {
				++$open;
			}
		}
		$cur = $report['currency'];

		echo '<div class="wrap rra">';
		echo '<h1>' . esc_html__( 'Refund & Replacement Audit', 'refund-replacement-audit' ) . '</h1>';
		echo '<p class="rra-sub">' . esc_html__( 'Margin per variation after partial refunds, free replacements and returns. Read-only: your orders are never changed.', 'refund-replacement-audit' ) . '</p>';

		$notice = get_transient( 'rra_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'rra_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( 'error' === $notice[0] ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}

		// Toolbar.
		echo '<div class="rra-toolbar">';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="rra-range">';
		echo '<input type="hidden" name="page" value="rra-audit"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		echo '<label>' . esc_html__( 'Orders from', 'refund-replacement-audit' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '"></label> ';
		echo '<label>' . esc_html__( 'to', 'refund-replacement-audit' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '"></label> ';
		submit_button( __( 'Apply', 'refund-replacement-audit' ), 'secondary', '', false );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'export', $from, $to );
		submit_button( $report['preliminary'] ? __( 'Download CSV (preliminary)', 'refund-replacement-audit' ) : __( 'Download final CSV', 'refund-replacement-audit' ), 'primary', '', false );
		echo '</form>';
		echo '</div>';

		// Status.
		if ( $report['preliminary'] ) {
			echo '<div class="rra-status pre"><strong>' . esc_html__( 'Preliminary report.', 'refund-replacement-audit' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: count, 2: refunds amount, 3: replacement cost, 4: missing cost count */
					__( '%1$d item(s) need review: %2$s in refunds and %3$s in replacement cost are held outside the SKU rows, %4$d item(s) have no cost.', 'refund-replacement-audit' ),
					$report['pending_count'],
					self::m( $report['unallocated_refunds'], $cur ),
					self::m( $report['unconfirmed_replacement_cost'], $cur ),
					$report['pending']['costs']
				)
			);
			echo '</div>';
		} elseif ( $data['orders'] ) {
			echo '<div class="rra-status final"><strong>' . esc_html__( 'All items reviewed.', 'refund-replacement-audit' ) . '</strong> ' . esc_html__( 'Every refund and replacement in this range is allocated exactly once.', 'refund-replacement-audit' ) . '</div>';
		}
		$meta = sprintf(
			/* translators: 1: orders, 2: from, 3: to */
			__( '%1$d orders created %2$s – %3$s.', 'refund-replacement-audit' ),
			$data['orders'],
			$from,
			$to
		);
		if ( $data['skipped']['other_currency'] ) {
			/* translators: 1: count, 2: currency */
			$meta .= ' ' . sprintf( __( '%1$d order(s) in other currencies skipped (report uses %2$s).', 'refund-replacement-audit' ), $data['skipped']['other_currency'], $cur );
		}
		if ( $data['skipped']['capped'] ) {
			/* translators: %d: max orders */
			$meta .= ' ' . sprintf( __( 'Only the first %d orders were read — narrow the date range.', 'refund-replacement-audit' ), RRA_Collector::MAX_ORDERS );
		}
		echo '<p class="rra-meta">' . esc_html( $meta ) . '</p>';

		// KPIs.
		$kpis = array(
			array( __( 'Revenue after discounts', 'refund-replacement-audit' ), $report['totals']['net_revenue'], '' ),
			array( __( 'Refunds on SKUs', 'refund-replacement-audit' ), $report['totals']['refunds'], '' ),
			array( __( 'Replacement cost', 'refund-replacement-audit' ), $report['totals']['replacement_cogs'] + $report['unattributed_replacement_cost'], '' ),
			array( __( 'Est. product margin', 'refund-replacement-audit' ), $report['product_margin_booked'], '' ),
			array( __( 'Pending review', 'refund-replacement-audit' ), $report['unallocated_refunds'] + $report['unconfirmed_replacement_cost'], $report['preliminary'] ? 'pending' : '' ),
			array( __( 'Net shipping (separate)', 'refund-replacement-audit' ), $report['shipping']['net'], '' ),
		);
		echo '<div class="rra-kpis">';
		foreach ( $kpis as $k ) {
			echo '<div class="rra-kpi ' . esc_attr( $k[2] ) . '"><div class="label">' . esc_html( $k[0] ) . '</div><div class="value">' . esc_html( self::m( $k[1], $cur ) ) . '</div></div>';
		}
		echo '</div>';

		// Tabs.
		$tabs = array(
			'summary' => __( 'SKU Summary', 'refund-replacement-audit' ),
			'review'  => __( 'Needs Review', 'refund-replacement-audit' ),
			'demo'    => __( 'Demo data', 'refund-replacement-audit' ),
		);
		echo '<nav class="nav-tab-wrapper rra-tabs">';
		foreach ( $tabs as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url(
				self::url(
					array(
						'tab'  => $k,
						'from' => $from,
						'to'   => $to,
					)
				)
			) . '">' . esc_html( $label );
			if ( 'review' === $k ) {
				echo ' <span class="rra-badge' . ( $open ? '' : ' zero' ) . '">' . esc_html( (string) $open ) . '</span>';
			}
			echo '</a>';
		}
		echo '</nav>';

		if ( 'summary' === $tab ) {
			self::render_summary( $report, $data );
		} elseif ( 'review' === $tab ) {
			self::render_review( $data, $decisions, $items, $report, $from, $to );
		} else {
			self::render_demo();
		}
		echo '<p class="rra-foot">' . esc_html__( 'Estimated contribution margin per variation, not accounting profit. Integer-cent arithmetic, store currency only, amounts excluding tax, shipping reported separately.', 'refund-replacement-audit' ) . '</p>';
		echo '</div>';
	}

	/**
	 * SKU Summary tab.
	 *
	 * @param array $r    Report.
	 * @param array $data Dataset.
	 */
	private static function render_summary( $r, $data ) {
		if ( ! $data['orders'] ) {
			echo '<div class="rra-empty"><p>' . esc_html__( 'No orders in this date range. Change the range, or create fictional demo orders on the Demo data tab to see how the report works.', 'refund-replacement-audit' ) . '</p></div>';
			return;
		}
		$cols = array( 'SKU', 'Variation', 'Units sold', 'Revenue after discounts', 'Refunds', 'COGS of sales', 'Restored COGS', 'Replacement COGS', 'Est. margin' );
		echo '<div class="rra-table-wrap"><table class="widefat rra-table"><thead><tr>';
		foreach ( $cols as $i => $c ) {
			echo '<th' . ( $i > 1 ? ' class="num"' : '' ) . '>' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $r['rows'] as $row ) {
			echo '<tr><td>' . esc_html( $row['sku'] ) . '</td><td>' . esc_html( $row['product'] );
			if ( '' !== $row['variant'] ) {
				echo '<div class="rra-variant">' . esc_html( $row['variant'] ) . '</div>';
			}
			if ( $row['missing_cost'] ) {
				echo '<div class="rra-warn">' . esc_html__( 'Cost missing for some items', 'refund-replacement-audit' ) . '</div>';
			}
			echo '</td><td class="num">' . esc_html( (string) $row['units_sold'] ) . '</td>';
			self::td( $row['net_revenue'] );
			self::td( $row['refunds'] );
			self::td( $row['original_cogs'] );
			self::td( $row['recovered_cogs'] );
			self::td( $row['replacement_cogs'] );
			self::td( $row['margin'] );
			echo '</tr>';
		}
		$t = $r['totals'];
		echo '<tr class="total"><td>' . esc_html__( 'All SKUs', 'refund-replacement-audit' ) . '</td><td></td><td class="num">' . esc_html( (string) $t['units_sold'] ) . '</td>';
		self::td( $t['net_revenue'] );
		self::td( $t['refunds'] );
		self::td( $t['original_cogs'] );
		self::td( $t['recovered_cogs'] );
		self::td( $t['replacement_cogs'] );
		self::td( $t['margin'] );
		echo '</tr>';
		if ( $r['unattributed_replacement_cost'] ) {
			echo '<tr class="subtle"><td>' . esc_html__( 'Unattributed free orders', 'refund-replacement-audit' ) . '</td><td>' . esc_html__( 'Confirmed, not tied to an original sale', 'refund-replacement-audit' ) . '</td><td></td><td></td><td></td><td></td><td></td>';
			self::td( $r['unattributed_replacement_cost'] );
			self::td( -$r['unattributed_replacement_cost'] );
			echo '</tr><tr class="total"><td>' . esc_html__( 'Product margin booked', 'refund-replacement-audit' ) . '</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td>';
			self::td( $r['product_margin_booked'] );
			echo '</tr>';
		}
		if ( $r['unallocated_refunds'] ) {
			echo '<tr class="pending"><td>' . esc_html__( 'Unallocated refunds', 'refund-replacement-audit' ) . '</td><td>' . esc_html__( 'Pending review — not in any SKU', 'refund-replacement-audit' ) . '</td><td></td><td></td>';
			self::td( $r['unallocated_refunds'] );
			echo '<td></td><td></td><td></td><td></td></tr>';
		}
		if ( $r['unconfirmed_replacement_cost'] ) {
			echo '<tr class="pending"><td>' . esc_html__( 'Unconfirmed replacements', 'refund-replacement-audit' ) . '</td><td>' . esc_html__( 'Pending review — not in any SKU', 'refund-replacement-audit' ) . '</td><td></td><td></td><td></td><td></td><td></td>';
			self::td( $r['unconfirmed_replacement_cost'] );
			echo '<td></td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="rra-note">' . esc_html__( 'Est. margin = revenue after discounts − refunds − COGS of sales + restored COGS − replacement COGS. Cost is restored only for units WooCommerce restocked when refunding (the "Restock refunded items" box) or that you mark as returned to sellable stock. Free orders (all product lines at 0) are treated as replacements; their cost is booked to the original item once linked.', 'refund-replacement-audit' ) . '</p>';

		echo '<h2>' . esc_html__( 'Shipping (reported separately)', 'refund-replacement-audit' ) . '</h2>';
		echo '<table class="widefat rra-table rra-small"><thead><tr><th class="num">' . esc_html__( 'Shipping charged', 'refund-replacement-audit' ) . '</th><th class="num">' . esc_html__( 'Shipping refunded', 'refund-replacement-audit' ) . '</th><th class="num">' . esc_html__( 'Net shipping', 'refund-replacement-audit' ) . '</th></tr></thead><tbody><tr>';
		self::td( $r['shipping']['charged'] );
		self::td( $r['shipping']['refunded'] );
		self::td( $r['shipping']['net'] );
		echo '</tr></tbody></table>';

		foreach ( $r['warnings'] as $w ) {
			echo '<p class="rra-warn">' . esc_html( $w ) . '</p>';
		}
		echo '<details class="rra-log"><summary>' . esc_html( sprintf( /* translators: %d: count */ __( 'Allocation log (%d entries)', 'refund-replacement-audit' ), count( $r['log'] ) ) ) . '</summary><div>';
		foreach ( $r['log'] as $l ) {
			echo '<div>' . esc_html( $l[0] . ' ' . $l[1] . ' → ' . $l[2] . ' · ' . $l[3] . ' · ' . RRA_Calculator::money( $l[4] ) ) . '</div>';
		}
		echo '</div></details>';
	}

	/**
	 * Human label of an order line.
	 *
	 * @param array $l Line.
	 * @return string
	 */
	private static function line_label( $l ) {
		return $l['sku'] . ' · ' . $l['product'] . ( '' !== $l['variant'] ? ' (' . $l['variant'] . ')' : '' ) . ' · ' . sprintf( 'order #%s, %s', $l['order_number'], $l['date'] );
	}

	/**
	 * Link to an order edit screen.
	 *
	 * @param string $order_id Order id.
	 * @param string $number   Order number.
	 * @return string HTML.
	 */
	private static function order_link( $order_id, $number ) {
		$order = wc_get_order( (int) $order_id );
		$url   = $order ? $order->get_edit_order_url() : '';
		return $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">#' . esc_html( $number ) . '</a>' : '#' . esc_html( $number );
	}

	/**
	 * Needs Review tab.
	 *
	 * @param array  $data      Dataset.
	 * @param array  $decisions Decisions.
	 * @param array  $items     Items.
	 * @param array  $report    Report.
	 * @param string $from      From.
	 * @param string $to        To.
	 */
	private static function render_review( $data, $decisions, $items, $report, $from, $to ) {
		$cur = $data['currency'];
		if ( ! $items ) {
			echo '<div class="rra-empty"><p>' . esc_html__( 'Nothing needs review in this date range.', 'refund-replacement-audit' ) . '</p></div>';
			return;
		}
		echo '<p class="rra-note">' . esc_html__( 'Each decision is saved in this plugin\'s settings only — orders are not modified. The report recalculates after every decision.', 'refund-replacement-audit' ) . '</p>';
		$state = RRA_Calculator::line_state( $data, $decisions );
		echo '<div class="rra-cards">';
		foreach ( $items as $it ) {
			$rec  = $it['record'];
			$done = null !== $it['decision'];
			echo '<div class="rra-card ' . ( $done ? 'done' : 'open' ) . '" id="' . esc_attr( 'rra-' . $it['kind'] . '-' . $rec['id'] ) . '">';

			if ( 'refund' === $it['kind'] ) {
				echo '<div class="rra-card-head"><h3>' . esc_html( sprintf( 'Refund %s · %s', $rec['id'], self::m( $rec['amount'], $cur ) ) ) . '</h3><span class="rra-tag">' . esc_html( $done ? 'Resolved' : 'Amount without an item' ) . '</span></div>';
				echo '<p class="rra-meta">' . wp_kses_post( sprintf( 'Order %s · refunded %s', self::order_link( $rec['order'], $rec['order_number'] ), esc_html( $rec['date'] ) ) ) . ( '' !== $rec['reason'] ? ' · ' . esc_html__( 'Reason:', 'refund-replacement-audit' ) . ' ' . esc_html( $rec['reason'] ) : '' ) . '</p>';
				if ( $done ) {
					$t = $it['decision']['target'];
					$label = 'shipping' === $t ? __( 'shipping refund', 'refund-replacement-audit' ) : ( isset( $data['lines'][ $t ] ) ? self::line_label( $data['lines'][ $t ] ) : $t );
					if ( ! empty( $it['decision']['restock'] ) ) {
						$label .= ' · ' . sprintf( /* translators: %d: units */ __( '%d unit(s) back in sellable stock', 'refund-replacement-audit' ), $it['decision']['restock'] );
					}
					self::resolved( $it['kind'], $rec['id'], __( 'Booked to:', 'refund-replacement-audit' ) . ' ' . $label, $from, $to );
				} else {
					echo '<p class="rra-why">' . esc_html__( 'This refund has no item attached in WooCommerce, so it is not spread across SKUs automatically. Choose the item it belongs to, or book it as a shipping refund.', 'refund-replacement-audit' ) . '</p>';
					self::form_open( $rec['id'], 'refund', $from, $to );
					foreach ( $it['options'] as $o ) {
						if ( 'shipping' === $o ) {
							$charged = isset( $data['shipping'][ $rec['order'] ] ) ? $data['shipping'][ $rec['order'] ] : 0;
							self::option( 'shipping', __( 'Shipping refund (not part of any SKU)', 'refund-replacement-audit' ), sprintf( 'Shipping charged %s', RRA_Calculator::money( $charged ) ) );
						} else {
							$l = $data['lines'][ $o ];
							self::option( $o, self::line_label( $l ), sprintf( 'Revenue after discounts %s, still refundable %s, qty %d', RRA_Calculator::money( $l['net'] ), RRA_Calculator::money( $l['net'] - ( isset( $state['amount'][ $o ] ) ? $state['amount'][ $o ] : 0 ) ), $l['qty'] ) );
						}
					}
					echo '<p class="rra-restock"><label>' . esc_html__( 'Units returned to sellable stock (only if the item really went back on sale):', 'refund-replacement-audit' ) . ' <input type="number" name="restock" min="0" step="1" value="0" class="small-text"></label></p>';
					self::form_close( __( 'Apply', 'refund-replacement-audit' ), 'refund' );
				}
			} elseif ( 'replacement' === $it['kind'] ) {
				$cost = RRA_Calculator::unit_cost( $rec, $decisions );
				echo '<div class="rra-card-head"><h3>' . esc_html( sprintf( 'Free order item · %s × %d', $rec['sku'], $rec['qty'] ) . ( null !== $cost ? ' · cost ' . self::m( $cost * $rec['qty'], $cur ) : '' ) ) . '</h3><span class="rra-tag">' . esc_html( $done ? 'Resolved' : 'Original item not linked' ) . '</span></div>';
				echo '<p class="rra-meta">' . wp_kses_post( sprintf( 'Free order %s · %s · %s', self::order_link( $rec['order'], $rec['order_number'] ), esc_html( $rec['date'] ), esc_html( $rec['product'] . ( '' !== $rec['variant'] ? ' (' . $rec['variant'] . ')' : '' ) ) ) ) . '</p>';
				if ( $done ) {
					$t = $it['decision'];
					self::resolved( 'replacement', $rec['id'], __( 'Cost booked to:', 'refund-replacement-audit' ) . ' ' . ( 'unattributed' === $t ? __( 'unattributed free orders (not tied to a sale)', 'refund-replacement-audit' ) : ( isset( $data['lines'][ $t ] ) ? self::line_label( $data['lines'][ $t ] ) : $t ) ), $from, $to );
				} else {
					echo '<p class="rra-why">' . esc_html__( 'All product lines in this order cost the customer 0, so it looks like a free replacement. There is no link to the original item. A matching SKU alone is not proof — confirm which sale it replaces.', 'refund-replacement-audit' ) . '</p>';
					self::form_open( $rec['id'], 'replacement', $from, $to );
					foreach ( $it['candidates'] as $c ) {
						self::option( $c[0], self::line_label( $data['lines'][ $c[0] ] ), $c[1], $c[2] >= 4 );
					}
					if ( ! $it['candidates'] ) {
						echo '<p class="rra-meta">' . esc_html__( 'No earlier orders from this customer or with this SKU were found.', 'refund-replacement-audit' ) . '</p>';
					}
					self::option( 'unattributed', __( 'Not a replacement of a recorded sale (gift, promo) — book as unattributed cost', 'refund-replacement-audit' ), '' );
					self::form_close( __( 'Confirm', 'refund-replacement-audit' ), 'replacement' );
				}
			} else {
				echo '<div class="rra-card-head"><h3>' . esc_html( sprintf( 'No cost recorded · %s', $rec['sku'] ) ) . '</h3><span class="rra-tag">' . esc_html( $done ? 'Resolved' : 'Missing cost' ) . '</span></div>';
				echo '<p class="rra-meta">' . wp_kses_post( sprintf( 'Order %s · %s · %s × %d', self::order_link( $rec['order'], $rec['order_number'] ), esc_html( $rec['date'] ), esc_html( $rec['product'] . ( '' !== $rec['variant'] ? ' (' . $rec['variant'] . ')' : '' ) ), (int) $rec['qty'] ) ) . '</p>';
				if ( $done ) {
					self::resolved( 'cost', $rec['id'], __( 'Unit cost entered:', 'refund-replacement-audit' ) . ' ' . self::m( $it['decision'], $cur ), $from, $to );
				} else {
					echo '<p class="rra-why">' . esc_html__( 'Neither WooCommerce Cost of Goods nor a supported cost plugin has a cost for this item, so its margin would be overstated. Enter the unit cost it had at the time of sale.', 'refund-replacement-audit' ) . '</p>';
					self::form_open( $rec['id'], 'cost', $from, $to );
					echo '<p><label>' . esc_html__( 'Unit cost', 'refund-replacement-audit' ) . ' (' . esc_html( $cur ) . ') <input type="text" name="cost" inputmode="decimal" placeholder="0.00" class="small-text" required></label></p>';
					self::form_close( __( 'Save cost', 'refund-replacement-audit' ), 'cost' );
				}
			}
			echo '</div>';
		}
		echo '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rra-reset">';
		self::form_fields( 'reset', $from, $to );
		submit_button( __( 'Clear all decisions', 'refund-replacement-audit' ), 'link-delete', '', false );
		echo '</form>';
	}

	/**
	 * Opens a decision form.
	 *
	 * @param string $id   Record.
	 * @param string $kind Kind.
	 * @param string $from From.
	 * @param string $to   To.
	 */
	private static function form_open( $id, $kind, $from, $to ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'decide', $from, $to );
		echo '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="record" value="' . esc_attr( $id ) . '">';
		if ( 'cost' !== $kind ) {
			echo '<fieldset class="rra-options">';
		}
	}

	/**
	 * Closes a decision form.
	 *
	 * @param string $label Button label.
	 * @param string $kind  Kind.
	 */
	private static function form_close( $label, $kind ) {
		if ( 'cost' !== $kind ) {
			echo '</fieldset>';
		}
		submit_button( $label, 'primary small', '', false );
		echo '</form>';
	}

	/**
	 * Radio option.
	 *
	 * @param string $value  Value.
	 * @param string $label  Label.
	 * @param string $reason Hint.
	 * @param bool   $weak   Weak evidence.
	 */
	private static function option( $value, $label, $reason, $weak = false ) {
		echo '<label class="rra-option' . ( $weak ? ' weak' : '' ) . '"><input type="radio" name="target" value="' . esc_attr( $value ) . '" required> <span>' . esc_html( $label );
		if ( '' !== $reason ) {
			echo '<span class="rra-reason">' . esc_html( $reason ) . '</span>';
		}
		echo '</span></label>';
	}

	/**
	 * Resolved state with Undo.
	 *
	 * @param string $kind Kind.
	 * @param string $id   Record.
	 * @param string $text Text.
	 * @param string $from From.
	 * @param string $to   To.
	 */
	private static function resolved( $kind, $id, $text, $from, $to ) {
		echo '<p class="rra-resolved">' . esc_html( $text ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'decide', $from, $to );
		echo '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="record" value="' . esc_attr( $id ) . '"><input type="hidden" name="undo" value="1">';
		submit_button( __( 'Undo', 'refund-replacement-audit' ), 'secondary small', '', false );
		echo '</form>';
	}

	/**
	 * Demo tab.
	 */
	private static function render_demo() {
		$has = RRA_Demo::exists();
		echo '<div class="rra-card"><h3>' . esc_html__( 'Fictional demo data', 'refund-replacement-audit' ) . '</h3>';
		echo '<p>' . esc_html__( 'Creates 7 demo products (marked "Audit demo", hidden from the shop) and 9 fictional orders dated within the last 30 days. They cover a partial refund on a two-item order, an amount-only refund, free replacement orders with and without a link to the original item, and returns with and without restock. No emails are sent and no payments are made.', 'refund-replacement-audit' ) . '</p>';
		echo '<p>' . esc_html__( 'Use it on a test or staging site. Delete removes exactly what was created.', 'refund-replacement-audit' ) . '</p>';
		echo '<div class="rra-demo-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rra_demo_create">';
		wp_nonce_field( 'rra_demo_create' );
		submit_button( __( 'Create demo orders', 'refund-replacement-audit' ), 'primary', '', false, $has ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rra_demo_delete">';
		wp_nonce_field( 'rra_demo_delete' );
		submit_button( __( 'Delete demo data', 'refund-replacement-audit' ), 'secondary', '', false, $has ? array() : array( 'disabled' => 'disabled' ) );
		echo '</form></div></div>';
	}
}
