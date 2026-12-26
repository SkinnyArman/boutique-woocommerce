<?php
/**
 * Online payment through Zarinpal (API v4): all the money logic. The checkout option and its settings
 * are in zarinpal-gateway.php. Docs: https://www.zarinpal.com/docs/paymentGateway/
 *
 * The flow
 *   1. «ثبت سفارش»: the order is saved as "pending"; we ask Zarinpal for an authority (a payment
 *      session) and send the customer to the bank.
 *   2. The customer comes back to /wc-api/boutique_zarinpal/ (the callback).
 *   3. We VERIFY with Zarinpal, server to server. Only that marks an order paid. Nothing in the
 *      customer's browser (Status=OK in the address) is ever trusted.
 *
 * Rules that keep the money right
 *   - auto_verify is false: until we verify, the money isn't ours, and if we never do, the bank gives
 *     it back. So everything that could make us refuse (sold out, cancelled, price changed, already
 *     paid) is checked BEFORE verifying, and refusing needs no manual refund.
 *   - Once a verify has been sent we may have been paid even if the answer got lost. From then on the
 *     attempt is only settled by a clear answer from Zarinpal, never refused or auto-cancelled.
 *   - Verify is safe to repeat (100 the first time, 101 afterwards), so lost answers are retried.
 *   - Amounts are always sent in rials, with the currency named, on both calls.
 *   - One lock per order: a double refresh, two tabs, or the callback and the cron job at the same
 *     moment can't process a payment twice.
 *   - Customers who pay but never come back (closed tab, lost signal) are found every 5 minutes.
 *   - Money goes back by itself only when the owner presses «لغو و برگرداندن پول», and only in the first
 *     30 minutes (Zarinpal's "reverse": whole payment, no fee, needs this server's IP in their panel).
 *     Otherwise the order stays on her «برگرداندن پول» list until she has done it in Zarinpal's panel.
 *
 * Each trip to the bank is an "attempt", kept on the order in _boutique_zp_attempts:
 *   authority => [ rial, at, asked (verify sent, answer unknown), state, ref, card ]
 *   state: open → paid → returned (given back) | refused (we didn't take it) | dead (never paid) | unknown (needs a human)
 */
defined( 'ABSPATH' ) || exit;

const BOUTIQUE_ZP_ID        = 'boutique_zarinpal';
const BOUTIQUE_ZP_MIN_RIAL  = 10000;          // 1,000 toman
const BOUTIQUE_ZP_MAX_RIAL  = 1000000000;     // 100,000,000 toman per payment (Zarinpal error -41)
const BOUTIQUE_ZP_BANK_TIME = 30 * MINUTE_IN_SECONDS;   // how long someone may still be at the bank
const BOUTIQUE_ZP_GIVE_UP   = DAY_IN_SECONDS;           // stop asking about an attempt after this
const BOUTIQUE_ZP_REVERSE   = 30 * MINUTE_IN_SECONDS;   // Zarinpal takes a payment back only this long

/* ================================================================= Settings */

/**
 * Test mode is decided by the address, not by a switch: a local copy always uses Zarinpal's sandbox
 * (fake money), any real domain always uses the real gateway. A forgotten "test mode" tick on the live
 * site would hand out clothes for free.
 */
function boutique_zp_sandbox() {
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return in_array( $host, [ 'localhost', '127.0.0.1' ], true ) || (bool) preg_match( '/\.(test|local|localhost)$/', $host );
}

function boutique_zp_base() {
	return boutique_zp_sandbox() ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com';
}

function boutique_zp_is_merchant( $code ) {
	return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $code );
}

/** The merchant code lives in the site's settings (database), never in these files. */
function boutique_zp_merchant() {
	if ( boutique_zp_sandbox() ) { return '00000000-0000-4000-8000-000000000000'; }   // the sandbox takes any UUID; never send it the real one
	$s    = (array) get_option( 'woocommerce_' . BOUTIQUE_ZP_ID . '_settings', [] );
	$code = trim( (string) ( $s['merchant_id'] ?? '' ) );
	return boutique_zp_is_merchant( $code ) ? $code : '';
}

/* ================================================================== Helpers */

/** Order total in whole rials, or 0 when the currency isn't one we can convert with certainty. */
function boutique_zp_rial( WC_Order $o ) {
	$per = [ 'IRT' => 10, 'IRR' => 1 ][ $o->get_currency() ] ?? 0;
	return (int) round( (float) $o->get_total() * $per );
}

function boutique_zp_log( $message, $level = 'info' ) {
	wc_get_logger()->log( $level, $message, [ 'source' => 'boutique-zarinpal' ] );
}

/** Tell the owner on Bale/Telegram. $once: don't repeat the same warning within an hour. */
function boutique_zp_alert( $text, $once = '' ) {
	if ( $once ) {
		$key = 'b_zp_alert_' . md5( $once );
		if ( get_transient( $key ) ) { return; }
		set_transient( $key, 1, HOUR_IN_SECONDS );
	}
	if ( function_exists( 'boutique_bale_later' ) ) { boutique_bale_later( $text ); }
}

/** What an error means for the owner (Zarinpal's own list). */
function boutique_zp_reason( $code ) {
	return [
		-9  => 'اطلاعات ارسالی پذیرفته نشد (معمولاً مبلغ خارج از حد مجاز)',
		-10 => 'مرچنت کد یا آی‌پی سرور در پنل زرین‌پال درست نیست',
		-11 => 'درگاه فعال نیست؛ با پشتیبانی زرین‌پال تماس بگیرید',
		-12 => 'تعداد درخواست‌ها زیاد بود؛ چند دقیقه دیگر درست می‌شود',
		-13 => 'به سقف تراکنش درگاه رسیده‌اید؛ برای افزایش آن مدارک را در زرین‌پال کامل کنید (اینماد ستاره‌دار)',
		-14 => 'دامنه سایت با دامنه ثبت‌شده در زرین‌پال یکی نیست',
		-15 => 'درگاه معلق شده؛ با پشتیبانی زرین‌پال تماس بگیرید',
		-16 => 'سطح حساب زرین‌پال کافی نیست',
		-17 => 'سطح حساب زرین‌پال کافی نیست',
		-18 => 'دامنه سایت با دامنه ثبت‌شده در زرین‌پال یکی نیست',
		-19 => 'زرین‌پال تراکنش‌های این درگاه را بسته است؛ با پشتیبانی تماس بگیرید',
		-60 => 'بانک این پرداخت را خودکار برنمی‌گرداند',
		-61 => 'زرین‌پال این پرداخت را قابل برگشت نمی‌داند',
		-62 => 'آی‌پی سرور سایت در پنل زرین‌پال ثبت نشده',
		-63 => 'بیشتر از ۳۰ دقیقه از پرداخت گذشته',
	][ (int) $code ] ?? 'خطای زرین‌پال با کد ' . (int) $code;
}

/**
 * One call to Zarinpal. Returns [ code, data ]. code 0 = we don't know what happened (no connection,
 * a timeout, an answer that isn't theirs): callers must never read 0 as "not paid".
 */
