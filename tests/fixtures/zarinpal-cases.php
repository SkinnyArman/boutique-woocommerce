<?php
/**
 * Zarinpal money logic, case by case, against a scripted Zarinpal (no network). Run by 23-zarinpal.spec.js.
 * Prints one JSON line: { case: { what happened } }. $VID = a variation with stock.
 */
global $zp_say, $zp_calls;
$zp_say = $zp_calls = [];
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	global $zp_say, $zp_calls;
	if ( ! preg_match( '#zarinpal\.com/pg/v4/payment/(\w+)\.json#', $url, $m ) ) { return new WP_Error( 'blocked', 'no network in tests' ); }
	$zp_calls[] = [ $m[1], json_decode( $args['body'], true ), $url ];
	$say = array_shift( $zp_say );
	if ( null === $say || 'down' === $say ) { return new WP_Error( 'http_request_failed', 'timed out' ); }
	if ( 'html' === $say ) { return [ 'response' => [ 'code' => 502, 'message' => '' ], 'body' => '<html>Bad gateway</html>', 'headers' => [], 'cookies' => [] ]; }
	$body = isset( $say['code'] ) && $say['code'] < 0 ? [ 'data' => [], 'errors' => $say ] : [ 'data' => $say, 'errors' => [] ];
	return [ 'response' => [ 'code' => 200, 'message' => '' ], 'body' => wp_json_encode( $body ), 'headers' => [], 'cookies' => [] ];
}, 1, 3 );
add_filter( 'pre_wp_mail', '__return_true' );

$made  = [];
$stock = function ( $set = null ) use ( $VID ) {
	if ( null !== $set ) { wc_update_product_stock( wc_get_product( $VID ), $set ); }
	wp_cache_flush_runtime();
	return (int) wc_get_product( $VID )->get_stock_quantity();
};
$order = function ( $method = BOUTIQUE_ZP_ID ) use ( $VID, &$made ) {
	$o = wc_create_order( [ 'created_via' => 'checkout' ] );
	$o->add_product( wc_get_product( $VID ), 1 );
	$o->set_billing_phone( '۰۹۱۲۰۰۰۰۰۰۰' );
	$o->set_payment_method( $method );
	$o->calculate_totals( false );
	$o->save();
	$made[] = $o->get_id();
	return $o->get_id();
};
// Orders of earlier cases still hold a piece each; let go of them where the stock matters.
$free = function () use ( &$made ) { foreach ( $made as $id ) { wc_release_stock_for_order( $id ); } };
$n    = 0;
$auth = function () use ( &$n ) { return 'S' . str_pad( (string) ++$n, 35, '0', STR_PAD_LEFT ); };
$ok   = fn( $a ) => [ 'code' => 100, 'authority' => $a ];
$paid = fn( $ref, $code = 100 ) => [ 'code' => $code, 'ref_id' => $ref, 'card_pan' => '502229******5995' ];
$go   = function ( $id, $a ) use ( &$zp_say, $ok ) { $zp_say = [ $ok( $a ) ]; return boutique_zp_start( $id ); };
$say  = function ( ...$x ) { global $zp_say, $zp_calls; $zp_say = $x; $zp_calls = []; };
$did  = function () { global $zp_calls; return array_column( $zp_calls, 0 ); };
$see  = function ( $id ) { $o = boutique_zp_fresh( $id ); return [ 'status' => $o->get_status(), 'ref' => $o->get_transaction_id(), 'paid' => (bool) $o->get_date_paid(), 'method' => $o->get_payment_method(), 'odd' => (string) $o->get_meta( '_boutique_zp_odd' ), 'refund' => $o->get_meta( '_boutique_zp_refund' ) ?: null, 'open' => (string) $o->get_meta( '_boutique_zp_open' ), 'states' => array_column( boutique_zp_attempts( $o ), 'state' ) ]; };
$age  = function ( $id, $a, $secs ) { $o = boutique_zp_fresh( $id ); boutique_zp_put( $o, $a, [ 'at' => time() - $secs ] ); };
$out  = [];

