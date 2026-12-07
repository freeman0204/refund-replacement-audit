<?php
/**
 * Runs without WordPress: php tests/test-plugin.php
 * Stubs the small part of the WooCommerce API the collector uses, builds the
 * four demo scenarios as fake orders and checks collector + calculator together.
 */

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );

// ---------- minimal WP / WC stubs ----------
function apply_filters( $tag, $v ) { return $v; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) ) ); } // same as WP
function get_woocommerce_currency() { return 'USD'; }

class StubDate {
	private $ts;
	function __construct( $ts ) { $this->ts = $ts; }
	function date( $f ) { return gmdate( $f, $this->ts ); }
	function getTimestamp() { return $this->ts; }
}
class StubMeta {
	protected $meta = array();
	function get_meta( $k, $single = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	function set_meta( $k, $v ) { $this->meta[ $k ] = $v; return $this; }
}
class StubProduct extends StubMeta {
	public $id, $sku, $name, $parent, $attrs;
	function __construct( $id, $sku, $name, $parent = 0, $attrs = '', $cost = null ) {
		$this->id = $id; $this->sku = $sku; $this->name = $name; $this->parent = $parent; $this->attrs = $attrs;
		if ( null !== $cost ) { $this->meta['_rra_unit_cost'] = $cost; }
	}
	function get_sku() { return $this->sku; }
	function get_name() { return $this->name; }
	function get_parent_id() { return $this->parent; }
	function is_type( $t ) { return 'variation' === $t && $this->parent > 0; }
}
$GLOBALS['products'] = array();
function wc_get_product( $id ) { return isset( $GLOBALS['products'][ $id ] ) ? $GLOBALS['products'][ $id ] : false; }
function wc_get_formatted_variation( $p ) { return $p->attrs; }

class StubItem extends StubMeta {
	public $id, $product, $qty, $subtotal, $total, $tax = 0, $name;
	function __construct( $id, $product, $qty, $subtotal, $total ) {
		$this->id = $id; $this->product = $product; $this->qty = $qty; $this->subtotal = $subtotal; $this->total = $total;
		$this->name = $product ? $product->name : 'Deleted';
	}
	function get_id() { return $this->id; }
	function get_product() { return $this->product; }
	function get_product_id() { return $this->product ? ( $this->product->parent ?: $this->product->id ) : 0; }
	function get_variation_id() { return $this->product && $this->product->parent ? $this->product->id : 0; }
	function get_name() { return $this->name; }
	function get_quantity() { return $this->qty; }
	function get_total() { return $this->total; }
	function get_total_tax() { return $this->tax; }
	function get_formatted_meta_data() { return array(); }
}
class StubShip extends StubItem {
	function __construct( $total ) { parent::__construct( 0, null, 1, $total, $total ); }
}
class StubRefund {
	public $id, $amount, $items = array(), $ship = array(), $date, $reason;
	function __construct( $id, $amount, $date, $reason = '' ) { $this->id = $id; $this->amount = $amount; $this->date = $date; $this->reason = $reason; }
	function get_id() { return $this->id; }
	function get_amount() { return $this->amount; }
	function get_reason() { return $this->reason; }
	function get_date_created() { return new StubDate( $this->date ); }
	function get_items( $type = 'line_item' ) { return 'line_item' === $type ? $this->items : ( 'shipping' === $type ? $this->ship : array() ); }
}
class StubOrder extends StubMeta {
	public $id, $email, $date, $items = array(), $shipping = 0, $refunds = array(), $currency = 'USD', $status = 'wc-completed';
	function __construct( $id, $email, $date ) { $this->id = $id; $this->email = $email; $this->date = $date; }
	function get_id() { return $this->id; }
	function get_order_number() { return (string) $this->id; }
	function get_currency() { return $this->currency; }
	function get_customer_id() { return 0; }
	function get_billing_email() { return $this->email; }
	function get_date_created() { return new StubDate( $this->date ); }
	function get_items( $type = 'line_item' ) { return 'line_item' === $type ? $this->items : array(); }
	function get_shipping_total() { return $this->shipping; }
	function get_refunds() { return $this->refunds; }
	function get_edit_order_url() { return ''; }
}
$GLOBALS['orders'] = array();
function wc_get_order( $id ) { return isset( $GLOBALS['orders'][ $id ] ) ? $GLOBALS['orders'][ $id ] : false; }
function wc_get_order_id_by_order_item_id( $item ) {
	foreach ( $GLOBALS['orders'] as $o ) { foreach ( $o->items as $i ) { if ( $i->id === $item ) { return $o->id; } } }
	return 0;
}
function wc_get_orders( $a ) {
	list( $from, $to ) = explode( '...', $a['date_created'] );
	$out = array();
	foreach ( $GLOBALS['orders'] as $o ) {
		$d = gmdate( 'Y-m-d', $o->date );
		if ( $d < $from || $d > $to || ! in_array( $o->status, $a['status'], true ) ) { continue; }
		if ( isset( $a['billing_email'] ) && $o->email !== $a['billing_email'] ) { continue; }
		if ( isset( $a['exclude'] ) && in_array( $o->id, $a['exclude'], true ) ) { continue; }
		$out[] = $o;
	}
	usort( $out, function ( $x, $y ) { return $x->date - $y->date; } );
	$limit = $a['limit'];
	$page  = isset( $a['page'] ) ? $a['page'] : 1;
	return array_slice( $out, ( $page - 1 ) * $limit, $limit );
}

require __DIR__ . '/../includes/class-rra-calculator.php';
require __DIR__ . '/../includes/class-rra-collector.php';

// ---------- test harness ----------
$fails = 0; $passed = 0;
function check( $cond, $msg ) {
	global $fails, $passed;
	if ( $cond ) { $passed++; echo "  ok   $msg\n"; } else { $fails++; echo "  FAIL $msg\n"; }
}
function eqm( $cents, $str, $msg ) { check( RRA_Calculator::money( $cents ) === $str, $msg . ' (got ' . RRA_Calculator::money( $cents ) . ", want $str)" ); }
function throws( $fn, $re, $msg ) {
	try { $fn(); check( false, $msg . ' (no exception)' ); }
	catch ( InvalidArgumentException $e ) { check( (bool) preg_match( $re, $e->getMessage() ), $msg . ' — ' . $e->getMessage() ); }
}

// ---------- fixture: the 4 demo scenarios ----------
$day = function ( $ago ) { return strtotime( '2026-12-07 12:00:00 UTC' ) - $ago * DAY_IN_SECONDS; };
$P = function ( $id, $sku, $name, $attrs, $cost ) {
	$GLOBALS['products'][ $id ] = new StubProduct( $id, $sku, $name . ' variation', 900 + $id, $attrs, $cost );
	$GLOBALS['products'][ 900 + $id ] = new StubProduct( 900 + $id, '', $name );
	return $GLOBALS['products'][ $id ];
};
$tee   = $P( 1, 'TEE-CLS-BLK-M', 'Classic Tee', 'Size: M, Color: Black', '11.50' );
$jeans = $P( 2, 'JNS-STR-IND-32', 'Straight Jeans', 'Size: 32, Color: Indigo', '31' );
$snk   = $P( 3, 'SNK-RUN-WHT-42', 'Runner Sneaker', 'Size: 42, Color: White', '48' );
$sock  = $P( 4, 'SCK-CRW-GRY-L', 'Crew Socks 3-pack', 'Size: L, Color: Grey', '3.20' );
$hood  = $P( 5, 'HOD-ZIP-OLV-L', 'Zip Hoodie', 'Size: L, Color: Olive', '26' );
$drs   = $P( 6, 'DRS-WRP-RED-S', 'Wrap Dress', 'Size: S, Color: Red', '38' );
$drm   = $P( 7, 'DRS-WRP-RED-M', 'Wrap Dress', 'Size: M, Color: Red', '38' );
$boot  = $P( 8, 'BOT-CHL-BRN-41', 'Chelsea Boot', 'Size: 41, Color: Brown', '62' );
$nocost = new StubProduct( 10, '<b>RAW-1</b>', '<script>x</script>Mystery', 0, '', null );
$GLOBALS['products'][10] = $nocost;

$O = function ( $id, $email, $ago, $lines, $ship = 0 ) use ( $day ) {
	$o = new StubOrder( $id, $email, $day( $ago ) );
	foreach ( $lines as $l ) { $o->items[] = new StubItem( $l[0], $l[1], $l[2], $l[3], $l[4] ); }
	$o->shipping = $ship;
	$GLOBALS['orders'][ $id ] = $o;
	return $o;
};
// 1 + 4a
$o1 = $O( 1001, 'olivia@example.com', 25, array( array( 11, $tee, 2, '60', '54' ), array( 12, $jeans, 1, '80', '80' ) ), '5' );
$o1->items[0]->set_meta( '_restock_refunded_items', 1 );
$r = new StubRefund( 501, '27.00', $day( 18 ), 'one tee' );
$ri = new StubItem( 0, $tee, -1, '-27', '-27' ); $ri->set_meta( '_refunded_item_id', '11' ); $r->items[] = $ri;
$o1->refunds[] = $r;
// 2: amount only
$o2 = $O( 1002, 'marcus@example.com', 24, array( array( 21, $snk, 1, '120', '120' ), array( 22, $sock, 2, '24', '20' ) ), '7.50' );
$o2->refunds[] = new StubRefund( 502, '15.00', $day( 17 ), 'goodwill' );
// 3a: explicit link
$O( 1003, 'priya@example.com', 23, array( array( 31, $hood, 1, '70', '63' ) ) );
$r1 = $O( 2001, 'priya@example.com', 15, array( array( 41, $hood, 1, '70', '0' ) ) );
$r1->items[0]->set_meta( '_rra_original_item_id', '31' );
// 3b: no link
$O( 1004, 'hannah@example.com', 24, array( array( 51, $drs, 1, '95', '95' ) ) );
$O( 1005, 'hannah@example.com', 21, array( array( 52, $drm, 1, '95', '85.50' ) ) );
$O( 1006, 'leo@example.com', 20, array( array( 53, $drm, 1, '95', '95' ) ) );
$O( 2002, 'hannah@example.com', 12, array( array( 61, $drm, 1, '95', '0' ) ) );
// 4b: refunded, not restocked
$o7 = $O( 1007, 'sam@example.com', 22, array( array( 71, $boot, 1, '150', '135' ) ), '6' );
$r = new StubRefund( 507, '135.00', $day( 14 ) );
$ri = new StubItem( 0, $boot, -1, '-135', '-135' ); $ri->set_meta( '_refunded_item_id', '71' ); $r->items[] = $ri;
$o7->refunds[] = $r;
// other currency, must be skipped
$ox = $O( 1008, 'eu@example.com', 10, array( array( 81, $tee, 1, '30', '30' ) ) ); $ox->currency = 'EUR';
// out of range (older than range) and cancelled: ignored
$O( 999, 'old@example.com', 200, array( array( 91, $tee, 1, '30', '30' ) ) );
$oc = $O( 1009, 'c@example.com', 5, array( array( 92, $tee, 1, '30', '30' ) ) ); $oc->status = 'wc-cancelled';

$from = '2026-09-08'; $to = '2026-12-07';
$data = RRA_Collector::collect( $from, $to );
$dec  = RRA_Calculator::empty_decisions();
$rep  = RRA_Calculator::report( $data, $dec );
$row  = function ( $rep, $sku ) { foreach ( $rep['rows'] as $r ) { if ( $r['sku'] === $sku ) { return $r; } } return null; };
$conserve = function ( $data, $rep, $label ) {
	$rf = 0; foreach ( $data['refunds'] as $x ) { if ( 'shipping' !== $x['line_ref'] ) { $rf += $x['amount']; } }
	$shipr = 0; foreach ( $data['refunds'] as $x ) { if ( 'shipping' === $x['line_ref'] ) { $shipr += $x['amount']; } }
	check( $rep['totals']['refunds'] + $rep['shipping']['refunded'] + $rep['unallocated_refunds'] === $rf + $shipr, "$label: every refund cent in exactly one bucket" );
};

echo "Collector\n";
check( 9 === $data['orders'], 'counts 9 in-range store-currency orders (got ' . $data['orders'] . ')' );
check( 1 === $data['skipped']['other_currency'], 'skips 1 EUR order' );
check( 2 === count( $data['replacements'] ), 'detects 2 free (zero-total) orders as replacements' );
check( '31' === $data['replacements'][0]['line_ref'], 'explicit _rra_original_item_id link is used' );
check( '' === $data['replacements'][1]['line_ref'], 'unlinked replacement stays unlinked' );
check( 3 === count( $data['refunds'] ), '3 refund entries (itemized tee, amount-only, itemized boot)' );
check( 'R502-A' === $data['refunds'][1]['id'] && '' === $data['refunds'][1]['line_ref'], 'amount-only refund becomes an unallocated entry' );
check( 1850 === array_sum( $data['shipping'] ), 'shipping charged 18.50 collected separately' );

echo "Scenario 1 — partial refund tied to one of two SKUs\n";
eqm( $row( $rep, 'TEE-CLS-BLK-M' )['refunds'], '27.00', 'tee refunds' );
eqm( $row( $rep, 'JNS-STR-IND-32' )['refunds'], '0.00', 'jeans untouched' );
eqm( $row( $rep, 'JNS-STR-IND-32' )['margin'], '49.00', 'jeans margin' );
check( 'Classic Tee' === $row( $rep, 'TEE-CLS-BLK-M' )['product'] && 'Size: M, Color: Black' === $row( $rep, 'TEE-CLS-BLK-M' )['variant'], 'parent name + variation label' );

echo "Scenario 4 — restock vs no restock\n";
eqm( $row( $rep, 'TEE-CLS-BLK-M' )['recovered_cogs'], '11.50', 'WooCommerce-restocked unit restores 11.50' );
eqm( $row( $rep, 'TEE-CLS-BLK-M' )['margin'], '15.50', 'tee margin 54-27-23+11.50' );
eqm( $row( $rep, 'BOT-CHL-BRN-41' )['recovered_cogs'], '0.00', 'boot not restocked restores nothing' );
eqm( $row( $rep, 'BOT-CHL-BRN-41' )['margin'], '-62.00', 'boot margin -62.00' );

echo "Scenario 2 — amount-only refund\n";
eqm( $rep['unallocated_refunds'], '15.00', 'held as unallocated' );
eqm( $row( $rep, 'SNK-RUN-WHT-42' )['refunds'] + $row( $rep, 'SCK-CRW-GRY-L' )['refunds'], '0.00', 'not spread over order lines' );
check( $rep['preliminary'] && 2 === $rep['pending_count'], 'report preliminary with 2 pending' );

echo "Scenario 3 — free replacements\n";
eqm( $row( $rep, 'HOD-ZIP-OLV-L' )['replacement_cogs'], '26.00', 'linked replacement cost on original hoodie line' );
eqm( $row( $rep, 'HOD-ZIP-OLV-L' )['margin'], '11.00', 'hoodie margin' );
eqm( $rep['unconfirmed_replacement_cost'], '38.00', 'unlinked replacement held as unconfirmed' );
eqm( $row( $rep, 'DRS-WRP-RED-M' )['replacement_cogs'], '0.00', 'SKU match not auto-applied' );
$items = RRA_Calculator::review_items( $data, $dec );
$rpi = null; foreach ( $items as $it ) { if ( 'replacement' === $it['kind'] ) { $rpi = $it; } }
check( array( '52', '51', '53' ) === array_column( $rpi['candidates'], 0 ), 'candidates ranked: same customer+SKU, same customer other size, other customer (got ' . implode( ',', array_column( $rpi['candidates'], 0 ) ) . ')' );
check( 4 === $rpi['candidates'][2][2], 'other-customer SKU match ranked weak' );
eqm( $rep['totals']['net_revenue'], '747.50', 'revenue after discounts excludes shipping and free orders' );
$conserve( $data, $rep, 'initial' );

echo "Decisions and recalculation\n";
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'refund', 'R502-A', 'shipping' ); }, '/shipping still refundable/', 'refund 15 > shipping 7.50 rejected' );
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'refund', 'R502-A', '11' ); }, '/same order/', 'item of another order rejected' );
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'refund', 'R501-I11', '12' ); }, '/already tied/', 'WooCommerce-linked refund cannot be moved' );
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'replacement', '61', '71' ); }, '/not a candidate/', 'non-candidate rejected' );
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'replacement', '41', '31' ); }, '/already linked/', 'linked replacement cannot be overridden' );
throws( function () use ( $data, $dec ) { RRA_Calculator::apply_decision( $data, $dec, 'refund', 'R502-A', '22', 3 ); }, '/can still be returned/', 'restock more than sold rejected' );

