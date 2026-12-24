<?php
/**
 * Plugin Loader Class
 *
 * Handles loading of assets (CSS, JS) for both frontend and admin.
 *
 * @package WCDP
 */

defined( 'ABSPATH' ) || exit;

/**
 * WCDP_Loader Class
 */
class WCDP_Loader {

	/**
	 * Constructor
	 */
	public function __construct() {
		// Enqueue frontend assets
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );

		// Enqueue admin assets
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Enqueue frontend CSS and JS
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		// Only load on checkout page
		if ( ! is_checkout() ) {
			return;
		}

		// Check if down payment is enabled
		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Enqueue main frontend CSS
		wp_enqueue_style(
			'wcdp-frontend',
			WCDP_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			WCDP_VERSION
		);

		// Enqueue RTL CSS if needed
		if ( is_rtl() ) {
			wp_enqueue_style(
				'wcdp-rtl',
				WCDP_PLUGIN_URL . 'assets/css/rtl.css',
				array( 'wcdp-frontend' ),
				WCDP_VERSION
			);
		}

		// Enqueue checkout JavaScript
		wp_enqueue_script(
			'wcdp-checkout',
			WCDP_PLUGIN_URL . 'assets/js/checkout.js',
			array( 'jquery', 'wc-checkout' ),
			WCDP_VERSION,
			true
		);

		// Localize script with settings
		// Note: no ajax_url/nonce here - the JS side has no AJAX calls of its own;
		// all recalculation goes through WooCommerce's own update_checkout flow.
		wp_localize_script(
			'wcdp-checkout',
			'wcdp_params',
			array(
				'allowed_gateways' => WCDP_Plugin::get_allowed_gateways(),
				'is_enabled'       => WCDP_Plugin::is_enabled(),
				'i18n'             => array(
					'down_payment'     => esc_html__( 'Down Payment', 'egydevinfo-down-payment-for-woocommerce' ),
					'remaining_amount' => esc_html__( 'Remaining on Delivery', 'egydevinfo-down-payment-for-woocommerce' ),
					'order_total'      => esc_html__( 'Order Total', 'egydevinfo-down-payment-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Enqueue admin CSS and JS
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		// --- WooCommerce settings page (Down Payment section) ---
		if ( 'woocommerce_page_wc-settings' === $hook ) {
			// Check if we're on the payments tab / our section
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';

			if ( 'checkout' === $tab && 'wcdp_settings' === $section ) {
				// Enqueue Select2 for multi-select (WooCommerce includes this)
				wp_enqueue_style( 'select2' );
				wp_enqueue_script( 'select2' );

				// Add inline CSS for admin settings
				$inline_css = '
					.wcdp-settings-section {
						margin-bottom: 20px;
					}
					.wcdp-settings-section .description {
						font-style: italic;
						color: #666;
					}
					.form-table .wcdp-multiselect {
						min-width: 350px;
						width: 100%;
						max-width: 500px;
					}
				';
				wp_add_inline_style( 'woocommerce_admin_styles', $inline_css );

				// Initialize Select2 for gateway selection
				$inline_js = "
					jQuery(function($) {
						$('#wcdp_allowed_gateways').select2({
							placeholder: '" . esc_js( __( 'Select payment gateways', 'egydevinfo-down-payment-for-woocommerce' ) ) . "',
							allowClear: true,
							width: '100%'
						});
					});
				";
				wp_add_inline_script( 'select2', $inline_js );
			}
		}

		// --- Order edit pages (legacy post.php and HPOS wc-orders) ---
		// Inject the admin order meta box CSS here instead of using a raw <style> tag
		// inside the display callback.
		$is_order_edit = ( 'post.php' === $hook || 'woocommerce_page_wc-orders' === $hook );
		if ( $is_order_edit ) {
			$admin_order_css = '
				.wcdp-admin-order-meta {
					background: #f8f8f8;
					padding: 15px;
					margin-top: 15px;
					border: 1px solid #ddd;
					border-radius: 4px;
				}
				.wcdp-admin-order-meta h3 {
					margin: 0 0 10px;
					padding: 0;
					font-size: 14px;
				}
				.wcdp-payment-table {
					width: 100%;
				}
				.wcdp-payment-table td {
					padding: 5px 0;
				}
			';
			// wp-admin is always enqueued in the admin area.
			wp_add_inline_style( 'wp-admin', $admin_order_css );
		}
	}

	/**
	 * Get asset URL with version
	 *
	 * @param string $path Relative path to asset.
	 * @return string
	 */
	public static function get_asset_url( $path ) {
		return WCDP_PLUGIN_URL . $path . '?ver=' . WCDP_VERSION;
	}
}