// 1. Normal payment, then the customer refreshes the page.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $say(); $r = $go( $id, $a ); $req = $zp_calls[0];
$say( $paid( 111 ) ); $first = boutique_zp_settle( $id, $a ); $ver = $zp_calls[0][1]; $again = boutique_zp_settle( $id, $a );
$out['normal'] = $see( $id ) + [ 'r' => [ $first, $again ], 'calls' => $did(), 'stock' => $stock(), 'go' => $r['go'] ?? '', 'req' => $req[1], 'host' => $req[2], 'ver' => $ver, 'total' => (float) wc_get_order( $id )->get_total() ];

// 2. "Status=OK" typed into the address without paying.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $say( [ 'code' => -51 ] );
$out['forged'] = [ 'r' => boutique_zp_settle( $id, $a ) ] + $see( $id ) + [ 'stock' => $stock() ];

// 3. The answer to verify got lost; the cron job asks again and hears "already verified".
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'down' ); $r1 = boutique_zp_settle( $id, $a ); $mid = $see( $id );
$age( $id, $a, 300 ); $say( $paid( 333, 101 ) ); do_action( 'boutique_zp_cron' );
$out['lost_answer'] = [ 'r' => $r1, 'mid' => $mid['status'], 'calls' => $did() ] + $see( $id );

// 4. Paid, then closed the tab: nobody came back.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $age( $id, $a, 300 ); $say( [ 'code' => 100, 'status' => 'PAID' ], $paid( 444 ) ); do_action( 'boutique_zp_cron' );
$out['closed_tab'] = [ 'calls' => $did() ] + $see( $id );

// 5. A real payment used on a different (dearer) order.
$free(); $id = $order(); $say( $paid( 555 ) );
$out['other_order'] = [ 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id );

// 6. The total changed while they were at the bank.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $o = wc_get_order( $id ); $o->set_total( 999 ); $o->save(); $say( $paid( 666 ) );
$out['price_changed'] = [ 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id );

// 7. The last piece sold at the till meanwhile.
$free(); $stock( 1 ); $id = $order(); $a = $auth(); $r0 = $go( $id, $a ); $stock( 0 ); $say( $paid( 777 ) );
$out['sold_at_till'] = [ 'started' => isset( $r0['go'] ), 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id ) + [ 'stock' => $stock() ];

// 8. Cancelled before they paid.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); wc_get_order( $id )->update_status( 'cancelled' ); $say( $paid( 888 ) );
$out['cancelled_first'] = [ 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id ) + [ 'stock' => $stock() ];

// 9. Paid, answer lost, order cancelled by hand, THEN the answer arrives. Then the owner cancels and refunds.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'down' ); boutique_zp_settle( $id, $a ); wc_get_order( $id )->update_status( 'cancelled' );
$say( $paid( 999, 101 ) ); $r = boutique_zp_settle( $id, $a ); $held = $see( $id ); wc_get_order( $id )->update_status( 'cancelled' );
$stock( 5 ); $out['cancelled_late'] = [ 'r' => $r, 'held' => $held, 'after' => $see( $id ) ];

// 10. Two tabs, the second paid too.
$free(); $id = $order(); $a = $auth(); $b = $auth(); $go( $id, $a ); $say( [ 'code' => 100, 'status' => 'IN_BANK' ], $ok( $b ) ); $r2 = boutique_zp_start( $id );
$say( $paid( 1010 ), $paid( 1011 ) ); $x = boutique_zp_settle( $id, $a ); $y = boutique_zp_settle( $id, $b );
$out['two_tabs'] = [ 'r' => [ $x, $y ], 'started' => isset( $r2['go'] ), 'calls' => $did() ] + $see( $id );