function boutique_zp_call( $method, array $body, $timeout = 15 ) {
	$res = wp_remote_post( boutique_zp_base() . "/pg/v4/payment/{$method}.json", [
		'timeout'     => $timeout,
		'redirection' => 0,
		'headers'     => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
		'body'        => wp_json_encode( [ 'merchant_id' => boutique_zp_merchant() ] + $body ),
	] );
	if ( is_wp_error( $res ) ) {
		boutique_zp_log( "$method: no connection: " . $res->get_error_message(), 'error' );
		return [ 0, [] ];
	}
	$json = json_decode( wp_remote_retrieve_body( $res ), true );
	$data = is_array( $json['data'] ?? null ) ? $json['data'] : [];
	$err  = is_array( $json['errors'] ?? null ) ? $json['errors'] : [];
	$code = (int) ( $data['code'] ?? $err['code'] ?? 0 );
	if ( $code < 100 ) {
		boutique_zp_log( "$method: HTTP " . wp_remote_retrieve_response_code( $res ) . ", code $code " . wp_json_encode( $err ), 'error' );
	}
	return [ $code, $data ];
}

/** Run $fn while holding this order's lock. Returns null if someone else kept it too long. */
function boutique_zp_locked( $order_id, callable $fn ) {
	global $wpdb;
	$name = substr( 'b_zp_' . md5( DB_NAME . $wpdb->prefix ), 0, 20 ) . '_' . (int) $order_id;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 25)', $name ) ) ) { return null; }
	try {
		return $fn();
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}

/** The order as it is in the database now, not as this request remembers it. */
function boutique_zp_fresh( $order_id ) {
	if ( function_exists( 'wp_cache_flush_runtime' ) ) { wp_cache_flush_runtime(); }
	clean_post_cache( (int) $order_id );
	$o = wc_get_order( $order_id );
	return ( $o instanceof WC_Order && 'shop_order' === $o->get_type() && 'trash' !== $o->get_status() ) ? $o : null;
}

function boutique_zp_attempts( WC_Order $o ) {
	return array_filter( (array) $o->get_meta( '_boutique_zp_attempts' ), 'is_array' );
}

function boutique_zp_put( WC_Order $o, $authority, array $change ) {
	$all               = boutique_zp_attempts( $o );
	$all[ $authority ] = $change + ( $all[ $authority ] ?? [ 'rial' => 0, 'at' => time(), 'asked' => 0, 'state' => 'open', 'ref' => '', 'card' => '' ] );
	$o->update_meta_data( '_boutique_zp_attempts', $all );
	// A flag the cron job can search by.
	if ( in_array( 'open', array_column( $all, 'state' ), true ) ) { $o->update_meta_data( '_boutique_zp_open', '1' ); }
	else { $o->delete_meta_data( '_boutique_zp_open' ); }
	$o->save();
}

/** Is a payment possibly ours already, with the answer still missing? */
function boutique_zp_unsettled( WC_Order $o ) {
	foreach ( boutique_zp_attempts( $o ) as $a ) {
		if ( 'open' === $a['state'] && $a['asked'] ) { return true; }
	}
	return false;
}

function boutique_zp_return_url( WC_Order $o ) {
	return add_query_arg( 'wc_order', $o->get_id(), WC()->api_request_url( BOUTIQUE_ZP_ID ) );
}

/* ============================================================ 1. To the bank */

/**
 * Hold this order's clothes for the usual hour. False = really sold out.
 * Tried twice on purpose: WooCommerce's hold reports "not enough stock" when the same order is held
 * twice within one second (its UPDATE then changes nothing), and checkout has just held it. The failed
 * call drops the old hold, so the second one gives the true answer.
 */
function boutique_zp_hold( WC_Order $o ) {
	if ( $o->get_data_store()->get_stock_reduced( $o->get_id() ) ) { return true; }
	for ( $i = 0; $i < 2; $i++ ) {
		try {
			wc_reserve_stock_for_order( $o );
			return true;
		} catch ( Exception $e ) {
			continue;
		}
	}
	return false;
}

/**
 * Start a payment. Returns [ 'go' => bank url ], [ 'done' => thank-you url ] when an earlier attempt turns
 * out to be paid already, or [ 'error' => message for the customer ].
 */
function boutique_zp_start( $order_id ) {
	$busy = 'درگاه پرداخت الان در دسترس نیست. چند دقیقه دیگر دوباره امتحان کنید یا «کارت به کارت» را انتخاب کنید.';

	// They may have paid a minute ago in another tab, or pressed Back at the bank. Never charge twice.
	$o = boutique_zp_fresh( $order_id );
	if ( ! $o ) { return [ 'error' => $busy ]; }
	if ( $o->get_meta( '_boutique_zp_open' ) ) {
		boutique_zp_recheck( $order_id );
		$o = boutique_zp_fresh( $order_id );
	}
	if ( $o->is_paid() ) { return [ 'done' => $o->get_checkout_order_received_url() ]; }
	if ( boutique_zp_unsettled( $o ) ) {
		return [ 'error' => 'پرداخت قبلی شما هنوز در حال بررسی است؛ لطفاً دوباره پرداخت نکنید. نتیجه تا چند دقیقه دیگر در «پیگیری سفارش» دیده می‌شود.' ];
	}

	$rial = boutique_zp_rial( $o );
	if ( $rial < BOUTIQUE_ZP_MIN_RIAL || $rial > BOUTIQUE_ZP_MAX_RIAL || ! boutique_zp_merchant() ) { return [ 'error' => $busy ]; }

	// Hold the clothes while they're at the bank (also refreshes a hold that ran out).
	if ( ! boutique_zp_hold( $o ) ) { return [ 'error' => 'متأسفانه یکی از لباس‌های این سفارش همین الان تمام شد.' ]; }

	$body = [
		'amount'       => $rial,
		'currency'     => 'IRR',
		'callback_url' => boutique_zp_return_url( $o ),
		'description'  => 'سفارش ' . $o->get_order_number() . ' - ' . get_bloginfo( 'name' ),
		'metadata'     => [ 'order_id' => (string) $o->get_id(), 'auto_verify' => false ],
	];
	// Optional (the bank page can suggest saved cards), but a malformed one gets the whole request refused.
	$mobile = boutique_phone_key( $o->get_billing_phone() );
	if ( preg_match( '/^9\d{9}$/', $mobile ) ) { $body['metadata']['mobile'] = '0' . $mobile; }

	[ $code, $data ] = boutique_zp_call( 'request', $body );
	if ( 0 === $code ) { [ $code, $data ] = boutique_zp_call( 'request', $body ); }   // no money has moved: safe to try once more
	$authority = (string) ( $data['authority'] ?? '' );
	if ( 100 !== $code || ! preg_match( '/^\w{30,60}$/', $authority ) ) {
		$why = $code ? boutique_zp_reason( $code ) : 'سایت نتوانست به زرین‌پال وصل شود';
		$o->add_order_note( 'پرداخت آنلاین شروع نشد: ' . $why . '.' );
		boutique_zp_alert( "⚠️ پرداخت آنلاین کار نمی‌کند: {$why}.\nمشتری‌ها هنوز می‌توانند کارت به کارت کنند.", 'request' . $code );
		return [ 'error' => $busy ];
	}

	$saved = boutique_zp_locked( $order_id, function () use ( $order_id, $authority, $rial ) {
		$o = boutique_zp_fresh( $order_id );
		if ( ! $o ) { return false; }
		boutique_zp_put( $o, $authority, [ 'rial' => $rial, 'at' => time() ] );
		return true;
	} );
	// Not saved = we couldn't recognise the payment later. Don't send them to pay.
	if ( ! $saved ) { return [ 'error' => $busy ]; }

	return [ 'go' => boutique_zp_base() . '/pg/StartPay/' . $authority ];
}