$d = RRA_Calculator::apply_decision( $data, $dec, 'refund', 'R502-A', '22', 1 );
$d = RRA_Calculator::apply_decision( $data, $d, 'replacement', '61', '52' );
$rep2 = RRA_Calculator::report( $data, $d );
check( ! $rep2['preliminary'] && 0 === $rep2['pending_count'], 'final after both decisions' );
eqm( $row( $rep2, 'SCK-CRW-GRY-L' )['refunds'], '15.00', 'socks get the 15.00' );
eqm( $row( $rep2, 'SCK-CRW-GRY-L' )['recovered_cogs'], '3.20', 'manual restock of 1 sock pack restores 3.20' );
eqm( $row( $rep2, 'SCK-CRW-GRY-L' )['margin'], '1.80', 'socks margin 20-15-6.40+3.20' );
eqm( $row( $rep2, 'DRS-WRP-RED-M' )['replacement_cogs'], '38.00', 'dress M gets replacement cost' );
eqm( $row( $rep2, 'DRS-WRP-RED-M' )['margin'], '66.50', 'dress M margin 180.50-76-38' );
$conserve( $data, $rep2, 'after decisions' );
check( RRA_Calculator::csv( RRA_Calculator::export_rows( $rep2, 'r' ) ) === RRA_Calculator::csv( RRA_Calculator::export_rows( RRA_Calculator::report( $data, $d ), 'r' ) ), 'recalculation is deterministic' );
$d2   = RRA_Calculator::apply_decision( $data, $d, 'refund', 'R502-A', '21' );
$rep3 = RRA_Calculator::report( $data, $d2 );
eqm( $row( $rep3, 'SCK-CRW-GRY-L' )['refunds'], '0.00', 'moving refund removes it from socks' );
eqm( $row( $rep3, 'SNK-RUN-WHT-42' )['refunds'], '15.00', '...and adds it to sneaker once' );
$conserve( $data, $rep3, 'after move' );
$d3 = RRA_Calculator::apply_decision( $data, $d2, 'refund', 'R502-A', null );
check( RRA_Calculator::report( $data, $d3 )['preliminary'], 'undo returns to preliminary' );
$d4   = RRA_Calculator::apply_decision( $data, $d, 'replacement', '61', 'unattributed' );
$rep4 = RRA_Calculator::report( $data, $d4 );
eqm( $rep4['unattributed_replacement_cost'], '38.00', 'unattributed booked once outside SKUs' );
check( $rep4['product_margin_booked'] === $rep4['totals']['margin'] - 3800, 'booked margin subtracts unattributed cost' );
$csv = RRA_Calculator::csv( RRA_Calculator::export_rows( $rep2, 'Orders created x' ) );
check( false !== strpos( $csv, 'FINAL: all items reviewed' ) && false !== strpos( $csv, 'refund R502-A -> 22 (manual, 15.00)' ), 'CSV final with allocation log' );

