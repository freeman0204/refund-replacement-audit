<?php
/**
 * Pure calculation core. No WordPress or WooCommerce calls, so it can be unit-tested
 * on its own. All money values are integer cents.
 *
 * @package RefundReplacementAudit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the per-SKU report and the review queue from a normalized dataset.
 *
 * Dataset shape (built by RRA_Collector):
 *  - currency: string
 *  - lines: [ item_id => [ id, order, order_number, date, customer, key, sku, product, variant,
 *             qty, net, unit_cost (int|null), cost_source, in_range (bool), restocked_qty ] ]
 *  - line_order: [ item_id, ... ] in display order
 *  - shipping: [ order_id => cents charged ] (in-range orders only)
 *  - refunds: [ [ id, order, order_number, date, line_ref ('', item id or 'shipping'), amount, qty, reason ] ]
 *  - replacements: [ [ id, order, order_number, date, customer, key, sku, product, variant, qty,
 *                    unit_cost (int|null), cost_source, line_ref ('' or item id), candidates => [ item ids ] ] ]
 *
 * Decisions shape (stored in an option, never on orders):
 *  - refunds: [ refund_entry_id => [ target => item id | 'shipping', restock => int ] ]
 *  - replacements: [ replacement_item_id => target item id | 'unattributed' ]
 *  - costs: [ item_id => cents ] manual unit costs for lines with no recorded cost
 */
class RRA_Calculator {

	/**
	 * Empty decisions structure.
	 *
	 * @return array
	 */
	public static function empty_decisions() {
		return array(
			'refunds'      => array(),
			'replacements' => array(),
			'costs'        => array(),
		);
	}

	/**
	 * Normalizes a decisions array that may be missing keys.
	 *
	 * @param mixed $d Raw decisions.
	 * @return array
	 */
	public static function normalize_decisions( $d ) {
		$out = self::empty_decisions();
		if ( is_array( $d ) ) {
			foreach ( array_keys( $out ) as $k ) {
				if ( isset( $d[ $k ] ) && is_array( $d[ $k ] ) ) {
					$out[ $k ] = $d[ $k ];
				}
			}
		}
		return $out;
	}