/* ======================================================= 2. Settle a payment */

/** Why this payment must not be taken ('' = fine). Only asked before the first verify. */
function boutique_zp_refusal( WC_Order $o, array $attempt ) {
	if ( $o->is_paid() || $o->get_date_paid() ) { return 'این سفارش قبلاً پرداخت شده بود'; }
	if ( ! $o->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) { return 'سفارش قبل از پرداخت لغو شده بود'; }
	if ( 'bacs' === $o->get_payment_method() && $o->has_status( 'on-hold' ) && boutique_receipt_file( $o ) ) { return 'برای این سفارش رسید کارت به کارت فرستاده شده بود'; }
	if ( boutique_zp_rial( $o ) !== (int) $attempt['rial'] ) { return 'مبلغ سفارش بعد از رفتن به بانک عوض شده بود'; }
	if ( ! boutique_zp_in_stock( $o ) ) { return 'لباس تا زمان پرداخت فروخته شده بود'; }
	return '';
}

/** Can we still hand over everything in this order? (Single pieces also sell at the till.) */
function boutique_zp_in_stock( WC_Order $o ) {
	if ( $o->get_data_store()->get_stock_reduced( $o->get_id() ) ) { return true; }   // already set aside for this order
	$need = $products = [];
	foreach ( $o->get_items() as $item ) {
		$p = $item->get_product();
		if ( ! $p ) { return false; }                                                  // deleted meanwhile
		if ( ! $p->managing_stock() ) {
			if ( ! $p->is_in_stock() ) { return false; }
			continue;
		}
		$id              = $p->get_stock_managed_by_id();
		$products[ $id ] = wc_get_product( $id );
		$need[ $id ]     = ( $need[ $id ] ?? 0 ) + $item->get_quantity();
	}
	foreach ( $need as $id => $qty ) {
		$p = $products[ $id ];
		if ( ! $p->backorders_allowed() && $p->get_stock_quantity() - wc_get_held_stock_quantity( $p, $o->get_id() ) < $qty ) { return false; }
	}
	return true;
}

/**
 * Take the money for one attempt, or decide not to. Safe to call any number of times.
 *   paid     the order is paid
 *   refused  we chose not to take it; the bank returns any money by itself
 *   unpaid   Zarinpal says it wasn't paid
 *   wait     no clear answer yet; the cron job keeps asking
 *   none     not a payment of this order
 */
function boutique_zp_settle( $order_id, $authority ) {
	return boutique_zp_locked( $order_id, function () use ( $order_id, $authority ) {
		$o = boutique_zp_fresh( $order_id );
		$a = $o ? ( boutique_zp_attempts( $o )[ $authority ] ?? null ) : null;
		if ( ! $a ) { return 'none'; }                                                 // incl. a real authority from another order
		if ( 'paid' === $a['state'] || 'refused' === $a['state'] ) { return $a['state']; }
		if ( 'returned' === $a['state'] ) { return 'paid'; }                           // it was paid; the thank-you page says it went back

		if ( ! $a['asked'] ) {
			$why = boutique_zp_refusal( $o, $a );
			if ( $why ) {
				boutique_zp_put( $o, $authority, [ 'state' => 'refused' ] );
				$o->add_order_note( "پرداخت آنلاین پذیرفته نشد: {$why}. اگر پولی از حساب مشتری کم شده باشد، بانک خودش آن را برمی‌گرداند." );
				boutique_zp_log( "order $order_id: refused $authority" );
				return 'refused';
			}
			// Written down first: if we crash or time out right after this, we know to ask again.
			boutique_zp_put( $o, $authority, [ 'asked' => time() ] );
		}

		$verify          = [ 'amount' => (int) $a['rial'], 'authority' => $authority ];
		$t0              = time();
		[ $code, $data ] = boutique_zp_call( 'verify', $verify, 20 );
		if ( 0 === $code && time() - $t0 < 5 ) {                                         // a hiccup (their server does answer 500 now and then): ask once more
			sleep( 2 );
			[ $code, $data ] = boutique_zp_call( 'verify', $verify, 20 );
		}

		if ( in_array( $code, [ -50, -51, -53, -54, -55 ], true ) ) {                   // a clear "not paid"
			$o = boutique_zp_fresh( $order_id );
			if ( $o ) { boutique_zp_put( $o, $authority, [ 'asked' => 0 ] ); }
			if ( -51 !== $code ) { boutique_zp_log( "order $order_id: verify said $code for $authority", 'error' ); }
			return 'unpaid';
		}
		if ( ! in_array( $code, [ 100, 101 ], true ) || empty( $data['ref_id'] ) ) {      // no clear answer
			if ( $code ) { boutique_zp_alert( '⚠️ زرین‌پال نتیجه پرداخت سفارش #' . boutique_fa_digits( $order_id ) . ' را نداد: ' . boutique_zp_reason( $code ) . '. سایت دوباره می‌پرسد.', 'verify' . $code ); }
			return 'wait';
		}
		return boutique_zp_complete( $order_id, $authority, (string) $data['ref_id'], sanitize_text_field( $data['card_pan'] ?? '' ) );
	} ) ?? 'wait';
}