echo "Missing cost and unsafe text\n";
$O( 1010, 'x@example.com', 3, array( array( 101, $nocost, 2, '40', '40' ) ) );
$data5 = RRA_Collector::collect( $from, $to );
$rep5  = RRA_Calculator::report( $data5, $d );
check( 1 === $rep5['pending']['costs'] && $rep5['preliminary'], 'item without cost is flagged and keeps report preliminary' );
throws( function () use ( $data5, $d ) { RRA_Calculator::apply_decision( $data5, $d, 'cost', '101', -5 ); }, '/valid unit cost/', 'negative cost rejected' );
$d5 = RRA_Calculator::apply_decision( $data5, $d, 'cost', '101', 1250 );
$rr = $row( RRA_Calculator::report( $data5, $d5 ), '<b>RAW-1</b>' );
eqm( $rr['original_cogs'], '25.00', 'manual cost 12.50 x 2 applied' );
check( 'Mystery' === $rr['product'], 'tags stripped from product name' );
$csv5 = RRA_Calculator::csv( array( array( '=HYPERLINK("x")', '+1', '-2.50', 'a,b' ) ) );
check( "'=HYPERLINK(\"\"x\"\")" === explode( ',', $csv5 )[0] || 0 === strpos( $csv5, "\"'=HYPERLINK" ), 'formula cell neutralised' );
check( false !== strpos( $csv5, ',-2.50,' ) && false !== strpos( $csv5, ",'+1," ), 'negative numbers kept, +1 neutralised' );
check( 12345 === RRA_Collector::cents( '123.45' ) && -2700 === RRA_Collector::cents( -27 ) && 10 === RRA_Collector::cents( 0.1 ) && 30 === RRA_Collector::cents( 0.1 + 0.2 ), 'cents conversion' );

echo "\n$passed passed, $fails failed\n";
exit( $fails ? 1 : 0 );