// 11. Both really taken (both answers lost).
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $b = $auth(); $go( $id, $a ); $say( [ 'code' => 100, 'status' => 'IN_BANK' ], $ok( $b ) ); boutique_zp_start( $id );
$say( 'down', 'html' ); boutique_zp_settle( $id, $a ); $say( 'html', 'down' ); boutique_zp_settle( $id, $b ); $say( $paid( 1110, 101 ), $paid( 1111, 101 ) ); boutique_zp_settle( $id, $a ); boutique_zp_settle( $id, $b );
$out['double_charge'] = $see( $id ) + [ 'stock' => $stock() ];

// The server died after marking the order paid but before noting it on the attempt: it's ONE payment.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'down', 'down' ); boutique_zp_settle( $id, $a ); boutique_zp_fresh( $id )->payment_complete( '1150' );
$say( $paid( 1150, 101 ) ); $out['died_halfway'] = [ 'r' => boutique_zp_settle( $id, $a ) ] + $see( $id );

// Paid twice, then cancelled after a price edit: both payments go back, each with the amount really paid.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $b = $auth(); $go( $id, $a ); $say( [ 'code' => 100, 'status' => 'IN_BANK' ], $ok( $b ) ); boutique_zp_start( $id );
$say( 'html', 'down' ); boutique_zp_settle( $id, $a ); $say( 'html', 'down' ); boutique_zp_settle( $id, $b ); $say( $paid( 1160 ), $paid( 1161 ) ); boutique_zp_settle( $id, $a ); boutique_zp_settle( $id, $b );
$o = boutique_zp_fresh( $id ); $o->set_total( 5 ); $o->update_status( 'cancelled' ); $out['twice_cancelled'] = $see( $id );

// 12. Switched to card-to-card, but had paid online in the other tab.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $o = wc_get_order( $id ); $o->set_payment_method( 'bacs' ); $o->update_status( 'on-hold' ); $s1 = $stock(); $say( $paid( 1212 ) );
$out['switched'] = [ 'r' => boutique_zp_settle( $id, $a ) ] + $see( $id ) + [ 'stock' => [ $s1, $stock() ] ];

// 13. Same, but the card-to-card receipt is already here.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $o = wc_get_order( $id ); $o->set_payment_method( 'bacs' ); file_put_contents( boutique_receipt_dir() . '/zp-test.jpg', 'x' ); $o->update_meta_data( '_boutique_receipt', 'zp-test.jpg' ); $o->update_status( 'on-hold' ); $say( $paid( 1313 ) );
$out['receipt_sent'] = [ 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id ); unlink( boutique_receipt_dir() . '/zp-test.jpg' );

// 14. WooCommerce wants to cancel after an hour.
$cancel = fn( $id ) => apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( $id ) );
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $age( $id, $a, 3700 ); $say( [ 'code' => 100, 'status' => 'PAID' ], $paid( 1414 ) ); $out['cancel_paid'] = [ 'cancel' => $cancel( $id ) ] + $see( $id );
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $age( $id, $a, 3700 ); $say( 'down' ); $out['cancel_offline'] = [ 'cancel' => $cancel( $id ) ] + $see( $id );
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $age( $id, $a, 3700 ); $say( [ 'code' => 100, 'status' => 'IN_BANK' ] ); $out['cancel_left'] = [ 'cancel' => $cancel( $id ) ] + $see( $id );
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $age( $id, $a, 300 ); $say( [ 'code' => 100, 'status' => 'IN_BANK' ] ); $out['cancel_at_bank'] = [ 'cancel' => $cancel( $id ) ] + $see( $id );

// 15. Can't start: over the sales cap; no connection.
$free(); $id = $order(); $say( [ 'code' => -13 ] ); $r = boutique_zp_start( $id ); $out['cap'] = [ 'error' => isset( $r['error'] ), 'calls' => $did(), 'notes' => implode( ' ', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) ) ] + $see( $id );
$free(); $id = $order(); $say( 'down', 'down' ); $r = boutique_zp_start( $id ); $out['offline'] = [ 'error' => isset( $r['error'] ), 'calls' => $did() ] + $see( $id );