/** Zarinpal confirmed the money is ours. Record it, whatever state the order is in by now. */
function boutique_zp_complete( $order_id, $authority, $ref, $card ) {
	$o = boutique_zp_fresh( $order_id );                                               // the verify call took a while
	if ( ! $o ) {
		boutique_zp_log( "order $order_id disappeared; PAID $authority ref $ref", 'critical' );
		boutique_zp_alert( '🔴 برای سفارشی که حذف شده پول واریز شد (کد پیگیری ' . $ref . '). از پنل زرین‌پال پول را برگردانید.' );
		return 'wait';
	}
	$a = boutique_zp_attempts( $o )[ $authority ];
	boutique_zp_log( "order $order_id: paid, authority $authority, ref $ref" );
	$paid = [ 'state' => 'paid', 'asked' => 0, 'ref' => $ref, 'card' => $card, 'paid_at' => time() ];

	// This very payment is already on the order: we stopped halfway last time. Only finish the paperwork.
	if ( $o->get_date_paid() && $o->get_transaction_id() === $ref ) {
		boutique_zp_put( $o, $authority, $paid );
		return 'paid';
	}
	// Two payments both taken (only possible if both answers were lost): keep the order, return one.
	if ( $o->is_paid() || $o->get_date_paid() ) {
		boutique_zp_owe( $o, $ref, $a['rial'], 'مشتری دو بار پرداخت کرده' );
		boutique_zp_put( $o, $authority, $paid );
		$o->add_order_note( "این سفارش دو بار پرداخت شد. پرداخت دوم (کد پیگیری {$ref}) را از پنل زرین‌پال برگردانید." );
		boutique_zp_alert( '🔴 سفارش #' . boutique_fa_digits( $order_id ) . ' دو بار پرداخت شد. پرداخت با کد پیگیری ' . $ref . ' را از پنل زرین‌پال برگردانید.' );
		return 'paid';
	}

	$o->set_payment_method( BOUTIQUE_ZP_ID );                                          // they may have switched to card-to-card in between
	$o->set_payment_method_title( 'پرداخت آنلاین' );

	// Paid, but the order changed while the answer was lost: a person has to look before anything ships.
	$odd = '';
	if ( ! $o->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) { $odd = 'سفارش قبلاً لغو شده بود'; }
	elseif ( boutique_zp_rial( $o ) !== (int) $a['rial'] ) { $odd = 'مبلغ سفارش بعداً عوض شده'; }
	elseif ( ! boutique_zp_in_stock( $o ) ) { $odd = 'لباس دیگر موجود نیست'; }

	if ( $odd ) {
		$o->set_transaction_id( $ref );
		$o->set_date_paid( time() );
		$o->update_meta_data( '_boutique_zp_odd', $odd );
		boutique_zp_put( $o, $authority, $paid );
		$o->add_order_note( "پول رسید (کد پیگیری {$ref}) ولی {$odd}. با مشتری تماس بگیرید." );
		$o->update_status( 'on-hold' );
		boutique_zp_alert( '🔴 سفارش #' . boutique_fa_digits( $order_id ) . " پرداخت شد ولی {$odd}. با مشتری تماس بگیرید: " . admin_url( 'admin.php?page=boutique-today' ) );
		return 'paid';
	}

	if ( ! $o->payment_complete( $ref ) ) {                                            // a database error, say: the next verify answers 101 and we try again
		boutique_zp_log( "order $order_id: payment_complete failed, ref $ref", 'critical' );
		return 'wait';
	}
	$o = boutique_zp_fresh( $order_id );
	boutique_zp_put( $o, $authority, $paid );
	if ( $card ) { $o->add_order_note( 'پرداخت از کارت ' . $card ); }

	// Sold at the till in the second between our check and now.
	foreach ( $o->get_items() as $item ) {
		$p = $item->get_product();
		if ( $p && $p->managing_stock() && ! $p->backorders_allowed() && $p->get_stock_quantity() < 0 ) {
			$o->update_meta_data( '_boutique_zp_odd', 'لباس هم‌زمان در فروشگاه فروخته شد' );
			$o->save();
			boutique_zp_alert( '🔴 «' . $item->get_name() . '» هم‌زمان هم آنلاین و هم حضوری فروخته شد (سفارش #' . boutique_fa_digits( $order_id ) . '). با مشتری تماس بگیرید.' );
			break;
		}
	}
	return 'paid';
}

/* ==================================================== 3. The customer returns */

add_action( 'woocommerce_api_' . BOUTIQUE_ZP_ID, function () {
	nocache_headers();
	do_action( 'litespeed_control_set_nocache', 'payment result' );

	$text      = fn( $k ) => isset( $_GET[ $k ] ) && is_string( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
	$authority = $text( 'Authority' );
	$order_id  = absint( $text( 'wc_order' ) );
	$o         = $order_id ? boutique_zp_fresh( $order_id ) : null;

	// Knowing the authority proves it's their payment: Zarinpal only gives it to us and to them.
	if ( ! $o || ! isset( boutique_zp_attempts( $o )[ $authority ] ) ) {
		wp_safe_redirect( add_query_arg( 'zp', 'none', boutique_track_url() ) );
		exit;
	}

	if ( 'OK' === $text( 'Status' ) ) {
		ignore_user_abort( true );                                                     // finish even if they close the tab now
		$result = boutique_zp_settle( $order_id, $authority );
	} else {
		// Cancelled or failed at the bank. The attempt stays open: if they did pay after all, cron finds it.
		$state  = boutique_zp_attempts( $o )[ $authority ]['state'];
		$result = 'open' === $state ? 'unpaid' : $state;
		if ( 'unpaid' === $result ) { $o->add_order_note( 'مشتری از درگاه برگشت؛ پرداخت انجام نشد.' ); }
	}

	$o = boutique_zp_fresh( $order_id );
	if ( 'paid' === $result || ( 'refused' === $result && $o->is_paid() ) ) { $to = $o->get_checkout_order_received_url(); }
	elseif ( 'wait' === $result ) { $to = add_query_arg( 'zp_auth', $authority, $o->get_checkout_order_received_url() ); }
	else { $to = add_query_arg( 'zp', 'refused' === $result ? 'refused' : 'unpaid', $o->get_checkout_payment_url() ); }
	wp_safe_redirect( $to );
	exit;
} );

/** Messages on the "pay for order" and tracking pages. No session needed: they may come back in another browser. */
function boutique_zp_notice() {
	$msg = [
		'unpaid'  => 'پرداخت انجام نشد و سفارش هنوز ثبت نهایی نشده است. می‌توانید دوباره پرداخت کنید یا روش دیگری انتخاب کنید. اگر پولی از حسابتان کم شده، معمولاً تا ۷۲ ساعت خودکار برمی‌گردد.',
		'refused' => 'این سفارش دیگر قابل پرداخت نبود (لباس تمام شده یا سفارش تغییر کرده)، برای همین پرداخت را نگرفتیم. اگر پولی از حسابتان کم شده، معمولاً تا ۷۲ ساعت خودکار برمی‌گردد.',
		'none'    => 'این پرداخت پیدا نشد. اگر پولی از حسابتان کم شده، معمولاً تا ۷۲ ساعت خودکار برمی‌گردد؛ اگر برنگشت با ما تماس بگیرید.',
	][ sanitize_key( $_GET['zp'] ?? '' ) ] ?? '';
	return $msg ? wc_print_notice( esc_html( $msg ), 'error', [], true ) : '';
}
add_action( 'before_woocommerce_pay', function () { echo boutique_zp_notice(); }, 5 );
add_filter( 'do_shortcode_tag', fn( $html, $tag ) => 'boutique_track' === $tag ? boutique_zp_notice() . $html : $html, 10, 2 );

/** Thank-you page: paid / still checking / not paid. */
add_action( 'woocommerce_thankyou', function ( $order_id ) {
	$o = $order_id ? wc_get_order( $order_id ) : null;
	if ( ! $o || BOUTIQUE_ZP_ID !== $o->get_payment_method() ) { return; }
	if ( $o->has_status( 'refunded' ) ) {
		echo '<div class="b-receipt"><h2>پول برگردانده شد</h2><p>این سفارش لغو شده و مبلغ آن به کارتی که با آن پرداخت کردید برمی‌گردد.</p></div>';
	} elseif ( $o->get_date_paid() ) {
		echo '<p class="b-receipt__done" role="status"><strong>پرداخت انجام شد ✓</strong> کد پیگیری: <bdi dir="ltr">' . esc_html( $o->get_transaction_id() ) . '</bdi></p>';
	} elseif ( boutique_zp_unsettled( $o ) || isset( $_GET['zp_auth'] ) ) {
		$auth = sanitize_text_field( wp_unslash( $_GET['zp_auth'] ?? '' ) );
		$url  = $auth ? add_query_arg( [ 'Authority' => rawurlencode( $auth ), 'Status' => 'OK' ], boutique_zp_return_url( $o ) ) : '';
		echo '<div class="b-receipt"><h2>در حال بررسی پرداخت</h2><p>هنوز جواب بانک نرسیده است. <strong>لطفاً دوباره پرداخت نکنید.</strong> سایت خودش هر چند دقیقه بررسی می‌کند و نتیجه را در «پیگیری سفارش» می‌بینید.</p>'
			. ( $url ? '<p><a class="button" href="' . esc_url( $url ) . '">بررسی دوباره</a></p>' : '' ) . '</div>';
	} elseif ( $o->needs_payment() ) {
		echo '<div class="b-receipt"><h2>پرداخت انجام نشده</h2><p>این سفارش هنوز پرداخت نشده است.</p><p><a class="button" href="' . esc_url( $o->get_checkout_payment_url() ) . '">پرداخت سفارش</a></p></div>';
	}
}, 1 );
// "Thank you, your order has been received" would be wrong while it isn't paid.
add_filter( 'woocommerce_thankyou_order_received_text', fn( $t, $o ) => $o instanceof WC_Order && BOUTIQUE_ZP_ID === $o->get_payment_method() && ! $o->get_date_paid() ? '' : $t, 20, 2 );

/* ============================== 4. Customers who paid but never came back */

/** Ask Zarinpal about this order's open attempts and settle the paid ones. Returns false if we couldn't find out. */
function boutique_zp_recheck( $order_id, $min_age = 0 ) {
	$o     = boutique_zp_fresh( $order_id );
	$clear = true;
	$down  = false;
	foreach ( $o ? boutique_zp_attempts( $o ) : [] as $authority => $a ) {
		$age = time() - $a['at'];
		if ( 'open' !== $a['state'] || $age < $min_age ) { continue; }

		$status = '';
		if ( ! $a['asked'] && ! $down ) {                                              // no connection: don't wait again for every attempt
			// Inquiry only tells us whether it's worth verifying; it never marks anything paid.
			[ $code, $data ] = boutique_zp_call( 'inquiry', [ 'authority' => (string) $authority ], 10 );
			$status = 100 === $code ? strtoupper( (string) ( $data['status'] ?? '' ) ) : '';
			$down   = 0 === $code;
		}
		if ( $a['asked'] || in_array( $status, [ 'PAID', 'VERIFIED' ], true ) ) {
			if ( 'wait' !== boutique_zp_settle( $order_id, $authority ) ) { continue; }
			$clear = false;
		} elseif ( '' === $status || ( 'IN_BANK' === $status && $age < BOUTIQUE_ZP_BANK_TIME ) ) {
			$clear = false;
		}

		$over = in_array( $status, [ 'FAILED', 'REVERSED', 'IN_BANK' ], true ) ? BOUTIQUE_ZP_BANK_TIME : BOUTIQUE_ZP_GIVE_UP;
		if ( $age < $over ) { continue; }
		boutique_zp_locked( $order_id, function () use ( $order_id, $authority ) {
			$o = boutique_zp_fresh( $order_id );
			$a = $o ? ( boutique_zp_attempts( $o )[ $authority ] ?? null ) : null;
			if ( ! $a || 'open' !== $a['state'] ) { return; }
			boutique_zp_put( $o, $authority, [ 'state' => $a['asked'] ? 'unknown' : 'dead' ] );
			if ( $a['asked'] ) {
				$o->add_order_note( 'زرین‌پال تا ۲۴ ساعت نتیجه این پرداخت را نداد. در پنل زرین‌پال بررسی کنید: ' . $authority );
				boutique_zp_alert( '🔴 نتیجه پرداخت سفارش #' . boutique_fa_digits( $order_id ) . ' معلوم نشد. لطفاً در پنل زرین‌پال ببینید پول رسیده یا نه.' );
			}
		} );
	}
	return $clear;
}

add_action( 'boutique_zp_cron', function () {
	$ids = wc_get_orders( [ 'limit' => 20, 'return' => 'ids', 'type' => 'shop_order', 'status' => 'any', 'orderby' => 'date', 'order' => 'ASC', 'meta_key' => '_boutique_zp_open', 'meta_value' => '1' ] );
	$end = time() + 40;                                                                // the host stops PHP at 60 seconds
	shuffle( $ids );                                                                   // one stuck order must not block the others
	foreach ( $ids as $id ) {
		if ( time() > $end ) { break; }
		boutique_zp_recheck( $id, 2 * MINUTE_IN_SECONDS );
	}
	foreach ( boutique_zp_refunds_due() as $o ) {                                      // did an unanswered refund go through?
		if ( time() > $end ) { break; }
		if ( boutique_zp_returning( $o ) ) { boutique_zp_reverse_check( $o->get_id() ); }
	}
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'boutique_zp_cron' ) ) { wp_schedule_event( time() + 90, 'boutique_5min', 'boutique_zp_cron' ); }
} );

