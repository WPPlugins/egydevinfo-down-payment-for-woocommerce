<?php
/**
 * Checkout Handler Class
 *
 * Handles the cart total modification and checkout display for down payments.
 * This is the CORE logic that replaces cart totals during checkout.
 *
 * IMPORTANT: Uses ONLY woocommerce_calculated_total filter for total replacement.
 * This avoids double calculation issues and infinite loops.
 *
 * @package WCDP
 */

defined( 'ABSPATH' ) || exit;

/**
 * WCDP_Checkout_Handler Class
 */
class WCDP_Checkout_Handler {

	/**
	 * Flag to prevent infinite loops during calculation
	 *
	 * @var bool
	 */
	private $is_calculating = false;

	/**
	 * Constructor
	 */
	public function __construct() {
		// Only initialize if down payment is enabled
		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Inform the store owner that this page is being auto-switched (see below).
		add_action( 'admin_notices', array( $this, 'maybe_show_block_checkout_notice' ) );

		// FIX: Every hook this plugin relies on (woocommerce_review_order_before_payment,
		// woocommerce_calculated_total, woocommerce_checkout_update_order_review, …)
		// only fires inside the classic [woocommerce_checkout] shortcode template —
		// none of them exist in the WooCommerce Checkout block's React/Store-API
		// rendering path. Rather than reimplement the whole feature against the
		// Blocks Store API (which only supports select/text/checkbox fields, not the
		// radio-card UI, and has no reliable live "gateway changed" recalculation),
		// intercept the block BEFORE it renders and substitute the classic shortcode
		// output instead. pre_render_block fires before the block's own render
		// callback runs, so this also prevents the block's JS/CSS from being
		// needlessly enqueued. This makes the down payment feature work on a Blocks
		// checkout automatically, with zero site-owner steps, using the exact same
		// tested classic-checkout code path as everywhere else.
		add_filter( 'pre_render_block', array( $this, 'maybe_replace_checkout_block' ), 10, 2 );

		// SINGLE HOOK for total modification - woocommerce_calculated_total
		// This runs AFTER all cart calculations are complete, making it safe to modify
		// DO NOT use woocommerce_cart_calculate_fees as it causes double calculation
		add_filter( 'woocommerce_calculated_total', array( $this, 'filter_calculated_total' ), 999, 2 );

		// Display payment breakdown on checkout
		add_action( 'woocommerce_review_order_after_order_total', array( $this, 'display_payment_breakdown' ) );

		// Display informational notice on cart page
		add_action( 'woocommerce_cart_totals_after_order_total', array( $this, 'display_cart_payment_breakdown' ) );

		// Ensure recalculation when payment method changes
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'update_order_review' ) );

		// Display payment choice radio buttons on checkout (before payment methods)
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'display_payment_choice' ) );

		// Handle payment choice in order review update
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'update_payment_choice' ), 5 );

		// Store COD deposit mode flag in session for order processing
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'update_cod_deposit_mode' ), 6 );

		// Display deposit payment method selection for COD orders
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'display_deposit_payment_methods' ), 15 );

		// Handle deposit payment method selection in order review
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'update_deposit_payment_method' ), 7 );

		// Override payment processing for COD deposit orders
		add_action( 'woocommerce_checkout_create_order', array( $this, 'handle_cod_deposit_order_creation' ), 5, 2 );

		// FIX: Override the main "Order Total" row HTML to show the REAL total,
		// not the down payment amount that WooCommerce currently has in its cart.
		add_filter( 'woocommerce_cart_totals_order_total_html', array( $this, 'filter_order_total_html' ) );

		// FIX: WooCommerce only fires 'woocommerce_review_order_before_payment' on the
		// initial non-AJAX page load. Registering explicit fragments keeps both blocks
		// in sync on every AJAX checkout update.
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'add_order_review_fragments' ) );
	}

	/**
	 * Provide fresh HTML for the payment-choice and deposit-method blocks on every
	 * AJAX checkout update (gateway change, address change, coupon, shipping, etc).
	 *
	 * @param array $fragments Existing fragments keyed by CSS selector.
	 * @return array
	 */
	public function add_order_review_fragments( $fragments ) {
		if ( ! WCDP_Plugin::is_enabled() ) {
			return $fragments;
		}

		ob_start();
		$this->display_payment_choice();
		$choice_html = ob_get_clean();
		// Keep the container in the DOM (hidden) even when nothing should show,
		// so the selector still matches on the next fragment swap.
		$fragments['#wcdp-payment-choice'] = '' !== $choice_html
			? $choice_html
			: '<div id="wcdp-payment-choice" class="wcdp-payment-choice" style="display:none;"></div>';

		ob_start();
		$this->display_deposit_payment_methods();
		$deposit_html = ob_get_clean();
		$fragments['#wcdp-deposit-payment-methods'] = '' !== $deposit_html
			? $deposit_html
			: '<div id="wcdp-deposit-payment-methods" class="wcdp-deposit-payment-methods" style="display:none;"></div>';

		return $fragments;
	}

	/**
	 * Intercept the WooCommerce Checkout block BEFORE it renders and substitute
	 * the classic [woocommerce_checkout] shortcode output instead.
	 *
	 * WHY: none of the classic checkout template hooks this plugin depends on
	 * (woocommerce_review_order_before_payment, woocommerce_calculated_total,
	 * woocommerce_checkout_update_order_review, woocommerce_update_order_review_fragments,
	 * …) exist in the Blocks checkout's React/Store-API rendering path — it is an
	 * entirely different system. Reimplementing the feature against the Store API
	 * would mean: (a) the "Additional Checkout Fields" API only supports select/
	 * text/checkbox inputs, not the current radio-card UI, (b) no reliable way to
	 * detect "customer is paying with COD" before order submission the way the
	 * classic AJAX flow does, and (c) no ability to test the resulting React
	 * behavior outside a live browser. Forcing the classic shortcode to render
	 * instead reuses the exact same tested code path used everywhere else in this
	 * plugin, with no new hooks and no JS rewrite.
	 *
	 * pre_render_block fires before the block's own render_callback executes, so
	 * returning a string here also prevents the Checkout block's own scripts/
	 * styles from being enqueued at all — no leftover React assets competing with
	 * the classic checkout.js on the page.
	 *
	 * Scope: only the Checkout block. The Cart block is left untouched — its only
	 * down-payment-related output is an informational notice, not core
	 * functionality, so swapping the whole Cart page isn't worth the blast radius.
	 *
	 * @param string|null $pre_render   Default null; a non-null return short-circuits the block's own rendering.
	 * @param array       $parsed_block The block being rendered, as parsed from post content.
	 * @return string|null
	 */
	public function maybe_replace_checkout_block( $pre_render, $parsed_block ) {
		// Someone else already decided how to render this block — don't override.
		if ( null !== $pre_render ) {
			return $pre_render;
		}

		if ( ! isset( $parsed_block['blockName'] ) || 'woocommerce/checkout' !== $parsed_block['blockName'] ) {
			return $pre_render;
		}

		if ( ! WCDP_Plugin::is_enabled() ) {
			return $pre_render;
		}

		// Never touch block-editor previews or REST block-renderer requests —
		// only replace the block on an actual frontend checkout page view.
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $pre_render;
		}

		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return $pre_render;
		}

		// Leave checkout endpoints (order-received/thank-you, order-pay, add-payment-method)
		// alone — only the base checkout form itself needs the classic template.
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
			return $pre_render;
		}

		if ( ! function_exists( 'do_shortcode' ) ) {
			return $pre_render;
		}

		return do_shortcode( '[woocommerce_checkout]' );
	}

	/**
	 * Let the store owner know their Checkout page uses the WooCommerce
	 * block-based checkout, and that this plugin automatically renders the
	 * classic checkout there instead (see maybe_replace_checkout_block()) while
	 * Down Payment is enabled — informational, not something they need to fix.
	 *
	 * @return void
	 */
	public function maybe_show_block_checkout_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Keep this notice off the general dashboard and other unrelated admin
		// screens (guideline 11 — don't hijack the dashboard) — only show it
		// on the WooCommerce settings screens and the Plugins list, where a
		// store owner would actually look for it.
		if ( function_exists( 'get_current_screen' ) ) {
			$screen    = get_current_screen();
			$screen_id = $screen ? $screen->id : '';
			if ( ! in_array( $screen_id, array( 'woocommerce_page_wc-settings', 'plugins' ), true ) ) {
				return;
			}
		}

		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return;
		}

		$checkout_page_id = wc_get_page_id( 'checkout' );
		if ( $checkout_page_id <= 0 ) {
			return;
		}

		$content = get_post_field( 'post_content', $checkout_page_id );
		if ( ! is_string( $content ) || '' === $content ) {
			return;
		}

		// Classic checkout: contains the shortcode (possibly inside a Shortcode
		// block or Classic Editor content) — nothing to mention.
		if ( false !== strpos( $content, '[woocommerce_checkout' ) ) {
			return;
		}

		// Block-based checkout: the page contains the Checkout block.
		if ( false === strpos( $content, 'wp:woocommerce/checkout' ) ) {
			// Neither pattern found — page may be built some other way
			// (page builder shortcode wrapper, etc.). Don't guess; stay silent.
			return;
		}

		?>
		<div class="notice notice-info is-dismissible">
			<p>
				<strong><?php esc_html_e( 'EgyDevInfo Down Payment for WooCommerce', 'egydevinfo-down-payment-for-woocommerce' ); ?>:</strong>
				<?php esc_html_e( 'Your Checkout page uses the WooCommerce block-based checkout. Since that checkout type does not support down payments, this plugin automatically displays the classic checkout layout on that page instead, for as long as Down Payment is enabled. No action is needed.', 'egydevinfo-down-payment-for-woocommerce' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Filter the main "Order Total" HTML shown in the checkout review table.
	 *
	 * Because filter_calculated_total replaces the cart total with the down
	 * payment amount, WooCommerce displays that reduced figure in the big
	 * "Order Total" row. This filter restores the display to the original
	 * order total so customers see the real cost of their order.
	 *
	 * The actual charge is still the down payment — this is display only.
	 *
	 * @param string $html Original HTML generated by WooCommerce.
	 * @return string Corrected HTML showing the real order total.
	 */
	public function filter_order_total_html( $html ) {
		// Only act on checkout, not on the cart page
		if ( ! is_checkout() && ! $this->is_checkout_ajax() ) {
			return $html;
		}

		// Only override when down payment is active
		if ( ! WC()->session || ! WC()->session->get( 'wcdp_display_active' ) ) {
			return $html;
		}

		// Don't override when customer chose full payment
		$payment_choice = $this->get_payment_choice();
		if ( 'full' === $payment_choice ) {
			return $html;
		}

		$original_total = (float) WC()->session->get( 'wcdp_display_original_total', 0 );
		if ( $original_total <= 0 ) {
			return $html;
		}

		// Return the same markup WooCommerce uses, but with the real total
		return '<strong>' . wc_price( $original_total ) . '</strong>';
	}

	/**
	 * Filter the cart total to the down payment amount.
	 *
	 * This is the ONLY hook that modifies the cart total.
	 * It fires after all WooCommerce calculations are complete, making it safe to modify.
	 *
	 * IMPORTANT: This is the single source of truth for down payment calculation.
	 * Session data is used ONLY for display purposes, not as source of truth.
	 *
	 * Checks payment choice - if 'full' is selected, bypasses all down payment logic.
	 *
	 * @param float   $total Cart total.
	 * @param WC_Cart $cart  Cart object.
	 * @return float Modified total (down payment amount) or original total.
	 */
	public function filter_calculated_total( $total, $cart ) {
		// Prevent recursion
		if ( $this->is_calculating ) {
			return $total;
		}

		// Only run on checkout or during AJAX checkout updates
		if ( ! is_checkout() && ! $this->is_checkout_ajax() ) {
			$this->clear_session_data();
			return $total;
		}

		// Check if down payment is enabled
		if ( ! WCDP_Plugin::is_enabled() ) {
			return $total;
		}

		// Get currently selected payment method (prioritize session over POST)
		$chosen_gateway = $this->get_chosen_payment_method();

		// Check for COD deposit mode - in this mode, we process the down payment
		// even though the selected gateway might not be in the "allowed" list
		$is_cod_deposit_mode = $this->is_session_cod_deposit_mode();

		// Check if current payment method is allowed OR if we're in COD deposit mode
		if ( ! $is_cod_deposit_mode ) {
			if ( ! $chosen_gateway || ! WCDP_Plugin::is_gateway_allowed( $chosen_gateway ) ) {
				$this->clear_session_data();
				return $total;
			}
		}

		// Check if customer chose FULL payment - bypass all down payment logic
		$payment_choice = $this->get_payment_choice();
		if ( 'full' === $payment_choice && $this->is_full_payment_allowed( $chosen_gateway ) ) {
			$this->clear_session_data();
			// Store that full payment is active (for display purposes)
			if ( WC()->session ) {
				WC()->session->set( 'wcdp_payment_choice', 'full' );
			}
			return $total; // Return original total - no modification
		}

		$this->is_calculating = true;

		// Calculate down payment amount from original total
		$down_payment = $this->calculate_down_payment_amount( $total );

		// Ensure down payment doesn't exceed total
		if ( $down_payment > $total ) {
			$down_payment = $total;
		}

		// SECURITY: A zero (or negative, from a bad stored option) down payment
		// would make WooCommerce treat the order as needing no payment at all.
		// Fall back to the untouched original total rather than let that through.
		if ( $down_payment <= 0 ) {
			$this->is_calculating = false;
			$this->clear_session_data();
			return $total;
		}

		// Calculate remaining amount
		$remaining = $total - $down_payment;

		// Store in session for DISPLAY PURPOSES ONLY
		// The actual values will be recalculated at order creation
		if ( WC()->session ) {
			WC()->session->set( 'wcdp_display_original_total', $total );
			WC()->session->set( 'wcdp_display_down_payment', $down_payment );
			WC()->session->set( 'wcdp_display_remaining', $remaining );
			WC()->session->set( 'wcdp_display_active', true );
			WC()->session->set( 'wcdp_payment_choice', 'partial' );
		}

		$this->is_calculating = false;

		// Return the down payment amount as the new cart total
		return $down_payment;
	}

	/**
	 * Check if current request is a checkout AJAX request
	 *
	 * @return bool
	 */
	private function is_checkout_ajax() {
		if ( ! wp_doing_ajax() ) {
			return false;
		}

		// Check for WooCommerce checkout AJAX actions
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_REQUEST['wc-ajax'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['wc-ajax'] ) ) : '';

		$checkout_actions = array(
			'update_order_review',
			'checkout',
			'apply_coupon',
			'remove_coupon',
			'update_shipping_method',
		);

		return in_array( $action, $checkout_actions, true );
	}

	/**
	 * Parse the serialized checkout form data WooCommerce passes to several
	 * 'woocommerce_checkout_update_order_review' callbacks.
	 *
	 * @param mixed $post_data Serialized POST data, expected to be a string.
	 * @return array Parsed data, or an empty array if $post_data wasn't a string.
	 */
	private function parse_checkout_post_data( $post_data ) {
		$data = array();
		if ( is_string( $post_data ) ) {
			parse_str( $post_data, $data );
		}
		return $data;
	}

	/**
	 * Calculate the down payment amount based on settings
	 *
	 * Delegates to calculate_down_payment_for_total() as the authoritative calculator.
	 *
	 * @param float $total Original order total.
	 * @return float Down payment amount.
	 */
	private function calculate_down_payment_amount( $total ) {
		$calculation = self::calculate_down_payment_for_total( $total );
		return $calculation['down_payment'];
	}

	/**
	 * Get the currently chosen payment method
	 *
	 * Priority: Session > POST > Default gateway
	 * Session is most reliable as WooCommerce updates it during checkout.
	 *
	 * @return string|null
	 */
	private function get_chosen_payment_method() {
		// Priority 1: Check WooCommerce session (most reliable)
		if ( WC()->session ) {
			$chosen = WC()->session->get( 'chosen_payment_method' );
			if ( ! empty( $chosen ) ) {
				return $chosen;
			}
		}

		// Priority 2: Check POST data during AJAX update
		// Note: WooCommerce handles nonce verification for checkout AJAX
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['payment_method'] ) && ! empty( $_POST['payment_method'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			return sanitize_text_field( wp_unslash( $_POST['payment_method'] ) );
		}

		// Priority 3: Check in order review data
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['post_data'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			parse_str( sanitize_text_field( wp_unslash( $_POST['post_data'] ) ), $post_data );
			if ( ! empty( $post_data['payment_method'] ) ) {
				return sanitize_text_field( $post_data['payment_method'] );
			}
		}

		// Priority 4: Fall back to the first available gateway.
		// This mirrors WooCommerce's own WC_Payment_Gateways::set_current_gateway(),
		// which does the same thing when no session value exists yet.
		if ( is_checkout() || $this->is_checkout_ajax() ) {
			$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
			if ( ! empty( $available_gateways ) ) {
				return key( $available_gateways );
			}
		}

		return null;
	}

	/**
	 * Clear session display data
	 *
	 * Clears the temporary display values from session. These are only used for
	 * display, not as source of truth.
	 *
	 * @param bool $full When true, also clears the user's payment choice and COD
	 *                   deposit state. Used by WCDP_Order_Handler once an order has
	 *                   actually been placed. Mid-checkout callers should leave this
	 *                   false so the customer's selection survives totals recalculation.
	 * @return void
	 */
	public function clear_session_data( $full = false ) {
		if ( ! WC()->session ) {
			return;
		}

		WC()->session->set( 'wcdp_display_active', false );
		WC()->session->set( 'wcdp_display_original_total', null );
		WC()->session->set( 'wcdp_display_down_payment', null );
		WC()->session->set( 'wcdp_display_remaining', null );

		if ( $full ) {
			WC()->session->set( 'wcdp_payment_choice', null );
			WC()->session->set( 'wcdp_cod_deposit_mode', false );
			WC()->session->set( 'wcdp_original_payment_method', '' );
		}
	}

	/**
	 * Display payment breakdown on checkout review order
	 *
	 * This shows the customer:
	 * - Original order total
	 * - Down payment amount (what they pay now)
	 * - Remaining amount (what they pay on delivery)
	 *
	 * Note: Uses session display data which is set during filter_calculated_total.
	 * This is for display only - actual values are recalculated at order creation.
	 *
	 * Only displays when partial payment is selected.
	 *
	 * @return void
	 */
	public function display_payment_breakdown() {
		// Check if down payment display is active
		if ( ! WC()->session || ! WC()->session->get( 'wcdp_display_active' ) ) {
			return;
		}

		// Don't show breakdown if full payment is selected
		$payment_choice = $this->get_payment_choice();
		if ( 'full' === $payment_choice ) {
			return;
		}

		$original_total = WC()->session->get( 'wcdp_display_original_total', 0 );
		$down_payment   = WC()->session->get( 'wcdp_display_down_payment', 0 );
		$remaining      = WC()->session->get( 'wcdp_display_remaining', 0 );

		if ( $original_total <= 0 ) {
			return;
		}

		// Get down payment type for display
		$type  = WCDP_Plugin::get_type();
		$value = WCDP_Plugin::get_value();

		$type_label = ( 'percentage' === $type )
			? sprintf( '%s%%', $value )
			: wc_price( $value );

		?>
		<tr class="wcdp-breakdown">
			<td colspan="2" style="padding:0;border:0;">
				<div class="wcdp-breakdown-card">

					<div class="wcdp-breakdown-header">
						<h3><?php esc_html_e( 'Payment Summary', 'egydevinfo-down-payment-for-woocommerce' ); ?></h3>
					</div>

					<ul class="wcdp-breakdown-list">

						<li class="wcdp-breakdown-item wcdp-original-total-item">
							<span class="wcdp-breakdown-label">
								<?php esc_html_e( 'Order Total', 'egydevinfo-down-payment-for-woocommerce' ); ?>
							</span>
							<span class="wcdp-breakdown-value">
								<?php echo wp_kses_post( wc_price( $original_total ) ); ?>
							</span>
						</li>

						<li class="wcdp-breakdown-item wcdp-down-payment-item">
							<span class="wcdp-breakdown-label">
								<?php esc_html_e( 'Down Payment', 'egydevinfo-down-payment-for-woocommerce' ); ?>
								<small class="wcdp-payment-type">(<?php echo esc_html( $type_label ); ?>)</small>
							</span>
							<span class="wcdp-breakdown-value">
								<?php echo wp_kses_post( wc_price( $down_payment ) ); ?>
							</span>
						</li>

						<li class="wcdp-breakdown-item wcdp-remaining-item">
							<span class="wcdp-breakdown-label">
								<?php esc_html_e( 'Remaining on Delivery', 'egydevinfo-down-payment-for-woocommerce' ); ?>
							</span>
							<span class="wcdp-breakdown-value">
								<?php echo wp_kses_post( wc_price( $remaining ) ); ?>
							</span>
						</li>

					</ul>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Display payment breakdown on cart totals (if viewing cart)
	 *
	 * @return void
	 */
	public function display_cart_payment_breakdown() {
		// Only show on cart page if down payment would apply
		if ( ! is_cart() ) {
			return;
		}

		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Show informational message about down payment on cart
		$allowed_gateways = WCDP_Plugin::get_allowed_gateways();
		if ( empty( $allowed_gateways ) ) {
			return;
		}

		$gateway_names = array();
		$all_gateways  = WC()->payment_gateways()->payment_gateways();

		foreach ( $allowed_gateways as $gateway_id ) {
			if ( isset( $all_gateways[ $gateway_id ] ) ) {
				$gateway_names[] = $all_gateways[ $gateway_id ]->get_title();
			}
		}

		if ( empty( $gateway_names ) ) {
			return;
		}

		?>
		<tr class="wcdp-cart-notice">
			<th colspan="2">
				<div class="wcdp-info-notice">
					<?php
					printf(
						/* translators: %s: List of payment gateway names */
						esc_html__( 'Note: Down payment applies when using: %s', 'egydevinfo-down-payment-for-woocommerce' ),
						esc_html( implode( ', ', $gateway_names ) )
					);
					?>
				</div>
			</th>
		</tr>
		<?php
	}

	/**
	 * Handle order review update (when payment method changes)
	 *
	 * @param string $post_data Posted data from checkout form.
	 * @return void
	 */
	public function update_order_review( $post_data ) {
		// SECURITY: parse_str() requires a string. WC_AJAX::update_order_review()
		// always passes one, but other code can trigger this action with anything,
		// and on PHP 8 a non-string argument here throws a fatal TypeError.
		if ( ! WC()->session || ! is_string( $post_data ) ) {
			return;
		}

		$data = $this->parse_checkout_post_data( $post_data );

		// Update chosen payment method in session
		if ( isset( $data['payment_method'] ) ) {
			WC()->session->set( 'chosen_payment_method', sanitize_text_field( $data['payment_method'] ) );

			// Trigger cart recalculation
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Get current down payment display data
	 *
	 * Note: This returns DISPLAY data from session, not the final calculated values.
	 * For order processing, use WCDP_Order_Handler::calculate_order_down_payment()
	 *
	 * @return array
	 */
	public static function get_current_down_payment_data() {
		if ( ! WC()->session ) {
			return array(
				'active'         => false,
				'original_total' => 0,
				'down_payment'   => 0,
				'remaining'      => 0,
				'payment_choice' => 'partial',
			);
		}

		return array(
			'active'         => WC()->session->get( 'wcdp_display_active', false ),
			'original_total' => WC()->session->get( 'wcdp_display_original_total', 0 ),
			'down_payment'   => WC()->session->get( 'wcdp_display_down_payment', 0 ),
			'remaining'      => WC()->session->get( 'wcdp_display_remaining', 0 ),
			'payment_choice' => WC()->session->get( 'wcdp_payment_choice', 'partial' ),
		);
	}

	/**
	 * Calculate down payment for a given total
	 *
	 * Public static method that can be called from other classes.
	 * This is the authoritative calculation method.
	 *
	 * @param float $total Total amount to calculate down payment from.
	 * @return array Array with 'down_payment' and 'remaining' keys.
	 */
	public static function calculate_down_payment_for_total( $total ) {
		$type  = WCDP_Plugin::get_type();
		$value = WCDP_Plugin::get_value();

		if ( 'percentage' === $type ) {
			$down_payment = ( $value / 100 ) * $total;
		} else {
			$down_payment = $value;
		}

		// Ensure down payment doesn't exceed total
		if ( $down_payment > $total ) {
			$down_payment = $total;
		}

		// Round to correct decimal places
		$down_payment = round( $down_payment, wc_get_price_decimals() );
		$remaining    = round( $total - $down_payment, wc_get_price_decimals() );

		return array(
			'down_payment' => $down_payment,
			'remaining'    => $remaining,
		);
	}

	/**
	 * Get the real pre-down-payment order total for display purposes.
	 *
	 * IMPORTANT: WC()->cart->get_total('edit') at this point already returns the
	 * down payment amount (modified by filter_calculated_total), so callers must
	 * NOT use it directly. This prefers the session value stored before that
	 * modification, and falls back to reconstructing from subtotals, which are
	 * never touched by our filter.
	 *
	 * @return float
	 */
	private function get_original_cart_total() {
		$original_total = 0;

		if ( WC()->session ) {
			$session_original = WC()->session->get( 'wcdp_display_original_total' );
			if ( ! empty( $session_original ) && $session_original > 0 ) {
				$original_total = (float) $session_original;
			}
		}

		if ( $original_total <= 0 && WC()->cart ) {
			$original_total = WC()->cart->get_subtotal()
				+ WC()->cart->get_subtotal_tax()
				+ WC()->cart->get_shipping_total()
				+ WC()->cart->get_shipping_tax()
				+ WC()->cart->get_cart_contents_tax()
				- WC()->cart->get_discount_total()
				- WC()->cart->get_discount_tax();
			$original_total = round( $original_total, wc_get_price_decimals() );
		}

		return $original_total;
	}

	/**
	 * Display payment choice radio buttons on checkout
	 *
	 * Allows customers to choose between paying down payment or full amount.
	 * Only shown when down payment is active for the selected gateway.
	 *
	 * @return void
	 */
	public function display_payment_choice() {
		// Only show if plugin is enabled
		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Get chosen payment method
		$chosen_gateway = $this->get_chosen_payment_method();

		// Check if in COD deposit mode (COD was original selection)
		$is_cod_deposit_mode = $this->is_session_cod_deposit_mode();
		$original_method     = WC()->session ? WC()->session->get( 'wcdp_original_payment_method', '' ) : '';

		// Determine if this is a COD-related flow
		$is_cod = ( 'cod' === $chosen_gateway || ( $is_cod_deposit_mode && 'cod' === $original_method ) );

		// Only show for allowed gateways OR if in COD deposit mode
		if ( ! $is_cod_deposit_mode && ! WCDP_Plugin::is_gateway_allowed( $chosen_gateway ) ) {
			return;
		}

		// Full payment is always presented alongside partial payment.
		$allow_full_payment = true;

		$current_choice = $this->get_payment_choice();
		$original_total = $this->get_original_cart_total();

		// Get down payment calculation for display - use original total
		$calculation  = self::calculate_down_payment_for_total( $original_total );
		$down_payment = $calculation['down_payment'];

		?>
		<div id="wcdp-payment-choice" class="wcdp-payment-choice" data-is-cod="<?php echo $is_cod ? 'yes' : 'no'; ?>" data-cod-deposit-mode="<?php echo $is_cod_deposit_mode ? 'yes' : 'no'; ?>">
			<h3><?php esc_html_e( 'Payment Option', 'egydevinfo-down-payment-for-woocommerce' ); ?></h3>
			<ul class="wcdp-payment-choice-options">
				<li>
					<label>
						<input type="radio"
							   name="wcdp_payment_choice"
							   value="partial"
							   <?php checked( $current_choice, 'partial' ); ?>
							   class="wcdp-payment-choice-radio" />
						<span class="wcdp-choice-label">
							<?php
							printf(
								/* translators: %s: down payment amount */
								esc_html__( 'Pay Down Payment Now (%s)', 'egydevinfo-down-payment-for-woocommerce' ),
								wp_kses_post( wc_price( $down_payment ) )
							);
							?>
						</span>
						<span class="wcdp-choice-description">
							<?php
							if ( $is_cod ) {
								esc_html_e( 'Pay deposit online, remaining on delivery (COD)', 'egydevinfo-down-payment-for-woocommerce' );
							} else {
								esc_html_e( 'Pay remaining amount on delivery', 'egydevinfo-down-payment-for-woocommerce' );
							}
							?>
						</span>
					</label>
				</li>
				<?php if ( $allow_full_payment ) : ?>
				<li>
					<label>
						<input type="radio"
							   name="wcdp_payment_choice"
							   value="full"
							   <?php checked( $current_choice, 'full' ); ?>
							   class="wcdp-payment-choice-radio" />
						<span class="wcdp-choice-label">
							<?php
							printf(
								/* translators: %s: full amount */
								esc_html__( 'Pay Full Amount Now (%s)', 'egydevinfo-down-payment-for-woocommerce' ),
								wp_kses_post( wc_price( $original_total ) )
							);
							?>
						</span>
						<span class="wcdp-choice-description">
							<?php
							if ( $is_cod ) {
								esc_html_e( 'Pay full amount on delivery (COD)', 'egydevinfo-down-payment-for-woocommerce' );
							} else {
								esc_html_e( 'Complete payment in one transaction', 'egydevinfo-down-payment-for-woocommerce' );
							}
							?>
						</span>
					</label>
				</li>
				<?php endif; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Display deposit payment method selection for COD orders
	 *
	 * Shows a separate section for selecting how to pay the deposit
	 * when COD + partial payment is selected.
	 *
	 * When the store has configured custom deposit methods (InstaPay / Wallet)
	 * those are shown instead of the WooCommerce gateway list.
	 *
	 * @return void
	 */
	public function display_deposit_payment_methods() {
		// Only show if plugin is enabled
		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Only show for COD + partial payment
		$chosen_gateway = $this->get_chosen_payment_method();
		$payment_choice = $this->get_payment_choice();

		if ( 'cod' !== $chosen_gateway || 'partial' !== $payment_choice ) {
			return;
		}

		// Decide which set of deposit options to render
		$has_custom  = WCDP_Plugin::has_custom_deposit_methods();
		$wc_gateways = $has_custom ? array() : $this->get_deposit_payment_gateways();

		// No options at all → show an error notice inside the container so the
		// fragment selector always matches on the next AJAX update
		if ( ! $has_custom && empty( $wc_gateways ) ) {
			?>
			<div id="wcdp-deposit-payment-methods" class="wcdp-deposit-payment-methods wcdp-no-gateways">
				<div class="wcdp-deposit-notice wcdp-error">
					<p><?php esc_html_e( 'No payment methods available for deposit. Please contact the store.', 'egydevinfo-down-payment-for-woocommerce' ); ?></p>
				</div>
			</div>
			<?php
			return;
		}

		// Get deposit amount for display
		$original_total = $this->get_original_cart_total();
		$calculation    = self::calculate_down_payment_for_total( $original_total );
		$down_payment   = $calculation['down_payment'];
		$remaining      = $calculation['remaining'];

		?>
		<div id="wcdp-deposit-payment-methods" class="wcdp-deposit-payment-methods">
			<div class="wcdp-deposit-header">
				<h3>&#x1F4B3; <?php esc_html_e( 'Pay Deposit Via', 'egydevinfo-down-payment-for-woocommerce' ); ?></h3>
				<p class="wcdp-deposit-info">
					<?php
					printf(
						/* translators: 1: deposit amount, 2: remaining amount */
						esc_html__( 'Pay %1$s now, remaining %2$s on delivery (COD)', 'egydevinfo-down-payment-for-woocommerce' ),
						wp_kses_post( wc_price( $down_payment ) ),
						wp_kses_post( wc_price( $remaining ) )
					);
					?>
				</p>
			</div>
			<ul class="wcdp-deposit-gateway-list">
				<?php
				if ( $has_custom ) {
					$this->render_custom_deposit_method_items();
				} else {
					$this->render_wc_deposit_gateway_items( $wc_gateways );
				}
				?>
			</ul>
			<div class="wcdp-deposit-summary">
				<p>
					<strong><?php esc_html_e( 'Order Type:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
					<?php esc_html_e( 'Cash on Delivery (COD)', 'egydevinfo-down-payment-for-woocommerce' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render custom deposit method list items (InstaPay / Wallet).
	 *
	 * Virtual method IDs are prefixed with 'wcdp_' to avoid collision with real
	 * WooCommerce gateway IDs (e.g. a real gateway named 'instapay').
	 *
	 * Each enabled method renders a card identical in structure to WooCommerce's
	 * own payment gateway cards: a radio label + a collapsible instruction block
	 * (visible when the radio is checked) that includes the payment details and
	 * a WhatsApp proof link.
	 *
	 * @return void
	 */
	private function render_custom_deposit_method_items() {
		$selected = WC()->session ? WC()->session->get( 'wcdp_deposit_payment_method', '' ) : '';
		if ( '' === $selected ) {
			// Default to the first enabled method so something is pre-selected.
			$selected = WCDP_Plugin::is_instapay_enabled() ? 'wcdp_instapay' : 'wcdp_wallet';
		}

		// ── InstaPay card ──────────────────────────────────────────────────
		if ( WCDP_Plugin::is_instapay_enabled() ) :
			$instapay_link     = WCDP_Plugin::get_instapay_link();
			$instapay_whatsapp = WCDP_Plugin::get_instapay_whatsapp();
			$is_checked        = ( 'wcdp_instapay' === $selected );
			?>
			<li class="wcdp-deposit-gateway-item<?php echo $is_checked ? ' wcdp-selected' : ''; ?>">
				<label class="wcdp-deposit-gateway-label-wrap">
					<input type="radio"
						   name="wcdp_deposit_payment_method"
						   value="wcdp_instapay"
						   <?php checked( $selected, 'wcdp_instapay' ); ?>
						   class="wcdp-deposit-gateway-radio" />
					<span class="wcdp-deposit-gateway-label">
						<?php esc_html_e( 'Pay using InstaPay', 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</span>
				</label>
				<div class="wcdp-deposit-instructions">
					<p><?php esc_html_e( 'Make your payment directly via InstaPay.', 'egydevinfo-down-payment-for-woocommerce' ); ?></p>
					<?php if ( $instapay_link ) : ?>
					<p>
						<a href="<?php echo esc_url( $instapay_link ); ?>"
						   target="_blank"
						   rel="noopener noreferrer"
						   class="button alt wcdp-pay-now-button">
							<?php esc_html_e( 'Pay via InstaPay', 'egydevinfo-down-payment-for-woocommerce' ); ?>
						</a>
					</p>
					<?php endif; ?>
					<p>
						<?php
						esc_html_e(
							'Use your Order ID as the payment reference and send a screenshot of your payment receipt on WhatsApp:',
							'egydevinfo-down-payment-for-woocommerce'
						);
						if ( $instapay_whatsapp ) :
							?>
							<strong>
								<a href="https://wa.me/<?php echo esc_attr( $instapay_whatsapp ); ?>"
								   target="_blank"
								   rel="noopener noreferrer"
								   class="wcdp-whatsapp-link">
									<?php echo esc_html( '+' . $instapay_whatsapp ); ?>
								</a>
							</strong>
							<?php
						endif;
						?>
					</p>
					<p class="wcdp-process-note">
						<?php esc_html_e( "We'll process your order after we verify the transfer.", 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</p>
				</div>
			</li>
			<?php
		endif;

		// ── Wallet card ────────────────────────────────────────────────────
		if ( WCDP_Plugin::is_wallet_enabled() ) :
			$wallet_provider = WCDP_Plugin::get_wallet_provider();
			$wallet_number   = WCDP_Plugin::get_wallet_number();
			$wallet_whatsapp = WCDP_Plugin::get_wallet_whatsapp();
			$label           = $wallet_provider
				/* translators: %s: mobile wallet provider name (e.g. Vodafone Cash) */
				? sprintf( __( 'Pay using %s', 'egydevinfo-down-payment-for-woocommerce' ), $wallet_provider )
				: __( 'Pay using Mobile Wallet', 'egydevinfo-down-payment-for-woocommerce' );
			$is_checked = ( 'wcdp_wallet' === $selected );
			?>
			<li class="wcdp-deposit-gateway-item<?php echo $is_checked ? ' wcdp-selected' : ''; ?>">
				<label class="wcdp-deposit-gateway-label-wrap">
					<input type="radio"
						   name="wcdp_deposit_payment_method"
						   value="wcdp_wallet"
						   <?php checked( $selected, 'wcdp_wallet' ); ?>
						   class="wcdp-deposit-gateway-radio" />
					<span class="wcdp-deposit-gateway-label">
						<?php echo esc_html( $label ); ?>
					</span>
				</label>
				<div class="wcdp-deposit-instructions">
					<?php if ( $wallet_number ) : ?>
					<p>
						<?php esc_html_e( 'Send your payment to:', 'egydevinfo-down-payment-for-woocommerce' ); ?>
						<strong class="wcdp-wallet-number-display"><?php echo esc_html( $wallet_number ); ?></strong>
					</p>
					<?php endif; ?>
					<p>
						<?php
						esc_html_e(
							'Use your Order ID as the payment reference and send a screenshot of your payment receipt on WhatsApp:',
							'egydevinfo-down-payment-for-woocommerce'
						);
						if ( $wallet_whatsapp ) :
							?>
							<strong>
								<a href="https://wa.me/<?php echo esc_attr( $wallet_whatsapp ); ?>"
								   target="_blank"
								   rel="noopener noreferrer"
								   class="wcdp-whatsapp-link">
									<?php echo esc_html( '+' . $wallet_whatsapp ); ?>
								</a>
							</strong>
							<?php
						endif;
						?>
					</p>
					<p class="wcdp-process-note">
						<?php esc_html_e( "We'll process your order after we verify the transfer.", 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</p>
				</div>
			</li>
			<?php
		endif;
	}

	/**
	 * Render WooCommerce gateway list items as deposit options.
	 *
	 * Fallback used when no custom deposit methods are configured.
	 *
	 * @param array $gateways Array of WC_Payment_Gateway objects keyed by gateway ID.
	 * @return void
	 */
	private function render_wc_deposit_gateway_items( $gateways ) {
		$selected = WC()->session ? WC()->session->get( 'wcdp_deposit_payment_method', '' ) : '';
		if ( empty( $selected ) ) {
			$selected = key( $gateways );
		}

		foreach ( $gateways as $gateway_id => $gateway ) :
			?>
			<li class="wcdp-deposit-gateway-item">
				<label>
					<input type="radio"
						   name="wcdp_deposit_payment_method"
						   value="<?php echo esc_attr( $gateway_id ); ?>"
						   <?php checked( $selected, $gateway_id ); ?>
						   class="wcdp-deposit-gateway-radio" />
					<span class="wcdp-deposit-gateway-label">
						<?php echo esc_html( $gateway->get_title() ); ?>
						<?php if ( $gateway->get_icon() ) : ?>
							<span class="wcdp-gateway-icon"><?php echo wp_kses_post( $gateway->get_icon() ); ?></span>
						<?php endif; ?>
					</span>
					<?php if ( $gateway->get_description() ) : ?>
					<span class="wcdp-deposit-gateway-description">
						<?php echo wp_kses_post( $gateway->get_description() ); ?>
					</span>
					<?php endif; ?>
				</label>
			</li>
			<?php
		endforeach;
	}

	/**
	 * Update deposit payment method selection from order review
	 *
	 * @param string $post_data Serialized POST data from checkout form.
	 * @return void
	 */
	public function update_deposit_payment_method( $post_data ) {
		if ( ! WC()->session ) {
			return;
		}

		$data = $this->parse_checkout_post_data( $post_data );

		// Store deposit payment method if provided
		if ( isset( $data['wcdp_deposit_payment_method'] ) ) {
			$deposit_method = sanitize_text_field( $data['wcdp_deposit_payment_method'] );
			WC()->session->set( 'wcdp_deposit_payment_method', $deposit_method );
		}
	}

	/**
	 * Handle COD deposit order creation
	 *
	 * When a COD order with deposit is placed, we need to:
	 * 1. Process the deposit payment via the selected gateway
	 * 2. Mark the order as COD with deposit paid
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $data  Posted data.
	 * @return void
	 */
	public function handle_cod_deposit_order_creation( $order, $data ) {
		// Check if this is a COD deposit order
		if ( ! WC()->session ) {
			return;
		}

		$is_cod_deposit = WC()->session->get( 'wcdp_cod_deposit_mode', false );
		if ( ! $is_cod_deposit ) {
			return;
		}

		// Get the deposit payment method
		$deposit_method = WC()->session->get( 'wcdp_deposit_payment_method', '' );
		if ( empty( $deposit_method ) ) {
			return;
		}

		// Store that this is a COD order with deposit
		$order->update_meta_data( '_wcdp_is_cod_deposit_order', 'yes' );
		$order->update_meta_data( '_wcdp_deposit_payment_method', $deposit_method );
		$order->update_meta_data( '_wcdp_original_payment_method', 'cod' );

		// Virtual deposit method IDs (wcdp_instapay, wcdp_wallet) are not real
		// WooCommerce gateways, so we must NOT call set_payment_method() on them —
		// the order remains a COD order, only the payment method title changes.
		// For real gateway IDs we switch the payment method so WooCommerce can
		// process the deposit charge normally.
		$virtual_deposit_methods = array( 'wcdp_instapay', 'wcdp_wallet' );
		if ( in_array( $deposit_method, $virtual_deposit_methods, true ) ) {
			if ( 'wcdp_instapay' === $deposit_method ) {
				$label = __( 'InstaPay', 'egydevinfo-down-payment-for-woocommerce' );
			} else {
				$wallet_provider = WCDP_Plugin::get_wallet_provider();
				$label           = $wallet_provider
					? $wallet_provider
					: __( 'Mobile Wallet', 'egydevinfo-down-payment-for-woocommerce' );
			}
			$order->set_payment_method_title(
				sprintf(
					/* translators: %s: deposit method name */
					__( 'COD (Deposit via %s)', 'egydevinfo-down-payment-for-woocommerce' ),
					$label
				)
			);
		} else {
			// Real gateway — switch payment method so WooCommerce can process the deposit.
			$order->set_payment_method( $deposit_method );
			$gateways = WC()->payment_gateways()->payment_gateways();
			if ( isset( $gateways[ $deposit_method ] ) ) {
				$order->set_payment_method_title(
					sprintf(
						/* translators: %s: payment gateway name */
						__( 'COD (Deposit via %s)', 'egydevinfo-down-payment-for-woocommerce' ),
						$gateways[ $deposit_method ]->get_title()
					)
				);
			}
		}
	}

	/**
	 * Update payment choice from order review AJAX
	 *
	 * Called early (priority 5) during checkout update to set choice before totals calculated.
	 *
	 * @param string $post_data Serialized POST data from checkout form.
	 * @return void
	 */
	public function update_payment_choice( $post_data ) {
		if ( ! WC()->session ) {
			return;
		}

		$data = $this->parse_checkout_post_data( $post_data );

		$payment_choice = isset( $data['wcdp_payment_choice'] )
			? sanitize_text_field( $data['wcdp_payment_choice'] )
			: 'partial';

		// Validate the choice
		if ( ! in_array( $payment_choice, array( 'partial', 'full' ), true ) ) {
			$payment_choice = 'partial';
		}

		WC()->session->set( 'wcdp_payment_choice', $payment_choice );
	}

	/**
	 * Get current payment choice (partial or full)
	 *
	 * Checks POST first (during form submission), then session.
	 *
	 * @return string 'partial' or 'full'
	 */
	public function get_payment_choice() {
		// Check POST first (during order placement)
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce via woocommerce_checkout_process before firing woocommerce_checkout_create_order; this read is safe.
		if ( isset( $_POST['wcdp_payment_choice'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
			$choice = sanitize_text_field( wp_unslash( $_POST['wcdp_payment_choice'] ) );
			if ( in_array( $choice, array( 'partial', 'full' ), true ) ) {
				return $choice;
			}
		}

		// Fall back to session
		if ( WC()->session ) {
			$choice = WC()->session->get( 'wcdp_payment_choice', 'partial' );
			if ( in_array( $choice, array( 'partial', 'full' ), true ) ) {
				return $choice;
			}
		}

		return 'partial';
	}

	/**
	 * Check if full payment is allowed for a gateway
	 *
	 * Both payment choices (partial and full) are always presented to the customer
	 * for any allowed gateway.
	 *
	 * @param string $gateway_id The payment gateway ID.
	 * @return bool True if full payment is allowed.
	 */
	public function is_full_payment_allowed( $gateway_id ) {
		return WCDP_Plugin::is_gateway_allowed( $gateway_id );
	}

	/**
	 * Check if COD deposit mode is active
	 *
	 * COD deposit mode: Customer selected COD + partial payment.
	 * In this mode, deposit must be paid via another gateway.
	 *
	 * @return bool True if COD deposit mode is active.
	 */
	public function is_cod_deposit_mode() {
		$chosen_gateway = $this->get_chosen_payment_method();
		$payment_choice = $this->get_payment_choice();

		return ( 'cod' === $chosen_gateway && 'partial' === $payment_choice );
	}

	/**
	 * Get available deposit payment gateways (excluding COD)
	 *
	 * Returns list of payment gateways that can be used to pay the deposit
	 * when COD is selected with partial payment.
	 *
	 * @return array Array of gateway objects.
	 */
	public function get_deposit_payment_gateways() {
		$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
		$deposit_gateways   = array();

		foreach ( $available_gateways as $gateway_id => $gateway ) {
			// Exclude COD - we need actual payment methods for deposit
			if ( 'cod' === $gateway_id ) {
				continue;
			}
			$deposit_gateways[ $gateway_id ] = $gateway;
		}

		return $deposit_gateways;
	}

	/**
	 * Update COD deposit mode in session
	 *
	 * Called during checkout update to set/clear the COD deposit mode flag.
	 *
	 * @param string $post_data Serialized POST data from checkout form.
	 * @return void
	 */
	public function update_cod_deposit_mode( $post_data ) {
		if ( ! WC()->session ) {
			return;
		}

		$data = $this->parse_checkout_post_data( $post_data );

		// Check if COD was originally selected and partial payment chosen
		$original_payment_method = isset( $data['wcdp_original_payment_method'] )
			? sanitize_text_field( $data['wcdp_original_payment_method'] )
			: '';

		$payment_choice = isset( $data['wcdp_payment_choice'] )
			? sanitize_text_field( $data['wcdp_payment_choice'] )
			: 'partial';

		// Also check if COD was the initially selected payment method
		$payment_method = isset( $data['payment_method'] )
			? sanitize_text_field( $data['payment_method'] )
			: '';

		// COD deposit mode: COD was selected (originally or currently) AND partial payment chosen
		$is_cod_deposit = false;

		// If we have stored the original method as COD and choice is partial
		if ( 'cod' === $original_payment_method && 'partial' === $payment_choice ) {
			$is_cod_deposit = true;
		} elseif ( 'cod' === $payment_method && 'partial' === $payment_choice ) {
			// Or if COD is currently selected and partial is chosen (initial selection)
			$is_cod_deposit = true;
			// Store COD as the original method for remaining payment
			WC()->session->set( 'wcdp_original_payment_method', 'cod' );
		}

		WC()->session->set( 'wcdp_cod_deposit_mode', $is_cod_deposit );

		// If COD deposit mode is now inactive, clear the original payment method
		if ( ! $is_cod_deposit ) {
			WC()->session->set( 'wcdp_original_payment_method', '' );
		}
	}

	/**
	 * Check if we're currently in COD deposit mode based on session
	 *
	 * @return bool True if in COD deposit mode.
	 */
	public function is_session_cod_deposit_mode() {
		if ( ! WC()->session ) {
			return false;
		}

		return (bool) WC()->session->get( 'wcdp_cod_deposit_mode', false );
	}
}
