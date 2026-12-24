<?php
/**
 * Admin Settings Class
 *
 * Handles the WooCommerce Settings API integration for the plugin.
 * Settings are added under WooCommerce → Settings → Payments → Down Payment
 *
 * @package WCDP
 */

defined( 'ABSPATH' ) || exit;

/**
 * WCDP_Admin_Settings Class
 */
class WCDP_Admin_Settings {

	/**
	 * Settings section ID
	 *
	 * @var string
	 */
	private $id = 'wcdp_settings';

	/**
	 * Constructor
	 */
	public function __construct() {
		// Add settings section to WooCommerce Payments tab
		add_filter( 'woocommerce_get_sections_checkout', array( $this, 'add_settings_section' ) );

		// Add settings fields
		add_filter( 'woocommerce_get_settings_checkout', array( $this, 'get_settings' ), 10, 2 );

		// Save settings via WooCommerce hook (may not fire on WC 8.x+ React Payments UI)
		add_action( 'woocommerce_update_options_checkout_' . $this->id, array( $this, 'save_settings' ) );

		// Independent save handler — runs at admin_init priority 50, AFTER WooCommerce's
		// own admin_init save (priority 10). This guarantees all deposit method fields
		// are written to the DB even when the woocommerce_update_options_checkout_*
		// action is suppressed by the React-based Payments UI (WC 8.x+).
		add_action( 'admin_init', array( $this, 'maybe_save_deposit_method_settings' ), 50 );

		// Add settings link to plugins page
		add_filter( 'plugin_action_links_' . WCDP_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );

		// FIX: WooCommerce retired the classic PHP "Payments" settings page (the
		// one that rendered a section tab for each `woocommerce_get_sections_checkout`
		// entry) in favour of a new React-based Payments UI, which does not render
		// those custom sections at all - see woocommerce/woocommerce#55169. That
		// makes this settings page unreachable from WooCommerce's own settings
		// navigation, even though the page itself still works fine. Adding our own
		// WooCommerce submenu item sidesteps that entirely, since it's independent
		// of whatever WooCommerce's Payments UI does.
		add_action( 'admin_menu', array( $this, 'add_settings_menu_item' ) );
	}

	/**
	 * Add a "Down Payment" item under the WooCommerce dashboard menu that links
	 * straight to this plugin's settings section.
	 *
	 * @return void
	 */
	public function add_settings_menu_item() {
		add_submenu_page(
			'woocommerce',
			__( 'Down Payment', 'egydevinfo-down-payment-for-woocommerce' ),
			__( 'Down Payment', 'egydevinfo-down-payment-for-woocommerce' ),
			'manage_woocommerce',
			'wcdp-settings',
			array( $this, 'redirect_to_settings_page' )
		);
	}