// WooCommerce cancels unpaid orders after an hour. Look at the bank first, and don't cancel while we don't know.
add_filter( 'woocommerce_cancel_unpaid_order', function ( $cancel, $order ) {
	if ( ! $cancel || ! $order->get_meta( '_boutique_zp_open' ) ) { return $cancel; }
	$clear = boutique_zp_recheck( $order->get_id() );
	$o     = boutique_zp_fresh( $order->get_id() );
	return $clear && $o && $o->has_status( 'pending' ) && ! boutique_zp_unsettled( $o );
}, 20, 2 );

/* ============================================= 5. Fitting into the shop */

// They came back from the bank, changed the cart and ordered again: the abandoned order would hold the
// (single) dress against them for an hour. Priority 5 = before WooCommerce reserves for the new order.
add_action( 'woocommerce_checkout_order_created', function ( $order ) {
	$old = WC()->session ? absint( WC()->session->get( 'order_awaiting_payment' ) ) : 0;
	if ( ! $old || $old === $order->get_id() ) { return; }
	$o = wc_get_order( $old );
	if ( ! $o || BOUTIQUE_ZP_ID !== $o->get_payment_method() || ! $o->has_status( 'pending' ) || boutique_zp_unsettled( $o ) ) { return; }
	$o->update_status( 'cancelled', 'مشتری سفارش را عوض کرد؛ سفارش #' . $order->get_order_number() . ' جای این یکی آمد.' );
	wc_release_stock_for_order( $o );
}, 5 );

// «سفارش جدید» on Bale: only once it's paid, not for everyone who opens the bank page and leaves.
add_action( 'woocommerce_checkout_order_processed', function ( $order_id ) {
	$o = wc_get_order( $order_id );
	if ( $o && BOUTIQUE_ZP_ID === $o->get_payment_method() && ! $o->get_meta( '_boutique_bale_sent' ) ) {
		$o->update_meta_data( '_boutique_bale_sent', 1 );                                // stops the alert in bale.php
		$o->update_meta_data( '_boutique_zp_tell', 1 );                                  // ours, below
		$o->save_meta_data();
	}
}, 19 );
add_action( 'woocommerce_order_status_changed', function ( $id, $from, $to, $o ) {
	if ( ! in_array( $to, [ 'processing', 'completed', 'on-hold' ], true ) || ! $o->get_meta( '_boutique_zp_tell' ) ) { return; }   // on-hold: they switched to card-to-card
	$o->delete_meta_data( '_boutique_zp_tell' );
	$o->save_meta_data();
	if ( function_exists( 'boutique_bale_order_text' ) ) {
		boutique_zp_alert( boutique_bale_order_text( $o ) . ( BOUTIQUE_ZP_ID === $o->get_payment_method() && $o->get_date_paid() ? "\n✅ آنلاین پرداخت شد." : '' ) );
	}
}, 20, 4 );