// 16. Presses pay again: the first payment had gone through / is still unclear.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $say( [ 'code' => 100, 'status' => 'PAID' ], $paid( 1616 ) ); $r = boutique_zp_start( $id ); $out['pay_again_paid'] = [ 'done' => isset( $r['done'] ), 'calls' => $did() ] + $see( $id );
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'down' ); boutique_zp_settle( $id, $a ); $say( 'down' ); $r = boutique_zp_start( $id ); $out['pay_again_unclear'] = [ 'error' => isset( $r['error'] ), 'calls' => $did() ] + $see( $id );

// 17. Odd answers never count as paid or unpaid.
foreach ( [ 'bad_merchant' => [ 'code' => -10 ], 'no_ref' => [ 'code' => 100 ], 'gateway_502' => 'html' ] as $k => $ans ) {
	$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $say( $ans ); $out[ $k ] = [ 'r' => boutique_zp_settle( $id, $a ) ] + $see( $id );
}

// Their server stumbles once, then answers.
$free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'html', $paid( 1717 ) ); $out['hiccup'] = [ 'r' => boutique_zp_settle( $id, $a ), 'calls' => $did() ] + $see( $id );

// 18. No answer for a day: a person has to look.
$free(); $id = $order(); $a = $auth(); $go( $id, $a ); $say( 'down' ); boutique_zp_settle( $id, $a ); $age( $id, $a, 90000 ); $say( 'down' ); boutique_zp_recheck( $id ); $out['day_later'] = $see( $id );

// 19. Someone else holds the last piece / the customer's own older order held it.
$free(); $stock( 1 ); $id = $order(); $a = $auth(); $go( $id, $a ); $id2 = $order(); $say(); $r = boutique_zp_start( $id2 ); $out['held_by_other'] = [ 'error' => isset( $r['error'] ), 'calls' => $did() ];
if ( ! WC()->session ) { WC()->initialize_session(); }
WC()->session->set( 'order_awaiting_payment', $id ); do_action( 'woocommerce_checkout_order_created', wc_get_order( $id2 ) ); $b = $auth(); $r = $go( $id2, $b );
$out['cart_changed'] = [ 'old' => $see( $id )['status'], 'started' => isset( $r['go'] ) ];
$stock( 5 );

// 20. A percentage coupon can leave a fraction of a toman.
$free(); $id = $order(); $o = wc_get_order( $id ); $o->set_total( 1234567.55 ); $out['fraction'] = [ 'rial' => boutique_zp_rial( $o ) ]; $o->set_currency( 'USD' ); $out['fraction']['usd'] = boutique_zp_rial( $o );