	/**
	 * Callback for the submenu item above - just forwards to the real settings
	 * page instead of rendering its own duplicate page.
	 *
	 * @return void
	 */
	public function redirect_to_settings_page() {
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $this->id ) );
		exit;
	}

	/**
	 * Add settings section to WooCommerce Payments tab
	 *
	 * @param array $sections Existing sections.
	 * @return array
	 */
	public function add_settings_section( $sections ) {
		$sections[ $this->id ] = __( 'Down Payment', 'egydevinfo-down-payment-for-woocommerce' );
		return $sections;
	}

	/**
	 * Get settings fields
	 *
	 * @param array  $settings        Existing settings.
	 * @param string $current_section Current section ID.
	 * @return array
	 */
	public function get_settings( $settings, $current_section ) {
		// Only add our settings if we're on our section
		if ( $current_section !== $this->id ) {
			return $settings;
		}

		$down_payment_settings = array();

		// Section title
		$down_payment_settings[] = array(
			'title' => __( 'Down Payment Settings', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'  => __( 'Configure the mandatory down payment system for your store. The down payment amount will be charged online, and the remaining amount will be collected upon delivery.', 'egydevinfo-down-payment-for-woocommerce' ),
			'type'  => 'title',
			'id'    => 'wcdp_settings_title',
		);

		// Enable/Disable
		$down_payment_settings[] = array(
			'title'   => __( 'Enable Down Payment', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'    => __( 'Enable the down payment system', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'      => 'wcdp_enabled',
			'type'    => 'checkbox',
			'default' => 'no',
		);

		// Down payment type
		$down_payment_settings[] = array(
			'title'    => __( 'Down Payment Type', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'     => __( 'Choose whether the down payment is a percentage of the total or a fixed amount.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'       => 'wcdp_type',
			'type'     => 'select',
			'options'  => array(
				'percentage' => __( 'Percentage', 'egydevinfo-down-payment-for-woocommerce' ),
				'fixed'      => __( 'Fixed Amount', 'egydevinfo-down-payment-for-woocommerce' ),
			),
			'default'  => 'percentage',
			'desc_tip' => true,
		);

		// Down payment value
		$down_payment_settings[] = array(
			'title'             => __( 'Down Payment Value', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'              => __( 'Enter the down payment value. For percentage, enter a number between 1-100. For fixed amount, enter the amount in your store currency.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'                => 'wcdp_value',
			'type'              => 'number',
			'default'           => '50',
			'desc_tip'          => true,
			'custom_attributes' => array(
				'min'  => '1',
				'step' => '0.01',
			),
		);

		// Allowed payment gateways
		$down_payment_settings[] = array(
			'title'    => __( 'Allowed Payment Gateways', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'     => __( 'Select the payment gateways that should use the down payment system. Only selected gateways will charge the down payment amount.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'       => 'wcdp_allowed_gateways',
			'type'     => 'multiselect',
			'class'    => 'wc-enhanced-select wcdp-multiselect',
			'options'  => $this->get_available_gateways(),
			'default'  => array( 'cod' ),
			'desc_tip' => true,
		);

		// Section end
		$down_payment_settings[] = array(
			'type' => 'sectionend',
			'id'   => 'wcdp_settings_end',
		);

		// ── Deposit Payment Methods ──────────────────────────────────────────
		$down_payment_settings[] = array(
			'title' => __( 'Deposit Payment Methods', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'  => __( 'Configure how customers can pay the deposit when COD + partial payment is selected. All methods are disabled by default.', 'egydevinfo-down-payment-for-woocommerce' ),
			'type'  => 'title',
			'id'    => 'wcdp_deposit_methods_title',
		);

		// InstaPay
		$down_payment_settings[] = array(
			'title'   => __( 'Enable InstaPay', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'    => __( 'Show InstaPay as a deposit option on checkout', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'      => 'wcdp_instapay_enabled',
			'type'    => 'checkbox',
			'default' => 'no',
		);
		$down_payment_settings[] = array(
			'title'       => __( 'InstaPay Payment Link', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'        => __( 'Your InstaPay personal link (e.g. https://ipn.eg/S/username/instapay/xxxxx). Shown as a "Pay via InstaPay" button on checkout and the thank-you page.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'          => 'wcdp_instapay_link',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
			'placeholder' => 'https://ipn.eg/S/…',
		);
		$down_payment_settings[] = array(
			'title'       => __( 'WhatsApp for Payment Proof', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'        => __( 'International format without the + sign (e.g. 201068868923). Customers are directed here to send their payment screenshot after placing the order.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'          => 'wcdp_instapay_whatsapp',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
			'placeholder' => '201068868923',
		);

		// Wallet
		$down_payment_settings[] = array(
			'title'   => __( 'Enable Wallet Payment', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'    => __( 'Show a mobile-wallet option (Vodafone Cash, Orange Money, etc.) as a deposit method on checkout', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'      => 'wcdp_wallet_enabled',
			'type'    => 'checkbox',
			'default' => 'no',
		);
		$down_payment_settings[] = array(
			'title'       => __( 'Wallet Provider Name', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'        => __( 'Label shown to customers (e.g. Vodafone Cash, Orange Money, Etisalat Cash)', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'          => 'wcdp_wallet_provider',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
			'placeholder' => 'Vodafone Cash',
		);
		$down_payment_settings[] = array(
			'title'       => __( 'Wallet Phone Number', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'        => __( 'The mobile number customers send money to', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'          => 'wcdp_wallet_number',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
			'placeholder' => '01012345678',
		);
		$down_payment_settings[] = array(
			'title'       => __( 'WhatsApp for Wallet Proof', 'egydevinfo-down-payment-for-woocommerce' ),
			'desc'        => __( 'WhatsApp number for wallet payment proof. Leave empty to reuse the InstaPay WhatsApp number above.', 'egydevinfo-down-payment-for-woocommerce' ),
			'id'          => 'wcdp_wallet_whatsapp',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
			'placeholder' => '201068868923',
		);

		$down_payment_settings[] = array(
			'type' => 'sectionend',
			'id'   => 'wcdp_deposit_methods_end',
		);

		// Additional information section
		$down_payment_settings[] = array(
			'title' => __( 'How It Works', 'egydevinfo-down-payment-for-woocommerce' ),
			'type'  => 'title',
			'desc'  => $this->get_help_text(),
			'id'    => 'wcdp_help_section',
		);

		$down_payment_settings[] = array(
			'type' => 'sectionend',
			'id'   => 'wcdp_help_section_end',
		);

		return $down_payment_settings;
	}

	/**
	 * Get available payment gateways
	 *
	 * @return array
	 */
	private function get_available_gateways() {
		$gateways = array();

		// Get all registered payment gateways
		$available_gateways = WC()->payment_gateways()->payment_gateways();

		foreach ( $available_gateways as $gateway_id => $gateway ) {
			$gateways[ $gateway_id ] = $gateway->get_title();
		}

		return $gateways;
	}

	/**
	 * Get help text for settings page
	 *
	 * @return string
	 */
	private function get_help_text() {
		$help_text  = '<div class="wcdp-help-text">';
		$help_text .= '<ol>';
		$help_text .= '<li>' . esc_html__( 'Customer adds products to cart and proceeds to checkout.', 'egydevinfo-down-payment-for-woocommerce' ) . '</li>';
		$help_text .= '<li>' . esc_html__( 'If customer selects an allowed payment gateway, the cart total is replaced with the down payment amount.', 'egydevinfo-down-payment-for-woocommerce' ) . '</li>';
		$help_text .= '<li>' . esc_html__( 'Customer pays only the down payment amount online.', 'egydevinfo-down-payment-for-woocommerce' ) . '</li>';
		$help_text .= '<li>' . esc_html__( 'The remaining amount is shown in the order and will be collected upon delivery.', 'egydevinfo-down-payment-for-woocommerce' ) . '</li>';
		$help_text .= '<li>' . esc_html__( 'Order status is set to On-Hold or Processing (never auto-completed).', 'egydevinfo-down-payment-for-woocommerce' ) . '</li>';
		$help_text .= '</ol>';
		$help_text .= '<p><strong>' . esc_html__( 'Note:', 'egydevinfo-down-payment-for-woocommerce' ) . '</strong> ';
		$help_text .= esc_html__( 'The down payment is calculated from the total (products + shipping + tax).', 'egydevinfo-down-payment-for-woocommerce' );
		$help_text .= '</p>';
		$help_text .= '<div class="wcdp-gateway-warning" style="background: #fff3cd; border: 1px solid #ffc107; padding: 10px; margin-top: 15px; border-radius: 4px;">';
		$help_text .= '<strong style="color: #856404;">&#9888;&#65039; ' . esc_html__( 'Gateway Compatibility Warning:', 'egydevinfo-down-payment-for-woocommerce' ) . '</strong><br>';
		$help_text .= '<span style="color: #856404;">' . esc_html__( 'Some payment gateways may not support partial payments or modified order totals. Cash on Delivery (COD) and bank transfer gateways typically work best. If you experience issues with a specific gateway, please test thoroughly before enabling it for production use.', 'egydevinfo-down-payment-for-woocommerce' ) . '</span>';
		$help_text .= '</div>';
		$help_text .= '</div>';

		return $help_text;
	}

	/**
	 * Save settings
	 *
	 * NOTE: This does more than just re-save what WooCommerce's own settings API
	 * already saved. WooCommerce's WC_Admin_Settings::save_fields() runs first and
	 * persists these options generically - but it applies no floor to wcdp_value
	 * (the "min" attribute is HTML-only, trivially bypassed) and no whitelist check
	 * on wcdp_type. This method runs second and enforces both, which is why it has
	 * to stay even though it looks like duplicate work.
	 *
	 * @return void
	 */
	public function save_settings() {
		// Defense in depth: WooCommerce's own settings save flow already requires
		// manage_woocommerce before this action fires, but check again here too.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Verify nonce (WooCommerce handles this, but we add extra check)
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'woocommerce-settings' ) ) {
			return;
		}

		// Sanitize and save enabled
		$enabled = isset( $_POST['wcdp_enabled'] ) ? 'yes' : 'no';
		update_option( 'wcdp_enabled', $enabled );

		// Sanitize and save type
		$type = isset( $_POST['wcdp_type'] ) ? sanitize_text_field( wp_unslash( $_POST['wcdp_type'] ) ) : 'percentage';
		if ( ! in_array( $type, array( 'percentage', 'fixed' ), true ) ) {
			$type = 'percentage';
		}
		update_option( 'wcdp_type', $type );

		// Sanitize and save value
		$value = isset( $_POST['wcdp_value'] ) ? floatval( wp_unslash( $_POST['wcdp_value'] ) ) : 50;
		// SECURITY: A value of 0 (or less) makes the down payment amount 0, which
		// means WooCommerce sees the cart as needing no payment and lets the order
		// through unpaid. Floor at 0.01 so a mistyped/blank setting can't do that.
		if ( $value < 0.01 ) {
			$value = 0.01;
		}
		// For percentage, cap at 100
		if ( 'percentage' === $type && $value > 100 ) {
			$value = 100;
		}
		update_option( 'wcdp_value', $value );

		// Sanitize and save allowed gateways
		$allowed_gateways = array();
		if ( isset( $_POST['wcdp_allowed_gateways'] ) && is_array( $_POST['wcdp_allowed_gateways'] ) ) {
			$allowed_gateways = array_map( 'sanitize_text_field', wp_unslash( $_POST['wcdp_allowed_gateways'] ) );
		}
		update_option( 'wcdp_allowed_gateways', $allowed_gateways );

		// ── Deposit payment method fields ────────────────────────────────────
		// NOTE: WooCommerce's Payments tab is now a React UI, so WC_Admin_Settings::
		// save_fields() no longer runs for this section. Every field — including
		// checkboxes — must be explicitly saved here. Unchecked checkboxes are absent
		// from $_POST, so we default them to 'no'.

		// InstaPay enabled (checkbox)
		$instapay_enabled = isset( $_POST['wcdp_instapay_enabled'] ) ? 'yes' : 'no';
		update_option( 'wcdp_instapay_enabled', $instapay_enabled );

		// InstaPay payment link (URL)
		$instapay_link = isset( $_POST['wcdp_instapay_link'] )
			? esc_url_raw( wp_unslash( $_POST['wcdp_instapay_link'] ) )
			: '';
		update_option( 'wcdp_instapay_link', $instapay_link );

		// InstaPay WhatsApp number (digits only)
		$instapay_whatsapp = isset( $_POST['wcdp_instapay_whatsapp'] )
			? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcdp_instapay_whatsapp'] ) ) )
			: '';
		update_option( 'wcdp_instapay_whatsapp', $instapay_whatsapp );

		// Wallet enabled (checkbox)
		$wallet_enabled = isset( $_POST['wcdp_wallet_enabled'] ) ? 'yes' : 'no';
		update_option( 'wcdp_wallet_enabled', $wallet_enabled );

		// Wallet provider name (text)
		$wallet_provider = isset( $_POST['wcdp_wallet_provider'] )
			? sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_provider'] ) )
			: '';
		update_option( 'wcdp_wallet_provider', $wallet_provider );

		// Wallet phone number (text)
		$wallet_number = isset( $_POST['wcdp_wallet_number'] )
			? sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_number'] ) )
			: '';
		update_option( 'wcdp_wallet_number', $wallet_number );

		// Wallet WhatsApp number (digits only; blank = fallback to InstaPay WhatsApp)
		$wallet_whatsapp = isset( $_POST['wcdp_wallet_whatsapp'] )
			? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_whatsapp'] ) ) )
			: '';
		update_option( 'wcdp_wallet_whatsapp', $wallet_whatsapp );
	}

	/**
	 * Independent admin_init save handler for deposit method settings.
	 *
	 * Runs at priority 50 — after WooCommerce's own admin_init save at priority 10 —
	 * so this always fires, regardless of whether the woocommerce_update_options_*
	 * action chain is being suppressed by the React Payments UI introduced in WC 8.x.
	 *
	 * The guard conditions (POST, correct page/tab/section, capability, nonce) mirror
	 * what WooCommerce's own save does, so this is effectively a direct fallback.
	 *
	 * @return void
	 */
	public function maybe_save_deposit_method_settings() {
		// Only on form submissions.
		$request_method = isset( $_SERVER['REQUEST_METHOD'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			: '';
		if ( 'POST' !== $request_method ) {
			return;
		}

		// Only on our settings section.
		$page    = isset( $_GET['page'] )    ? sanitize_key( wp_unslash( $_GET['page'] ) )    : '';
		$tab     = isset( $_GET['tab'] )     ? sanitize_key( wp_unslash( $_GET['tab'] ) )     : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'wc-settings' !== $page || 'checkout' !== $tab || $this->id !== $section ) {
			return;
		}

		// Capability check.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Nonce check — dies on failure (same action WooCommerce uses).
		check_admin_referer( 'woocommerce-settings' );

		// ── Deposit payment method fields ────────────────────────────────────
		// Unchecked checkboxes are absent from $_POST, so default them to 'no'.

		update_option(
			'wcdp_instapay_enabled',
			isset( $_POST['wcdp_instapay_enabled'] ) ? 'yes' : 'no'
		);

		update_option(
			'wcdp_instapay_link',
			isset( $_POST['wcdp_instapay_link'] )
				? esc_url_raw( wp_unslash( $_POST['wcdp_instapay_link'] ) )
				: ''
		);

		update_option(
			'wcdp_instapay_whatsapp',
			isset( $_POST['wcdp_instapay_whatsapp'] )
				? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcdp_instapay_whatsapp'] ) ) )
				: ''
		);

		update_option(
			'wcdp_wallet_enabled',
			isset( $_POST['wcdp_wallet_enabled'] ) ? 'yes' : 'no'
		);

		update_option(
			'wcdp_wallet_provider',
			isset( $_POST['wcdp_wallet_provider'] )
				? sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_provider'] ) )
				: ''
		);

		update_option(
			'wcdp_wallet_number',
			isset( $_POST['wcdp_wallet_number'] )
				? sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_number'] ) )
				: ''
		);

		update_option(
			'wcdp_wallet_whatsapp',
			isset( $_POST['wcdp_wallet_whatsapp'] )
				? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcdp_wallet_whatsapp'] ) ) )
				: ''
		);
	}

	/**
	 * Add plugin action links
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wcdp_settings' ),
			esc_html__( 'Settings', 'egydevinfo-down-payment-for-woocommerce' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}
}