// Emails: no "send your receipt" and no "cancelled" for someone who just closed the bank page.
add_filter( 'woocommerce_email_enabled_customer_on_hold_order', fn( $on, $o ) => $o instanceof WC_Order && BOUTIQUE_ZP_ID === $o->get_payment_method() ? false : $on, 30, 2 );
add_filter( 'woocommerce_email_enabled_customer_cancelled_order', fn( $on, $o ) => $o instanceof WC_Order && BOUTIQUE_ZP_ID === $o->get_payment_method() && ! $o->get_date_paid() ? false : $on, 30, 2 );

/** An online order nobody has paid for (yet). */
function boutique_zp_is_unpaid( WC_Order $o ) {
	return BOUTIQUE_ZP_ID === $o->get_payment_method() && $o->has_status( 'pending' );
}

/* ----------------------------------------- Money that has to go back */

/** Note that a payment has to be returned (kept per payment: an order can owe two). Caller saves. */
function boutique_zp_owe( WC_Order $o, $ref, $rial, $why ) {
	$list           = array_filter( (array) $o->get_meta( '_boutique_zp_refund' ), 'is_array' );
	$list[ $ref ]   = [ 'rial' => (int) $rial, 'why' => $why ];
	$o->update_meta_data( '_boutique_zp_refund', $list );
}

add_action( 'woocommerce_order_status_changed', function ( $id, $from, $to, $o ) {
	if ( BOUTIQUE_ZP_ID !== $o->get_payment_method() ) { return; }
	if ( 'cancelled' === $to && 'refunded' !== $from && $o->get_date_paid() && $o->get_transaction_id() ) {
		$rial = array_column( boutique_zp_attempts( $o ), 'rial', 'ref' )[ $o->get_transaction_id() ] ?? boutique_zp_rial( $o );   // what they paid, not what the order says now
		boutique_zp_owe( $o, $o->get_transaction_id(), $rial, 'سفارش لغو شد' );
		$o->save_meta_data();
		if ( boutique_zp_giving_back() ) { return; }                                   // about to be tried automatically, which reports by itself
		$o->add_order_note( 'این سفارش آنلاین پرداخت شده بود. پول خودکار برنمی‌گردد: از پنل زرین‌پال (کد پیگیری ' . $o->get_transaction_id() . ') آن را برگردانید.' );
		boutique_zp_alert( '💳 سفارش #' . boutique_fa_digits( $id ) . ' که لغو شد آنلاین پرداخت شده بود. ' . boutique_money( $rial / 10 ) . ' را از پنل زرین‌پال به مشتری برگردانید.' );
	} elseif ( 'cancelled' === $from && in_array( $to, [ 'processing', 'completed' ], true ) ) {
		// Cancelled by mistake and restored: this payment stays ours (an extra one still goes back).
		$list = array_diff_key( array_filter( (array) $o->get_meta( '_boutique_zp_refund' ), 'is_array' ), [ $o->get_transaction_id() => 1 ] );
		$list ? $o->update_meta_data( '_boutique_zp_refund', $list ) : $o->delete_meta_data( '_boutique_zp_refund' );
		$o->save_meta_data();
	}
	if ( ( 'on-hold' === $from || in_array( $to, [ 'cancelled', 'completed' ], true ) ) && $o->get_meta( '_boutique_zp_odd' ) ) { $o->delete_meta_data( '_boutique_zp_odd' ); $o->save_meta_data(); }   // the owner decided
}, 10, 4 );

/* ---------------------------------------------------- Giving the money back */

/** Which trip to the bank does this tracking code belong to? */
function boutique_zp_authority_of( WC_Order $o, $ref ) {
	foreach ( boutique_zp_attempts( $o ) as $authority => $a ) {
		if ( (string) $a['ref'] === (string) $ref ) { return (string) $authority; }
	}
	return '';
}

function boutique_zp_owed( WC_Order $o ) {
	return array_filter( (array) $o->get_meta( '_boutique_zp_refund' ), 'is_array' );
}

/** Change one payment on the "money to return" list; null takes it off. */
function boutique_zp_owed_set( WC_Order $o, $ref, $change ) {
	$list = boutique_zp_owed( $o );
	if ( null === $change ) { unset( $list[ $ref ] ); }
	elseif ( isset( $list[ $ref ] ) ) { $list[ $ref ] = $change + $list[ $ref ]; }
	$list ? $o->update_meta_data( '_boutique_zp_refund', $list ) : $o->delete_meta_data( '_boutique_zp_refund' );
	$o->save_meta_data();
}

/** Can Zarinpal still take (one of) this order's payments back by itself? Their clock may differ from ours; they have the last word. */
function boutique_zp_reversible( WC_Order $o ) {
	foreach ( boutique_zp_attempts( $o ) as $a ) {
		if ( 'paid' === $a['state'] && time() - ( $a['paid_at'] ?? $a['at'] ) < BOUTIQUE_ZP_REVERSE ) { return true; }
	}
	return false;
}

/** Asked Zarinpal to return money, and the answer never came? Then nobody may return it a second time yet. */
function boutique_zp_returning( WC_Order $o ) {
	foreach ( boutique_zp_owed( $o ) as $r ) {
		if ( ! empty( $r['asked'] ) && time() - $r['asked'] < BOUTIQUE_ZP_GIVE_UP ) { return true; }
	}
	return false;
}

/** True while the owner's «لغو و برگرداندن پول» is running. */
function boutique_zp_giving_back( $set = null ) {
	static $on = false;
	if ( null !== $set ) { $on = $set; }
	return $on;
}

/**
 * Return everything owed on this order through Zarinpal.
 *   done     all of it went back
 *   manual   a clear "no" (too late, the bank can't, IP not registered): she does it in the panel
 *   unclear  no answer; the cron job finds out, and until then the reminder says to wait
 */
function boutique_zp_reverse( $order_id ) {
	return boutique_zp_locked( $order_id, function () use ( $order_id ) {
		$o   = boutique_zp_fresh( $order_id );
		$all = [];
		$why = '';
		foreach ( $o ? boutique_zp_owed( $o ) : [] as $ref => $r ) {
			$authority = boutique_zp_authority_of( $o, $ref );
			$a         = $authority ? boutique_zp_attempts( $o )[ $authority ] : [];
			if ( ! $a || ( empty( $r['asked'] ) && time() - ( $a['paid_at'] ?? $a['at'] ) >= BOUTIQUE_ZP_REVERSE ) ) {
				$all[] = 'manual';
				$why   = $why ?: boutique_zp_reason( -63 );
				continue;
			}
			// Written down first: if we crash or time out right after this, we know money may be on its way.
			$before = ! empty( $r['asked'] );
			boutique_zp_owed_set( $o, $ref, [ 'asked' => time() ] );
			[ $code ] = boutique_zp_call( 'reverse', [ 'authority' => $authority ], 20 );
			$status   = '';
			if ( 100 !== $code ) {                                                       // refused, or no answer: what does Zarinpal have on record?
				[ $c, $data ] = boutique_zp_call( 'inquiry', [ 'authority' => $authority ], 10 );
				$status = 100 === $c ? strtoupper( (string) ( $data['status'] ?? '' ) ) : '';
			}
			$o = boutique_zp_fresh( $order_id );                                         // the calls took a while
			if ( ! $o ) { return 'unclear'; }
			if ( 100 === $code || 'REVERSED' === $status ) {
				boutique_zp_returned( $o, $ref, $authority );
				$o     = boutique_zp_fresh( $order_id );
				$all[] = 'done';
			} elseif ( $code < 0 && ! ( $before || -61 === $code ) || $code < 0 && in_array( $status, [ 'PAID', 'VERIFIED' ], true ) ) {
				boutique_zp_owed_set( $o, $ref, [ 'asked' => 0 ] );
				$all[] = 'manual';
				$why   = boutique_zp_reason( $code );
			} else {
				$all[] = 'unclear';
			}
		}
		if ( ! $all ) { return 'manual'; }                                               // never say "returned" when nothing was
		$result = in_array( 'unclear', $all, true ) ? 'unclear' : ( in_array( 'manual', $all, true ) ? 'manual' : 'done' );
		if ( 'manual' === $result ) {
			$o->add_order_note( "پول این سفارش خودکار برنگشت: {$why}. از پنل زرین‌پال آن را برگردانید." );
			boutique_zp_alert( '💳 پول سفارش #' . boutique_fa_digits( $order_id ) . " خودکار برنگشت: {$why}. لطفاً از پنل زرین‌پال آن را به مشتری برگردانید." );
		} elseif ( 'unclear' === $result ) {
			$o->add_order_note( 'زرین‌پال جواب نداد که پول برگشت یا نه. سایت هر ۵ دقیقه می‌پرسد؛ فعلاً پول را دستی برنگردانید.' );
		}
		return $result;
	} ) ?? 'unclear';
}