	/**
	 * Formats cents as a plain decimal string.
	 *
	 * @param int $c Cents.
	 * @return string
	 */
	public static function money( $c ) {
		$c   = (int) $c;
		$neg = $c < 0;
		$a   = abs( $c );
		return ( $neg ? '-' : '' ) . intdiv( $a, 100 ) . '.' . str_pad( (string) ( $a % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Unit cost for a line or replacement, taking manual costs into account.
	 *
	 * @param array $rec       Line or replacement record.
	 * @param array $decisions Decisions.
	 * @return int|null
	 */
	public static function unit_cost( $rec, $decisions ) {
		if ( null !== $rec['unit_cost'] ) {
			return (int) $rec['unit_cost'];
		}
		$key = (string) $rec['id'];
		if ( isset( $decisions['costs'][ $key ] ) ) {
			return (int) $decisions['costs'][ $key ];
		}
		return null;
	}

	/**
	 * Effective target of a refund entry.
	 *
	 * @param array $rf        Refund entry.
	 * @param array $decisions Decisions.
	 * @return array [ target|null, source, restock ]
	 */
	private static function refund_target( $rf, $decisions ) {
		if ( '' !== (string) $rf['line_ref'] ) {
			return array( (string) $rf['line_ref'], 'woocommerce', 0 );
		}
		if ( isset( $decisions['refunds'][ $rf['id'] ]['target'] ) ) {
			$d = $decisions['refunds'][ $rf['id'] ];
			return array( (string) $d['target'], 'manual', isset( $d['restock'] ) ? max( 0, (int) $d['restock'] ) : 0 );
		}
		return array( null, '', 0 );
	}

	/**
	 * Effective target of a replacement.
	 *
	 * @param array $rp        Replacement.
	 * @param array $decisions Decisions.
	 * @return array [ target|null, source ]
	 */
	private static function replacement_target( $rp, $decisions ) {
		if ( '' !== (string) $rp['line_ref'] ) {
			return array( (string) $rp['line_ref'], 'order item link' );
		}
		if ( isset( $decisions['replacements'][ $rp['id'] ] ) ) {
			return array( (string) $decisions['replacements'][ $rp['id'] ], 'manual' );
		}
		return array( null, '' );
	}

	/**
	 * Per-line refund state (amount refunded, qty refunded, manual restock) given decisions.
	 *
	 * @param array      $data      Dataset.
	 * @param array      $decisions Decisions.
	 * @param string|null $skip     Refund entry id to leave out (used when validating a change).
	 * @return array
	 */
	public static function line_state( $data, $decisions, $skip = null ) {
		$state = array(
			'amount'        => array(),
			'qty'           => array(),
			'manual_restock' => array(),
			'shipping'      => array(),
		);
		foreach ( $data['refunds'] as $rf ) {
			if ( null !== $skip && $rf['id'] === $skip ) {
				continue;
			}
			list( $t, $src, $restock ) = self::refund_target( $rf, $decisions );
			if ( null === $t ) {
				continue;
			}
			if ( 'shipping' === $t ) {
				$state['shipping'][ $rf['order'] ] = ( isset( $state['shipping'][ $rf['order'] ] ) ? $state['shipping'][ $rf['order'] ] : 0 ) + $rf['amount'];
				continue;
			}
			$state['amount'][ $t ] = ( isset( $state['amount'][ $t ] ) ? $state['amount'][ $t ] : 0 ) + $rf['amount'];
			$state['qty'][ $t ]    = ( isset( $state['qty'][ $t ] ) ? $state['qty'][ $t ] : 0 ) + (int) $rf['qty'];
			if ( $restock ) {
				$state['manual_restock'][ $t ] = ( isset( $state['manual_restock'][ $t ] ) ? $state['manual_restock'][ $t ] : 0 ) + $restock;
			}
		}
		return $state;
	}

	/**
	 * Restored quantity for a line: WooCommerce restock (capped by refunded qty) + manual restock, capped by sold qty.
	 *
	 * @param array $line  Line.
	 * @param array $state Line state.
	 * @return int
	 */
	private static function restored_qty( $line, $state ) {
		$id       = (string) $line['id'];
		$refunded = isset( $state['qty'][ $id ] ) ? $state['qty'][ $id ] : 0;
		$auto     = min( (int) $line['restocked_qty'], $refunded );
		$manual   = isset( $state['manual_restock'][ $id ] ) ? $state['manual_restock'][ $id ] : 0;
		return max( 0, min( (int) $line['qty'], $auto + $manual ) );
	}

	/**
	 * Validates a decision and returns updated decisions, or throws.
	 *
	 * @param array  $data      Dataset.
	 * @param array  $decisions Current decisions.
	 * @param string $kind      refund|replacement|cost.
	 * @param string $id        Record id.
	 * @param mixed  $target    Target (null clears).
	 * @param int    $restock   Restocked qty for refund decisions.
	 * @return array
	 * @throws InvalidArgumentException When the decision is not valid.
	 */
	public static function apply_decision( $data, $decisions, $kind, $id, $target, $restock = 0 ) {
		$decisions = self::normalize_decisions( $decisions );
		$id        = (string) $id;

		if ( 'cost' === $kind ) {
			if ( ! isset( $data['lines'][ $id ] ) && ! self::find( $data['replacements'], $id ) ) {
				throw new InvalidArgumentException( 'Unknown order item.' );
			}
			if ( null === $target ) {
				unset( $decisions['costs'][ $id ] );
				return $decisions;
			}
			if ( ! is_int( $target ) || $target < 0 ) {
				throw new InvalidArgumentException( 'Enter a valid unit cost.' );
			}
			$decisions['costs'][ $id ] = $target;
			return $decisions;
		}

		if ( 'refund' === $kind ) {
			$rf = self::find( $data['refunds'], $id );
			if ( ! $rf ) {
				throw new InvalidArgumentException( 'This refund is not in the current report range.' );
			}
			if ( '' !== (string) $rf['line_ref'] ) {
				throw new InvalidArgumentException( 'This refund is already tied to an item in WooCommerce.' );
			}
			if ( null === $target ) {
				unset( $decisions['refunds'][ $id ] );
				return $decisions;
			}
			$target = (string) $target;
			$state  = self::line_state( $data, $decisions, $id );
			if ( 'shipping' === $target ) {
				$charged = isset( $data['shipping'][ $rf['order'] ] ) ? $data['shipping'][ $rf['order'] ] : 0;
				$used    = isset( $state['shipping'][ $rf['order'] ] ) ? $state['shipping'][ $rf['order'] ] : 0;
				if ( $rf['amount'] > $charged - $used ) {
					throw new InvalidArgumentException( sprintf( 'Refund %s is more than the shipping still refundable on order #%s (%s).', self::money( $rf['amount'] ), $rf['order_number'], self::money( $charged - $used ) ) );
				}
				if ( $restock > 0 ) {
					throw new InvalidArgumentException( 'A shipping refund cannot return items to stock.' );
				}
			} else {
				if ( ! isset( $data['lines'][ $target ] ) || (string) $data['lines'][ $target ]['order'] !== (string) $rf['order'] ) {
					throw new InvalidArgumentException( 'That item is not part of the same order.' );
				}
				$line      = $data['lines'][ $target ];
				$remaining = $line['net'] - ( isset( $state['amount'][ $target ] ) ? $state['amount'][ $target ] : 0 );
				if ( $rf['amount'] > $remaining ) {
					throw new InvalidArgumentException( sprintf( 'Refund %s is more than the item revenue still refundable (%s).', self::money( $rf['amount'] ), self::money( $remaining ) ) );
				}
				$restock = max( 0, (int) $restock );
				$already = self::restored_qty( $line, $state );
				if ( $restock > $line['qty'] - $already ) {
					throw new InvalidArgumentException( sprintf( 'Only %d unit(s) of this item can still be returned to stock.', $line['qty'] - $already ) );
				}
			}
			$decisions['refunds'][ $id ] = array(
				'target'  => $target,
				'restock' => 'shipping' === $target ? 0 : max( 0, (int) $restock ),
			);
			return $decisions;
		}

		if ( 'replacement' === $kind ) {
			$rp = self::find( $data['replacements'], $id );
			if ( ! $rp ) {
				throw new InvalidArgumentException( 'This replacement is not in the current report range.' );
			}
			if ( '' !== (string) $rp['line_ref'] ) {
				throw new InvalidArgumentException( 'This replacement is already linked to an original item.' );
			}
			if ( null === $target ) {
				unset( $decisions['replacements'][ $id ] );
				return $decisions;
			}
			$target = (string) $target;
			if ( 'unattributed' !== $target && ! in_array( $target, array_map( 'strval', $rp['candidates'] ), true ) ) {
				throw new InvalidArgumentException( 'That item is not a candidate for this replacement.' );
			}
			$decisions['replacements'][ $id ] = $target;
			return $decisions;
		}

		throw new InvalidArgumentException( 'Unknown decision type.' );
	}

	/**
	 * Finds a record by id in a list.
	 *
	 * @param array  $list List.
	 * @param string $id   Id.
	 * @return array|null
	 */
	public static function find( $list, $id ) {
		foreach ( $list as $r ) {
			if ( (string) $r['id'] === (string) $id ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Ranked candidate reasons for a replacement.
	 *
	 * @param array $data Dataset.
	 * @param array $rp   Replacement.
	 * @return array [ [ line_id, reason, rank ] ]
	 */
	public static function candidates( $data, $rp ) {
		$out = array();
		foreach ( $rp['candidates'] as $lid ) {
			$lid = (string) $lid;
			if ( ! isset( $data['lines'][ $lid ] ) ) {
				continue;
			}
			$l        = $data['lines'][ $lid ];
			$customer = '' !== $rp['customer'] && $l['customer'] === $rp['customer'];
			if ( $customer && $l['key'] === $rp['key'] ) {
				$out[] = array( $lid, 'Same customer, same SKU', 1 );
			} elseif ( $customer && $l['product'] === $rp['product'] ) {
				$out[] = array( $lid, 'Same customer, same product, different variation (possible size/color exchange)', 2 );
			} elseif ( $customer ) {
				$out[] = array( $lid, 'Same customer, different product', 3 );
			} elseif ( $l['key'] === $rp['key'] ) {
				$out[] = array( $lid, 'SKU match only, different customer — weak evidence', 4 );
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $a[2] === $b[2] ? strcmp( $b[0], $a[0] ) : $a[2] - $b[2];
			}
		);
		return $out;
	}

	/**
	 * Builds the report.
	 *
	 * @param array $data      Dataset.
	 * @param array $decisions Decisions.
	 * @return array
	 */
	public static function report( $data, $decisions ) {
		$decisions = self::normalize_decisions( $decisions );
		$rows      = array();
		$row       = function ( $l ) use ( &$rows ) {
			if ( ! isset( $rows[ $l['key'] ] ) ) {
				$rows[ $l['key'] ] = array(
					'key'               => $l['key'],
					'sku'               => $l['sku'],
					'product'           => $l['product'],
					'variant'           => $l['variant'],
					'units_sold'        => 0,
					'net_revenue'       => 0,
					'refunds'           => 0,
					'original_cogs'     => 0,
					'recovered_cogs'    => 0,
					'replacement_cogs'  => 0,
					'replacement_units' => 0,
					'margin'            => 0,
					'missing_cost'      => false,
				);
			}
			return $l['key'];
		};

		$pending      = array(
			'refunds'      => 0,
			'replacements' => 0,
			'costs'        => 0,
		);
		$missing_seen = array();
		$log          = array();
		$state        = self::line_state( $data, $decisions );

		foreach ( $data['line_order'] as $lid ) {
			$l = $data['lines'][ $lid ];
			if ( empty( $l['in_range'] ) ) {
				continue;
			}
			$k                              = $row( $l );
			$rows[ $k ]['units_sold']      += $l['qty'];
			$rows[ $k ]['net_revenue']     += $l['net'];
			$uc                             = self::unit_cost( $l, $decisions );
			if ( null === $uc ) {
				$rows[ $k ]['missing_cost'] = true;
				$missing_seen[ $lid ]       = true;
			} else {
				$rows[ $k ]['original_cogs']  += $l['qty'] * $uc;
				$rows[ $k ]['recovered_cogs'] += self::restored_qty( $l, $state ) * $uc;
			}
		}

		$ship                = array(
			'charged'  => array_sum( $data['shipping'] ),
			'refunded' => 0,
		);
		$unallocated_refunds = 0;
		$unconfirmed_repl    = 0;
		$unattributed_repl   = 0;
		$warnings            = array();

		foreach ( $data['refunds'] as $rf ) {
			list( $t, $src ) = self::refund_target( $rf, $decisions );
			if ( null === $t ) {
				$unallocated_refunds += $rf['amount'];
				++$pending['refunds'];
				continue;
			}
			if ( 'shipping' === $t ) {
				$ship['refunded'] += $rf['amount'];
				$log[]             = array( 'refund', $rf['id'], 'shipping', $src, $rf['amount'] );
				continue;
			}
			if ( ! isset( $data['lines'][ $t ] ) ) {
				$unallocated_refunds += $rf['amount'];
				++$pending['refunds'];
				$warnings[] = 'Refund ' . $rf['id'] . ' points to an item that is no longer available; it is held as unallocated.';
				continue;
			}
			$k                       = $row( $data['lines'][ $t ] );
			$rows[ $k ]['refunds']  += $rf['amount'];
			$log[]                   = array( 'refund', $rf['id'], $t, $src, $rf['amount'] );
		}

		foreach ( $data['replacements'] as $rp ) {
			$uc = self::unit_cost( $rp, $decisions );
			if ( null === $uc ) {
				$missing_seen[ 'r' . $rp['id'] ] = true;
				$uc                               = 0;
			}
			$cost            = $rp['qty'] * $uc;
			list( $t, $src ) = self::replacement_target( $rp, $decisions );
			if ( null === $t ) {
				$unconfirmed_repl += $cost;
				++$pending['replacements'];
				continue;
			}
			if ( 'unattributed' === $t ) {
				$unattributed_repl += $cost;
				$log[]              = array( 'replacement', $rp['id'], 'unattributed', $src, $cost );
				continue;
			}
			if ( ! isset( $data['lines'][ $t ] ) ) {
				$unconfirmed_repl += $cost;
				++$pending['replacements'];
				$warnings[] = 'Replacement item ' . $rp['id'] . ' is linked to an order item that could not be loaded; it is held as unconfirmed.';
				continue;
			}
			$k                                 = $row( $data['lines'][ $t ] );
			$rows[ $k ]['replacement_cogs']   += $cost;
			$rows[ $k ]['replacement_units']  += $rp['qty'];
			$log[]                             = array( 'replacement', $rp['id'], $t, $src, $cost );
		}
		$pending['costs'] = count( $missing_seen );

		$totals = array(
			'units_sold'        => 0,
			'net_revenue'       => 0,
			'refunds'           => 0,
			'original_cogs'     => 0,
			'recovered_cogs'    => 0,
			'replacement_cogs'  => 0,
			'replacement_units' => 0,
			'margin'            => 0,
		);
		foreach ( $rows as $k => $r ) {
			$rows[ $k ]['margin'] = $r['net_revenue'] - $r['refunds'] - $r['original_cogs'] + $r['recovered_cogs'] - $r['replacement_cogs'];
			foreach ( array_keys( $totals ) as $f ) {
				$totals[ $f ] += $rows[ $k ][ $f ];
			}
		}
		$pending_count = $pending['refunds'] + $pending['replacements'] + $pending['costs'];

		return array(
			'currency'                     => $data['currency'],
			'rows'                         => array_values( $rows ),
			'totals'                       => $totals,
			'shipping'                     => array(
				'charged'  => $ship['charged'],
				'refunded' => $ship['refunded'],
				'net'      => $ship['charged'] - $ship['refunded'],
			),
			'unallocated_refunds'          => $unallocated_refunds,
			'unconfirmed_replacement_cost' => $unconfirmed_repl,
			'unattributed_replacement_cost' => $unattributed_repl,
			'product_margin_booked'        => $totals['margin'] - $unattributed_repl,
			'pending'                      => $pending,
			'pending_count'                => $pending_count,
			'preliminary'                  => $pending_count > 0,
			'log'                          => $log,
			'warnings'                     => $warnings,
		);
	}

	/**
	 * Review queue.
	 *
	 * @param array $data      Dataset.
	 * @param array $decisions Decisions.
	 * @return array
	 */
	public static function review_items( $data, $decisions ) {
		$decisions = self::normalize_decisions( $decisions );
		$items     = array();
		foreach ( $data['refunds'] as $rf ) {
			if ( '' !== (string) $rf['line_ref'] ) {
				continue;
			}
			$options = array();
			foreach ( $data['line_order'] as $lid ) {
				if ( (string) $data['lines'][ $lid ]['order'] === (string) $rf['order'] && ! empty( $data['lines'][ $lid ]['in_range'] ) ) {
					$options[] = (string) $lid;
				}
			}
			if ( ! empty( $data['shipping'][ $rf['order'] ] ) ) {
				$options[] = 'shipping';
			}
			$items[] = array(
				'kind'     => 'refund',
				'record'   => $rf,
				'options'  => $options,
				'decision' => isset( $decisions['refunds'][ $rf['id'] ] ) ? $decisions['refunds'][ $rf['id'] ] : null,
			);
		}
		foreach ( $data['replacements'] as $rp ) {
			if ( '' !== (string) $rp['line_ref'] ) {
				continue;
			}
			$items[] = array(
				'kind'       => 'replacement',
				'record'     => $rp,
				'candidates' => self::candidates( $data, $rp ),
				'decision'   => isset( $decisions['replacements'][ $rp['id'] ] ) ? $decisions['replacements'][ $rp['id'] ] : null,
			);
		}
		foreach ( $data['line_order'] as $lid ) {
			$l = $data['lines'][ $lid ];
			if ( null === $l['unit_cost'] && ! empty( $l['in_range'] ) ) {
				$items[] = array(
					'kind'     => 'cost',
					'record'   => $l,
					'decision' => isset( $decisions['costs'][ (string) $lid ] ) ? $decisions['costs'][ (string) $lid ] : null,
				);
			}
		}
		foreach ( $data['replacements'] as $rp ) {
			if ( null === $rp['unit_cost'] ) {
				$items[] = array(
					'kind'     => 'cost',
					'record'   => $rp,
					'decision' => isset( $decisions['costs'][ (string) $rp['id'] ] ) ? $decisions['costs'][ (string) $rp['id'] ] : null,
				);
			}
		}
		return $items;
	}

	/**
	 * CSV export rows (arrays of strings). The caller writes them out.
	 *
	 * @param array  $report Report.
	 * @param string $range  Human-readable range.
	 * @return array
	 */
	public static function export_rows( $report, $range ) {
		$f   = array( __CLASS__, 'money' );
		$out = array( array( 'row_type', 'sku', 'product', 'variation', 'units_sold', 'net_revenue', 'refunds', 'original_cogs', 'recovered_cogs', 'replacement_cogs', 'estimated_margin', 'note' ) );
		foreach ( $report['rows'] as $r ) {
			$out[] = array( 'sku', $r['sku'], $r['product'], $r['variant'], (string) $r['units_sold'], $f( $r['net_revenue'] ), $f( $r['refunds'] ), $f( $r['original_cogs'] ), $f( $r['recovered_cogs'] ), $f( $r['replacement_cogs'] ), $f( $r['margin'] ), $r['missing_cost'] ? 'Missing cost for some items' : '' );
		}
		$t     = $report['totals'];
		$out[] = array( 'sku_total', '', '', '', (string) $t['units_sold'], $f( $t['net_revenue'] ), $f( $t['refunds'] ), $f( $t['original_cogs'] ), $f( $t['recovered_cogs'] ), $f( $t['replacement_cogs'] ), $f( $t['margin'] ), '' );
		$out[] = array( 'unattributed_replacement_cost', '', '', '', '', '', '', '', '', $f( $report['unattributed_replacement_cost'] ), '', 'Confirmed free orders not tied to an original sale' );
		$out[] = array( 'product_margin_booked', '', '', '', '', '', '', '', '', '', $f( $report['product_margin_booked'] ), 'SKU margin minus unattributed replacement cost' );
		$out[] = array( 'unallocated_refunds_pending', '', '', '', '', '', $f( $report['unallocated_refunds'] ), '', '', '', '', 'Not included in any SKU' );
		$out[] = array( 'unconfirmed_replacement_cost_pending', '', '', '', '', '', '', '', '', $f( $report['unconfirmed_replacement_cost'] ), '', 'Not included in any SKU' );
		$out[] = array( 'shipping', '', '', '', '', $f( $report['shipping']['charged'] ), $f( $report['shipping']['refunded'] ), '', '', '', '', 'Net shipping ' . $f( $report['shipping']['net'] ) . '; excluded from SKU margin' );
		foreach ( $report['log'] as $l ) {
			$out[] = array( 'allocation', '', '', '', '', '', '', '', '', '', '', $l[0] . ' ' . $l[1] . ' -> ' . $l[2] . ' (' . $l[3] . ', ' . $f( $l[4] ) . ')' );
		}
		$status = $report['preliminary']
			? 'PRELIMINARY: ' . $report['pending_count'] . ' item(s) need review'
			: 'FINAL: all items reviewed';
		$out[]  = array( 'report_status', '', '', '', '', '', '', '', '', '', '', $status . '. ' . $range . '. Currency ' . $report['currency'] . ', amounts excl. tax. Estimated margin, not accounting profit.' );
		return $out;
	}

	/**
	 * Encodes one CSV cell, neutralizing spreadsheet formulas.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function csv_cell( $v ) {
		$s = (string) $v;
		if ( preg_match( '/^[=+\-@\t\r]/', $s ) && ! preg_match( '/^-?\d+(\.\d+)?$/', $s ) ) {
			$s = "'" . $s;
		}
		if ( preg_match( '/[",\r\n]/', $s ) ) {
			$s = '"' . str_replace( '"', '""', $s ) . '"';
		}
		return $s;
	}

	/**
	 * Full CSV text.
	 *
	 * @param array $rows Rows.
	 * @return string
	 */
	public static function csv( $rows ) {
		$lines = array();
		foreach ( $rows as $r ) {
			$lines[] = implode( ',', array_map( array( __CLASS__, 'csv_cell' ), $r ) );
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}
}
