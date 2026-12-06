<?php
/**
 * Shop pages: fewer requests that skip the page cache.
 */

// WooCommerce's cart-fragments script asks the server for the mini cart on every page view, uncached.
// Visitors with an empty cart don't need it; once something is in the cart WooCommerce sets this cookie
// (pages are then built fresh, not from the cache, so the script comes back with them).
add_action( 'wp_enqueue_scripts', function () {
	$cart_page = function_exists( 'is_cart' ) && ( is_cart() || is_checkout() );
	if ( empty( $_COOKIE['woocommerce_items_in_cart'] ) && ! $cart_page ) {
		wp_dequeue_script( 'wc-cart-fragments' );
	}
}, 100 );

// WooCommerce "order attribution" (where a buyer came from): two scripts and cookies on every page.
// The shop doesn't use it.
add_filter( 'pre_option_woocommerce_feature_order_attribution_enabled', fn() => 'no' );