/** Zarinpal gave this payment back: off the list, and the order is «برگشت وجه» once nothing is owed. */
function boutique_zp_returned( WC_Order $o, $ref, $authority ) {
	$rial = boutique_zp_owed( $o )[ $ref ]['rial'] ?? 0;
	boutique_zp_put( $o, $authority, [ 'state' => 'returned' ] );
	boutique_zp_owed_set( $o, $ref, null );
	boutique_zp_log( "order {$o->get_id()}: reversed $authority, ref $ref" );
	$note = boutique_money( $rial / 10 ) . " از طریق زرین‌پال به کارت مشتری برگشت (کد پیگیری {$ref}).";
	$o->has_status( 'cancelled' ) && ! boutique_zp_owed( $o ) ? $o->update_status( 'refunded', $note ) : $o->add_order_note( $note );
}

/** The cron job: a refund we never got an answer about. */
function boutique_zp_reverse_check( $order_id ) {
	boutique_zp_locked( $order_id, function () use ( $order_id ) {
		$o = boutique_zp_fresh( $order_id );
		foreach ( $o ? boutique_zp_owed( $o ) : [] as $ref => $r ) {
			$authority = boutique_zp_authority_of( $o, $ref );
			if ( empty( $r['asked'] ) || ! $authority ) { continue; }
			[ $code, $data ] = boutique_zp_call( 'inquiry', [ 'authority' => $authority ], 10 );
			$status = 100 === $code ? strtoupper( (string) ( $data['status'] ?? '' ) ) : '';
			$o      = boutique_zp_fresh( $order_id );
			if ( ! $o ) { return; }
			if ( 'REVERSED' === $status ) {
				boutique_zp_returned( $o, $ref, $authority );
				$o = boutique_zp_fresh( $order_id );
			} elseif ( in_array( $status, [ 'PAID', 'VERIFIED' ], true ) && time() - $r['asked'] > 10 * MINUTE_IN_SECONDS ) {
				boutique_zp_owed_set( $o, $ref, [ 'asked' => 0 ] );                          // surely not on its way any more
				$o->add_order_note( 'پول این سفارش خودکار برنگشت. از پنل زرین‌پال آن را برگردانید.' );
				boutique_zp_alert( '💳 پول سفارش #' . boutique_fa_digits( $order_id ) . ' خودکار برنگشت. لطفاً از پنل زرین‌پال آن را به مشتری برگردانید.' );
			}
		}
	} );
}

/** The owner cancels a paid order: cancel it, then send the money back. Returns boutique_zp_reverse()'s result. */
function boutique_zp_cancel_and_return( WC_Order $o, $note ) {
	boutique_zp_giving_back( true );
	$o->update_status( 'cancelled', $note );                                           // puts the payment on the list
	boutique_zp_giving_back( false );
	return boutique_zp_reverse( $o->get_id() );
}

// Deleting an order whose payment result we're still waiting for: nobody would ask Zarinpal again.
$boutique_zp_gone = function ( $id ) {
	$o = 'shop_order' === get_post_type( $id ) || 'shop_order_placehold' === get_post_type( $id ) ? wc_get_order( $id ) : null;
	if ( $o instanceof WC_Order && boutique_zp_unsettled( $o ) ) {
		boutique_zp_alert( '🔴 سفارش #' . boutique_fa_digits( $id ) . ' حذف شد، ولی نتیجه پرداخت آنلاینش هنوز معلوم نبود. در پنل زرین‌پال ببینید پول رسیده یا نه.' );
	}
};
add_action( 'wp_trash_post', $boutique_zp_gone );
add_action( 'woocommerce_before_trash_order', $boutique_zp_gone );

/** Orders with money to return (or just how many). */
function boutique_zp_refunds_due( $count = false ) {
	$list = wc_get_orders( [ 'limit' => 30, 'type' => 'shop_order', 'status' => 'any', 'meta_key' => '_boutique_zp_refund', 'meta_compare' => 'EXISTS', 'return' => $count ? 'ids' : 'objects' ] );
	return $count ? count( $list ) : $list;
}

/** «آنلاین پرداخت شد ✓» instead of just the name of the method; '' for every other order. */
function boutique_zp_paid_chip( WC_Order $o ) {
	return BOUTIQUE_ZP_ID === $o->get_payment_method() && $o->get_date_paid() && ! $o->has_status( 'refunded' ) ? '<span class="b-state is-go">آنلاین پرداخت شد ✓</span>' : '';
}

/** «سفارش‌ها»: states the ordinary labels would get wrong. */
function boutique_zp_status_chip( WC_Order $o ) {
	if ( $o->get_meta( '_boutique_zp_refund' ) ) { return '<span class="b-state is-out">پول باید برگردد</span>'; }
	if ( $o->get_meta( '_boutique_zp_odd' ) ) { return '<span class="b-state is-out">پول رسیده، منتظر تصمیم شما</span>'; }
	return '';
}

/** Cancelling a paid order: says plainly that the money has to go back. False = not a paid online order. */
function boutique_zp_cancel_form( WC_Order $o ) {
	if ( ! boutique_zp_paid_chip( $o ) ) { return false; }
	boutique_step_form( $o, 'cancelled', 'لغو و برگرداندن پول', 'b-btn b-btn--quiet', false, 'مشتری ' . boutique_money( $o->get_total() ) . ' آنلاین پرداخت کرده. ' . ( boutique_zp_reversible( $o )
		? 'سفارش لغو می‌شود و این پول همین حالا خودکار به کارت مشتری برمی‌گردد. مطمئنید؟'
		: 'چون بیشتر از ۳۰ دقیقه گذشته، بعد از لغو باید خودتان این پول را از پنل زرین‌پال برگردانید. لغو شود؟' ) );
	return true;
}