// 21. The owner cancels a paid order and the money goes back.
$buy  = function ( $ref ) use ( $free, $stock, $order, $auth, $go, $say, $paid ) { $free(); $stock( 5 ); $id = $order(); $a = $auth(); $go( $id, $a ); $say( $paid( $ref ) ); boutique_zp_settle( $id, $a ); return [ $id, $a ]; };
$back = fn( $id ) => boutique_zp_cancel_and_return( boutique_zp_fresh( $id ), 'لغو' );
$sts  = fn( $x ) => [ 'code' => 100, 'status' => $x ];
[ $id, $a ] = $buy( 2101 ); $say( [ 'code' => 100, 'message' => 'Reversed' ] ); $r = $back( $id ); $body = $zp_calls[0][1]; $c1 = $did(); $say( $paid( 2101, 101 ) );
$out['back_ok'] = [ 'r' => $r, 'calls' => $c1, 'same' => $body['authority'] === $a, 'refresh' => boutique_zp_settle( $id, $a ), 'refresh_calls' => $did(), 'stock' => $stock(), 'total' => (float) wc_get_order( $id )->get_total_refunded() ] + $see( $id );
// Too late: Zarinpal isn't even asked. Bank can't / IP not registered: a clear no.
[ $id, $a ] = $buy( 2102 ); boutique_zp_put( boutique_zp_fresh( $id ), $a, [ 'paid_at' => time() - 1900 ] ); $say(); $out['back_late'] = [ 'can' => boutique_zp_reversible( boutique_zp_fresh( $id ) ), 'r' => $back( $id ), 'calls' => $did() ] + $see( $id );
[ $id, $a ] = $buy( 2103 ); $say( [ 'code' => -62 ], $sts( 'VERIFIED' ) ); $out['back_ip'] = [ 'r' => $back( $id ), 'waiting' => boutique_zp_returning( boutique_zp_fresh( $id ) ), 'notes' => implode( ' ', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) ) ] + $see( $id );
// The answer got lost, but it had gone through: Zarinpal's record says so.
[ $id, $a ] = $buy( 2104 ); $say( 'down', $sts( 'REVERSED' ) ); $out['back_lost'] = [ 'r' => $back( $id ), 'calls' => $did() ] + $see( $id );
// No answer at all: wait, then the cron job hears it went back / that it didn't.
[ $id, $a ] = $buy( 2105 ); $say( 'down', 'down' ); $r = $back( $id ); $w = boutique_zp_returning( boutique_zp_fresh( $id ) ); $say( $sts( 'REVERSED' ) ); boutique_zp_reverse_check( $id ); $out['back_cron'] = [ 'r' => $r, 'waiting' => $w ] + $see( $id );
[ $id, $a ] = $buy( 2106 ); $say( 'down', $sts( 'VERIFIED' ) ); $r = $back( $id ); $say( $sts( 'VERIFIED' ) ); boutique_zp_reverse_check( $id ); $w1 = boutique_zp_returning( boutique_zp_fresh( $id ) );
boutique_zp_owed_set( boutique_zp_fresh( $id ), 2106, [ 'asked' => time() - 700 ] ); $say( $sts( 'VERIFIED' ) ); boutique_zp_reverse_check( $id ); $out['back_not'] = [ 'r' => $r, 'waiting' => [ $w1, boutique_zp_returning( boutique_zp_fresh( $id ) ) ] ] + $see( $id );
// Pressed twice: nothing more is sent. A refunded order set to cancelled again owes nothing.
[ $id, $a ] = $buy( 2107 ); $say( [ 'code' => 100 ] ); $back( $id ); $say(); $r = boutique_zp_reverse( $id ); boutique_zp_fresh( $id )->update_status( 'cancelled' ); $out['back_twice'] = [ 'r' => $r, 'calls' => $did() ] + $see( $id );
// Paid twice, then cancelled: both go back; if only one can, the other stays on the list.
$two = function ( $x, $y ) use ( $free, $stock, $order, $auth, $go, $say, $paid, $ok, $sts ) { $free(); $stock( 5 ); $id = $order(); $a = $auth(); $b = $auth(); $go( $id, $a ); $say( $sts( 'IN_BANK' ), $ok( $b ) ); boutique_zp_start( $id );
	$say( 'html', 'down' ); boutique_zp_settle( $id, $a ); $say( 'html', 'down' ); boutique_zp_settle( $id, $b ); $say( $paid( $x ), $paid( $y ) ); boutique_zp_settle( $id, $a ); boutique_zp_settle( $id, $b ); return $id; };
$id = $two( 2108, 2109 ); $say( [ 'code' => 100 ], [ 'code' => 100 ] ); $out['back_both'] = [ 'r' => $back( $id ), 'calls' => $did() ] + $see( $id );
$id = $two( 2110, 2111 ); $say( [ 'code' => 100 ], [ 'code' => -60 ], $sts( 'VERIFIED' ) ); $out['back_half'] = [ 'r' => $back( $id ) ] + $see( $id );

foreach ( $made as $id ) { $o = wc_get_order( $id ); if ( $o ) { wc_release_stock_for_order( $o ); $o->delete( true ); } }
echo "\n" . wp_json_encode( $out ) . "\n";
