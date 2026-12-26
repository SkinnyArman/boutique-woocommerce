<?php
/**
 * «پرداخت آنلاین» at checkout, and its settings (ووکامرس ← پیکربندی ← پرداخت‌ها). The money logic is in
 * zarinpal.php. Off until someone enters the merchant code and switches it on.
 */
defined( 'ABSPATH' ) || exit;

class Boutique_Zarinpal_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = BOUTIQUE_ZP_ID;
		$this->has_fields         = false;
		$this->method_title       = 'زرین‌پال';
		$this->method_description = boutique_zp_sandbox()
			? 'این یک کپی آزمایشی است: پرداخت‌ها به محیط تست زرین‌پال می‌روند و پول واقعی جابه‌جا نمی‌شود.'
			: 'پرداخت با همه کارت‌های بانکی. سفارش فقط بعد از تأیید زرین‌پال «پرداخت‌شده» می‌شود.';
		$this->icon               = BOUTIQUE_ADMIN_URL . 'assets/zarinpal.svg'; // our own copy: checkout loads nothing from other sites
		$this->order_button_text  = 'پرداخت';
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	public function init_form_fields() {
		$this->form_fields = [
			'enabled'     => [ 'title' => 'فعال', 'type' => 'checkbox', 'label' => 'نمایش «پرداخت آنلاین» در صفحه پرداخت', 'default' => 'no' ],
			'title'       => [ 'title' => 'نام برای مشتری', 'type' => 'text', 'default' => 'پرداخت آنلاین' ],
			'description' => [ 'title' => 'توضیح برای مشتری', 'type' => 'textarea', 'default' => 'با هر کارت بانکی، از درگاه امن زرین‌پال.' ],
			'merchant_id' => [ 'title' => 'مرچنت کد', 'type' => 'password', 'default' => '', 'description' => 'کد ۳۶ حرفی از پنل زرین‌پال.', 'custom_attributes' => [ 'autocomplete' => 'off', 'dir' => 'ltr' ] ],
		];
	}

	/** Refuse a mistyped code; keep the one that works. */
	public function validate_merchant_id_field( $key, $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value || boutique_zp_is_merchant( $value ) ) { return strtolower( $value ); }
		WC_Admin_Settings::add_error( 'مرچنت کد درست نیست (باید ۳۶ حرف باشد)؛ کد قبلی نگه داشته شد.' );
		return $this->get_option( 'merchant_id' );
	}

	/** After saving, ask Zarinpal something harmless (a fee calculation creates no payment) to prove the code works. */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		if ( ! boutique_zp_sandbox() && boutique_zp_merchant() ) {
			[ $code ] = boutique_zp_call( 'feeCalculation', [ 'amount' => 1000000, 'currency' => 'IRR' ] );
			100 === $code
				? WC_Admin_Settings::add_message( 'اتصال به زرین‌پال درست است.' )
				: WC_Admin_Settings::add_error( 'زرین‌پال این تنظیمات را نپذیرفت: ' . ( $code ? boutique_zp_reason( $code ) : 'اتصال برقرار نشد' ) . '.' );
		}
		return $saved;
	}

	public function needs_setup() { return ! boutique_zp_merchant(); }

	/** Hidden rather than broken: no code, an unknown currency, or an amount Zarinpal would refuse. */
	public function is_available() {
		if ( ! parent::is_available() || ! boutique_zp_merchant() ) { return false; }
		$per = [ 'IRT' => 10, 'IRR' => 1 ][ get_woocommerce_currency() ] ?? 0;
		if ( ! $per ) { return false; }
		$rial = (int) round( (float) $this->get_order_total() * $per );
		return 0 === $rial || ( $rial >= BOUTIQUE_ZP_MIN_RIAL && $rial <= BOUTIQUE_ZP_MAX_RIAL );
	}

	/** The mark beside the title, named «زرین‌پال» for screen readers (WooCommerce would repeat the title). */
	public function get_icon() {
		$img = '<img src="' . esc_url( $this->icon ) . '" alt="زرین‌پال" width="31" height="28">';
		return apply_filters( 'woocommerce_gateway_icon', $img, $this->id );
	}

	public function process_payment( $order_id ) {
		$r = boutique_zp_start( $order_id );
		if ( isset( $r['error'] ) ) {
			wc_add_notice( $r['error'], 'error' );
			return [ 'result' => 'failure' ];
		}
		return [ 'result' => 'success', 'redirect' => $r['go'] ?? $r['done'] ];
	}
}