/** «امروز», first of all: the money arrived but the order can't simply be sent. She calls the customer, then picks. */
add_action( 'boutique_today_top', function () {
	$orders = wc_get_orders( [ 'limit' => 30, 'type' => 'shop_order', 'status' => [ 'on-hold', 'processing' ], 'meta_key' => '_boutique_zp_odd', 'meta_compare' => 'EXISTS' ] );
	if ( ! $orders ) { return; }
	echo '<section class="b-panel" aria-labelledby="b-odd"><h2 id="b-odd">پول رسیده، ولی باید تصمیم بگیرید <span class="b-count">' . esc_html( boutique_fa_digits( count( $orders ) ) ) . '</span></h2>'
		. '<p class="b-hint">مشتری آنلاین پرداخت کرده، ولی مشکلی هست که زیر هر سفارش نوشته شده. اول با مشتری تماس بگیرید، بعد یکی را انتخاب کنید.</p>';
	foreach ( $orders as $o ) {
		echo '<article class="b-order">';
		boutique_order_line( $o );
		echo '<p><span class="b-chip b-chip--late">' . esc_html( $o->get_meta( '_boutique_zp_odd' ) ) . '</span></p><div class="b-order__actions">'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'boutique_zp_keep_' . $o->get_id(), '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="boutique_zp_keep"><input type="hidden" name="order_id" value="' . (int) $o->get_id() . '"><button type="submit" class="b-btn">لباس را دارم، آماده می‌کنم</button></form>';
		boutique_zp_cancel_form( $o );
		echo '</div></article>';
	}
	echo '</section>';
}, 5 );
add_action( 'admin_post_boutique_zp_keep', function () {
	$id = absint( $_POST['order_id'] ?? 0 );
	check_admin_referer( 'boutique_zp_keep_' . $id );
	if ( ! current_user_can( 'edit_shop_orders' ) ) { wp_die( 'دسترسی ندارید.' ); }
	$o = wc_get_order( $id );
	if ( $o && $o->get_meta( '_boutique_zp_odd' ) ) {
		$o->delete_meta_data( '_boutique_zp_odd' );
		$o->save_meta_data();
		$note = 'با مشتری هماهنگ شد؛ سفارش آماده می‌شود (ثبت توسط ' . wp_get_current_user()->display_name . ').';
		$o->has_status( 'on-hold' ) ? $o->update_status( 'processing', $note ) : $o->add_order_note( $note );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=boutique-today' ) );
	exit;
} );

/** «امروز»: refunds the owner still has to make, at the top until she says it's done. */
add_action( 'boutique_today_top', function () {
	$orders = boutique_zp_refunds_due();
	if ( ! $orders ) { return; }
	echo '<section class="b-panel" aria-labelledby="b-refund"><h2 id="b-refund">برگرداندن پول <span class="b-count">' . esc_html( boutique_fa_digits( count( $orders ) ) ) . '</span></h2>'
		. '<p class="b-hint">این مبلغ‌ها آنلاین پرداخت شده‌اند و باید به مشتری برگردند. در پنل زرین‌پال تراکنش را با کد پیگیری پیدا کنید و پول را برگردانید، بعد اینجا دکمه را بزنید.</p>';
	foreach ( $orders as $o ) {
		echo '<article class="b-order">';
		boutique_order_line( $o );
		$wait = boutique_zp_returning( $o );
		foreach ( boutique_zp_owed( $o ) as $ref => $r ) {
			echo '<p><span class="b-chip b-chip--late">' . esc_html( $r['why'] . '؛ ' . boutique_money( $r['rial'] / 10 ) . ' را برگردانید' ) . '</span> کد پیگیری: <bdi dir="ltr">' . esc_html( $ref ) . '</bdi></p>';
		}
		if ( $wait ) {                                                                 // a second refund by hand now could pay the customer twice
			echo '<p class="b-hint"><strong>زرین‌پال هنوز نگفته پول برگشت یا نه؛ فعلاً دستی برنگردانید.</strong> سایت هر ۵ دقیقه می‌پرسد و نتیجه همین‌جا می‌آید.</p></article>';
			continue;
		}
		echo '<div class="b-order__actions"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'پول را در پنل زرین‌پال برگردانده‌اید؟\')">'
			. wp_nonce_field( 'boutique_zp_refund_' . $o->get_id(), '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="boutique_zp_refund"><input type="hidden" name="order_id" value="' . (int) $o->get_id() . '"><button type="submit" class="b-btn">پول را برگرداندم</button></form></div></article>';
	}
	echo '</section>';
} );
add_action( 'admin_post_boutique_zp_refund', function () {
	$id = absint( $_POST['order_id'] ?? 0 );
	check_admin_referer( 'boutique_zp_refund_' . $id );
	if ( ! current_user_can( 'edit_shop_orders' ) ) { wp_die( 'دسترسی ندارید.' ); }
	$o = wc_get_order( $id );
	if ( $o && $o->get_meta( '_boutique_zp_refund' ) && ! boutique_zp_returning( $o ) ) {
		$o->delete_meta_data( '_boutique_zp_refund' );
		$o->save_meta_data();
		$note = 'پول برگردانده شد (ثبت توسط ' . wp_get_current_user()->display_name . ').';
		$o->has_status( 'cancelled' ) ? $o->update_status( 'refunded', $note ) : $o->add_order_note( $note );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=boutique-today' ) );
	exit;
} );

/** Order page in the admin: every trip to the bank, for when a customer calls. */
add_action( 'woocommerce_admin_order_data_after_billing_address', function ( $o ) {
	$all = $o instanceof WC_Order ? boutique_zp_attempts( $o ) : [];
	if ( ! $all ) { return; }
	$names = [ 'open' => 'نامشخص یا نیمه‌کاره', 'paid' => 'پرداخت شد', 'returned' => 'پول برگشت', 'refused' => 'پذیرفته نشد', 'dead' => 'پرداخت نشد', 'unknown' => 'در پنل زرین‌پال بررسی کنید' ];
	echo '<p><strong>پرداخت آنلاین (زرین‌پال):</strong></p>';
	foreach ( $all as $authority => $a ) {
		echo '<p>' . esc_html( wp_date( 'j F، H:i', $a['at'] ) . ' — ' . boutique_money( $a['rial'] / 10 ) . ' — ' . ( $names[ $a['state'] ] ?? $a['state'] ) )
			. ( $a['ref'] ? '<br>کد پیگیری: <bdi dir="ltr">' . esc_html( $a['ref'] ) . '</bdi>' : '' )
			. ( $a['card'] ? '<br>کارت: <bdi dir="ltr">' . esc_html( $a['card'] ) . '</bdi>' : '' )
			. '<br><small dir="ltr">' . esc_html( $authority ) . '</small></p>';
	}
} );

/* ------------------------------------------------ The checkout option */
add_filter( 'woocommerce_payment_gateways', function ( $list ) {
	require_once __DIR__ . '/zarinpal-gateway.php';                                    // here, because WooCommerce loads after this plugin
	array_unshift( $list, 'Boutique_Zarinpal_Gateway' );
	return $list;
} );
// First in the list, so it's the one already selected.
add_filter( 'woocommerce_available_payment_gateways', fn( $g ) => isset( $g[ BOUTIQUE_ZP_ID ] ) ? [ BOUTIQUE_ZP_ID => $g[ BOUTIQUE_ZP_ID ] ] + $g : $g, 20 );
