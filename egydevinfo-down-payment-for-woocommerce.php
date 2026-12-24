<?php
/**
 * Plugin Name: EgyDevInfo Down Payment for WooCommerce
 * Description: Implement a mandatory down payment (partial payment) system for WooCommerce with special focus on Cash on Delivery and Middle East payment gateways.
 * Version: 1.3.4
 * Author: EgyDevInfo.com - Egypt Web Developers
 * Author URI: https://www.egydevinfo.com
 * Text Domain: egydevinfo-down-payment-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 6.0
 * WC tested up to: 11.1
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WCDP
 */

// Prevent direct access to this file
defined( 'ABSPATH' ) || exit;

/**
 * Plugin constants
 */
define( 'WCDP_VERSION', '1.3.4' );
define( 'WCDP_PLUGIN_FILE', __FILE__ );
define( 'WCDP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCDP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WCDP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Main plugin class
 *
 * @class WCDP_Plugin
 */
final class WCDP_Plugin {

	/**
	 * Single instance of the class
	 *
	 * @var WCDP_Plugin
	 */
	private static $instance = null;

	/**
	 * Plugin loader instance
	 *
	 * @var WCDP_Loader
	 */
	public $loader;

	/**
	 * Admin settings instance
	 *
	 * @var WCDP_Admin_Settings
	 */
	public $admin_settings;

	/**
	 * Checkout handler instance
	 *
	 * @var WCDP_Checkout_Handler
	 */
	public $checkout_handler;

	/**
	 * Order handler instance
	 *
	 * @var WCDP_Order_Handler
	 */
	public $order_handler;

	/**
	 * Get the single instance of the class
	 *
	 * @return WCDP_Plugin
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// Check if WooCommerce is active
		add_action( 'plugins_loaded', array( $this, 'init_plugin' ), 11 );

		// Register activation hook
		register_activation_hook( __FILE__, array( $this, 'activate' ) );

		// Register deactivation hook
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );
	}

	/**
	 * Prevent cloning
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing
	 */
	public function __wakeup() {}

	/**
	 * Initialize the plugin
	 *
	 * @return void
	 */
	public function init_plugin() {
		// Check if WooCommerce is active
		if ( ! $this->is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			return;
		}

		// Check PHP version
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			add_action( 'admin_notices', array( $this, 'php_version_notice' ) );
			return;
		}

		// Include required files
		$this->includes();

		// Initialize classes
		$this->init_classes();

		// Declare HPOS compatibility
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
	}

	/**
	 * Check if WooCommerce is active
	 *
	 * @return bool
	 */
	private function is_woocommerce_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Show admin notice if WooCommerce is not active
	 *
	 * @return void
	 */
	public function woocommerce_missing_notice() {
		$message = sprintf(
			/* translators: %s: WooCommerce plugin name */
			esc_html__( 'EgyDevInfo Down Payment for WooCommerce requires %s to be installed and activated.', 'egydevinfo-down-payment-for-woocommerce' ),
			'<strong>WooCommerce</strong>'
		);
		printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $message ) );
	}

	/**
	 * Show admin notice for PHP version requirement
	 *
	 * @return void
	 */
	public function php_version_notice() {
		$message = sprintf(
			/* translators: %s: Required PHP version */
			esc_html__( 'EgyDevInfo Down Payment for WooCommerce requires PHP version %s or higher.', 'egydevinfo-down-payment-for-woocommerce' ),
			'7.4'
		);
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * Include required files
	 *
	 * @return void
	 */
	private function includes() {
		require_once WCDP_PLUGIN_DIR . 'includes/class-loader.php';
		require_once WCDP_PLUGIN_DIR . 'includes/class-admin-settings.php';
		require_once WCDP_PLUGIN_DIR . 'includes/class-checkout-handler.php';
		require_once WCDP_PLUGIN_DIR . 'includes/class-order-handler.php';
	}

	/**
	 * Initialize classes
	 *
	 * @return void
	 */
	private function init_classes() {
		$this->loader           = new WCDP_Loader();
		$this->admin_settings   = new WCDP_Admin_Settings();
		$this->checkout_handler = new WCDP_Checkout_Handler();
		$this->order_handler    = new WCDP_Order_Handler();
	}

	/**
	 * Declare High-Performance Order Storage (HPOS) compatibility
	 *
	 * @return void
	 */
	public function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}

	/**
	 * Plugin activation
	 *
	 * @return void
	 */
	public function activate() {
		// Set default options if not exists
		if ( false === get_option( 'wcdp_enabled' ) ) {
			update_option( 'wcdp_enabled', 'no' );
		}
		if ( false === get_option( 'wcdp_type' ) ) {
			update_option( 'wcdp_type', 'percentage' );
		}
		if ( false === get_option( 'wcdp_value' ) ) {
			update_option( 'wcdp_value', '50' );
		}
		if ( false === get_option( 'wcdp_allowed_gateways' ) ) {
			update_option( 'wcdp_allowed_gateways', array( 'cod' ) );
		}
	}

	/**
	 * Plugin deactivation
	 *
	 * @return void
	 */
	public function deactivate() {
		// Nothing to clean up on deactivation - no transients are used by this
		// plugin, and options are meant to persist across deactivate/reactivate.
	}

	/**
	 * Get plugin option with default value
	 *
	 * @param string $key     Option key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_option( $key, $default = '' ) {
		return get_option( 'wcdp_' . $key, $default );
	}

	/**
	 * Check if down payment is enabled
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return 'yes' === self::get_option( 'enabled', 'no' );
	}

	/**
	 * Get down payment type (percentage or fixed)
	 *
	 * @return string
	 */
	public static function get_type() {
		return self::get_option( 'type', 'percentage' );
	}

	/**
	 * Get down payment value
	 *
	 * @return float
	 */
	public static function get_value() {
		return floatval( self::get_option( 'value', 50 ) );
	}

	/**
	 * Get allowed payment gateways
	 *
	 * @return array
	 */
	public static function get_allowed_gateways() {
		$gateways = self::get_option( 'allowed_gateways', array( 'cod' ) );
		return is_array( $gateways ) ? $gateways : array( $gateways );
	}

	/**
	 * Check if a gateway is allowed for down payment
	 *
	 * @param string $gateway_id Gateway ID.
	 * @return bool
	 */
	public static function is_gateway_allowed( $gateway_id ) {
		$allowed_gateways = self::get_allowed_gateways();
		return in_array( $gateway_id, $allowed_gateways, true );
	}

	// ── Deposit Payment Methods ────────────────────────────────────────────

	/**
	 * Check if InstaPay deposit is enabled
	 *
	 * @return bool
	 */
	public static function is_instapay_enabled() {
		return 'yes' === self::get_option( 'instapay_enabled', 'no' );
	}

	/**
	 * Get InstaPay payment link
	 *
	 * @return string
	 */
	public static function get_instapay_link() {
		return esc_url_raw( self::get_option( 'instapay_link', '' ) );
	}

	/**
	 * Get WhatsApp number for InstaPay payment proof
	 *
	 * @return string Raw digits, e.g. 201068868923
	 */
	public static function get_instapay_whatsapp() {
		return preg_replace( '/\D/', '', self::get_option( 'instapay_whatsapp', '' ) );
	}

	/**
	 * Check if Wallet deposit is enabled
	 *
	 * @return bool
	 */
	public static function is_wallet_enabled() {
		return 'yes' === self::get_option( 'wallet_enabled', 'no' );
	}

	/**
	 * Get wallet provider name (e.g. "Vodafone Cash")
	 *
	 * @return string
	 */
	public static function get_wallet_provider() {
		return self::get_option( 'wallet_provider', '' );
	}

	/**
	 * Get wallet phone number
	 *
	 * @return string
	 */
	public static function get_wallet_number() {
		return self::get_option( 'wallet_number', '' );
	}

	/**
	 * Get WhatsApp number for wallet payment proof.
	 * Falls back to the InstaPay WhatsApp when the wallet-specific one is empty.
	 *
	 * @return string Raw digits, e.g. 201068868923
	 */
	public static function get_wallet_whatsapp() {
		$num = preg_replace( '/\D/', '', self::get_option( 'wallet_whatsapp', '' ) );
		if ( '' === $num ) {
			$num = self::get_instapay_whatsapp();
		}
		return $num;
	}

	/**
	 * Check whether at least one custom deposit payment method is enabled
	 *
	 * @return bool
	 */
	public static function has_custom_deposit_methods() {
		return self::is_instapay_enabled() || self::is_wallet_enabled();
	}
}

/**
 * Returns the main instance of WCDP_Plugin
 *
 * @return WCDP_Plugin
 */
function wcdp() {
	return WCDP_Plugin::instance();
}

// Initialize the plugin
wcdp();
