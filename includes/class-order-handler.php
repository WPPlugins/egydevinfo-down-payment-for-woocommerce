<?php
/**
 * Order Handler Class
 *
 * Handles order creation, meta storage, admin display, and email notifications
 * for down payment orders.
 *
 * @package WCDP
 */

defined( 'ABSPATH' ) || exit;

/**
 * WCDP_Order_Handler Class
 */
class WCDP_Order_Handler {

	/**
	 * Constructor
	 */
	public function __construct() {
		// Store down payment meta when order is created
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order_meta' ), 10, 2 );

		// Ensure order status is correct after payment
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_payment_complete' ), 10, 1 );

		// For COD and other gateways that don't trigger payment_complete
		add_action( 'woocommerce_thankyou', array( $this, 'handle_thankyou' ), 10, 1 );

		// Display down payment info in admin order details
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_admin_order_meta' ) );

		// Add meta box to order edit page
		add_action( 'add_meta_boxes', array( $this, 'add_order_meta_box' ) );

		// Display in order emails
		add_action( 'woocommerce_email_after_order_table', array( $this, 'display_email_order_meta' ), 10, 4 );

		// Display on order received page (thank you page)
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_frontend_order_meta' ) );

		// Display on my account order view
		add_action( 'woocommerce_view_order', array( $this, 'display_myaccount_order_meta' ), 5 );

		// Filter order total display in admin
		add_filter( 'woocommerce_order_get_formatted_order_total', array( $this, 'format_admin_order_total' ), 10, 2 );

		// Prevent auto-completion of down payment orders - PRIMARY HOOK
		// This is the ONLY mechanism we use to control order status
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'prevent_auto_complete' ), 999, 3 );

		// Handle refunds - limit to down payment amount
		add_filter( 'woocommerce_order_get_total_refunded', array( $this, 'limit_refund_amount' ), 10, 2 );

		// Add warning when creating refund
		add_action( 'woocommerce_order_refunded', array( $this, 'add_refund_warning_note' ), 10, 2 );

		// Filter available refund amount in admin
		add_filter( 'woocommerce_admin_order_should_render_refunds', array( $this, 'maybe_show_refund_warning' ), 10, 3 );
	}

	/**
	 * Save down payment meta to order
	 *
	 * This is called during order creation and stores all relevant
	 * down payment information as order meta.
	 *
	 * CRITICAL: We RECALCULATE the values here instead of relying on session.
	 * Session data may be lost in redirect-based gateways or REST API checkouts.
	 *
	 * NEW: Handles COD deposit mode - when customer pays deposit via online payment
	 * and remaining via COD.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $data  Posted data.
	 * @return void
	 */
	public function save_order_meta( $order, $data ) {
		// Check if down payment is enabled globally
		if ( ! WCDP_Plugin::is_enabled() ) {
			return;
		}

		// Get payment method (may have been changed by handle_cod_deposit_order_creation)
		$payment_method = $order->get_payment_method();

		// Check for COD deposit mode from session or order meta
		$is_cod_deposit_mode = false;
		if ( WC()->session && WC()->session->get( 'wcdp_cod_deposit_mode', false ) ) {
			$is_cod_deposit_mode = true;
		}
		// Also check if already set by our earlier hook
		if ( 'yes' === $order->get_meta( '_wcdp_is_cod_deposit_order' ) ) {
			$is_cod_deposit_mode = true;
		}

		// If in COD deposit mode, the actual payment method is for the deposit
		if ( $is_cod_deposit_mode ) {
			// Already handled by handle_cod_deposit_order_creation
			// Just ensure the remaining payment method is set
			if ( ! $order->get_meta( '_wcdp_remaining_payment_method' ) ) {
				$order->update_meta_data( '_wcdp_remaining_payment_method', 'cod' );
			}
		} else {
			// Normal flow - check if payment method is allowed
			if ( ! WCDP_Plugin::is_gateway_allowed( $payment_method ) ) {
				return;
			}
		}

		// Get payment choice
		$payment_choice = $this->get_payment_choice_from_request();

		// If COD deposit mode, force partial payment
		if ( $is_cod_deposit_mode ) {
			$payment_choice = 'partial';
		}

		// COD direct can never be full payment
		if ( 'cod' === $payment_method && ! $is_cod_deposit_mode ) {
			$payment_choice = 'partial';
		}

		// RECALCULATE values from order items - DO NOT rely on session
		$original_total = $this->calculate_original_order_total( $order );

		// Store the payment choice
		$order->update_meta_data( '_wcdp_payment_choice', $payment_choice );

		// Handle FULL payment - no down payment processing
		if ( 'full' === $payment_choice && 'cod' !== $payment_method && ! $is_cod_deposit_mode ) {
			$order->update_meta_data( '_down_payment_enabled', 'no' );
			$order->update_meta_data( '_original_order_total', $original_total );

			// Add order note
			$order->add_order_note(
				__( 'Customer chose to pay full amount. No down payment applied.', 'egydevinfo-down-payment-for-woocommerce' )
			);

			// Clear session data
			if ( isset( wcdp()->checkout_handler ) && wcdp()->checkout_handler instanceof WCDP_Checkout_Handler ) {
				wcdp()->checkout_handler->clear_session_data( true );
			}
			return;
		}

		// Use the shared calculation method for PARTIAL payment
		$calculation = WCDP_Checkout_Handler::calculate_down_payment_for_total( $original_total );
		$down_payment = $calculation['down_payment'];
		$remaining    = $calculation['remaining'];

		// Verify the order total matches our down payment
		$order_total = (float) $order->get_total();

		// If there's a mismatch, log it but proceed with calculated values
		if ( abs( $order_total - $down_payment ) > 0.01 && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf(
					'Order total mismatch. Expected: %s, Got: %s. Order ID: %s',
					$down_payment,
					$order_total,
					$order->get_id()
				),
				array( 'source' => 'egydevinfo-down-payment-for-woocommerce' )
			);
		}

		// Store order meta - HPOS compatible
		$order->update_meta_data( '_down_payment_enabled', 'yes' );
		$order->update_meta_data( '_down_payment_type', WCDP_Plugin::get_type() );
		$order->update_meta_data( '_down_payment_value', WCDP_Plugin::get_value() );
		$order->update_meta_data( '_down_payment_paid', $down_payment );
		$order->update_meta_data( '_remaining_amount', $remaining );
		$order->update_meta_data( '_original_order_total', $original_total );

		// Add order note with payment breakdown
		if ( $is_cod_deposit_mode ) {
			// Resolve the deposit method title. For virtual IDs (wcdp_instapay /
			// wcdp_wallet) the order's payment_method is still 'cod', so read
			// the meta key set by handle_cod_deposit_order_creation() instead.
			$deposit_meta = $order->get_meta( '_wcdp_deposit_payment_method' );
			if ( 'wcdp_instapay' === $deposit_meta ) {
				$deposit_gateway_title = __( 'InstaPay', 'egydevinfo-down-payment-for-woocommerce' );
			} elseif ( 'wcdp_wallet' === $deposit_meta ) {
				$wallet_provider       = WCDP_Plugin::get_wallet_provider();
				$deposit_gateway_title = $wallet_provider
					? $wallet_provider
					: __( 'Mobile Wallet', 'egydevinfo-down-payment-for-woocommerce' );
			} else {
				// Real WooCommerce gateway: payment_method was switched by handle_cod_deposit_order_creation()
				$gateways              = WC()->payment_gateways()->payment_gateways();
				$fallback              = $deposit_meta ? $deposit_meta : $payment_method;
				$deposit_gateway_title = isset( $gateways[ $fallback ] )
					? $gateways[ $fallback ]->get_title()
					: $fallback;
			}

			$note = sprintf(
				/* translators: 1: Down payment amount, 2: Deposit payment method, 3: Remaining amount, 4: Original total */
				__( 'COD Deposit Order. Deposit: %1$s paid via %2$s. Remaining: %3$s to be collected on delivery (COD). Original total: %4$s.', 'egydevinfo-down-payment-for-woocommerce' ),
				wc_price( $down_payment ),
				$deposit_gateway_title,
				wc_price( $remaining ),
				wc_price( $original_total )
			);
		} else {
			$note = sprintf(
				/* translators: 1: Down payment amount, 2: Remaining amount, 3: Original total */
				__( 'Down payment order. Paid now: %1$s. Remaining on delivery: %2$s. Original total: %3$s.', 'egydevinfo-down-payment-for-woocommerce' ),
				wc_price( $down_payment ),
				wc_price( $remaining ),
				wc_price( $original_total )
			);
		}
		$order->add_order_note( $note );

		// Clear session display data (cleanup). Full clear since the order is
		// done - see WCDP_Checkout_Handler::clear_session_data() for why the
		// mid-checkout callers use a partial clear instead.
		if ( isset( wcdp()->checkout_handler ) && wcdp()->checkout_handler instanceof WCDP_Checkout_Handler ) {
			wcdp()->checkout_handler->clear_session_data( true );
		}
	}

	/**
	 * Get payment choice from request data
	 *
	 * Delegates to WCDP_Checkout_Handler::get_payment_choice(), which implements
	 * this exact POST-then-session-then-default logic already. Kept as a thin
	 * wrapper (rather than changing the call site in save_order_meta()) so this
	 * class doesn't need to reach into WC()->session directly.
	 *
	 * @return string 'partial' or 'full'
	 */
	private function get_payment_choice_from_request() {
		if ( isset( wcdp()->checkout_handler ) && wcdp()->checkout_handler instanceof WCDP_Checkout_Handler ) {
			return wcdp()->checkout_handler->get_payment_choice();
		}

		// Fallback matching the same logic, in case the checkout handler isn't
		// available for some reason (e.g. down payment was disabled mid-request).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce via woocommerce_checkout_process before firing woocommerce_checkout_create_order; this read is safe.
		if ( isset( $_POST['wcdp_payment_choice'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
			$choice = sanitize_text_field( wp_unslash( $_POST['wcdp_payment_choice'] ) );
			if ( in_array( $choice, array( 'partial', 'full' ), true ) ) {
				return $choice;
			}
		}

		if ( WC()->session ) {
			$choice = WC()->session->get( 'wcdp_payment_choice', 'partial' );
			if ( in_array( $choice, array( 'partial', 'full' ), true ) ) {
				return $choice;
			}
		}

		return 'partial';
	}

	/**
	 * Calculate original order total from order items
	 *
	 * This recalculates what the total SHOULD have been before down payment.
	 * Used to ensure we don't rely on session data.
	 *
	 * @param WC_Order $order Order object.
	 * @return float Original total.
	 */
	private function calculate_original_order_total( $order ) {
		$subtotal = 0;

		// Sum up all line items
		foreach ( $order->get_items() as $item ) {
			$subtotal += $item->get_total() + $item->get_total_tax();
		}

		// Add shipping
		$shipping = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();

		// Add fees (but not negative fees that might be our own)
		$fees = 0;
		foreach ( $order->get_fees() as $fee ) {
			$fees += $fee->get_total() + $fee->get_total_tax();
		}

		// Total before down payment modification
		// Note: The order total has already been set to down payment amount,
		// so we reconstruct from components
		$total = $subtotal + $shipping + $fees;

		return round( $total, wc_get_price_decimals() );
	}

	/**
	 * Handle payment complete - log for debugging only
	 *
	 * NOTE: The primary protection is woocommerce_payment_complete_order_status filter.
	 * This method only logs if something unexpected happens, but does NOT rollback
	 * to avoid conflicts with other plugins.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_payment_complete( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		// Log if order somehow became completed (should not happen with our filter)
		$current_status = $order->get_status();
		if ( 'completed' === $current_status && function_exists( 'wc_get_logger' ) ) {
			// Log for debugging - but do NOT force rollback to avoid plugin conflicts
			wc_get_logger()->warning(
				sprintf(
					'Down payment order #%d has completed status. This may indicate a plugin conflict.',
					$order_id
				),
				array( 'source' => 'egydevinfo-down-payment-for-woocommerce' )
			);
		}
	}

	/**
	 * Handle thank you page - for gateways like COD that don't trigger payment_complete
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		// For COD orders, set to on-hold if currently pending
		if ( 'cod' === $order->get_payment_method() && 'pending' === $order->get_status() ) {
			$order->update_status(
				'on-hold',
				__( 'Down payment order received. Awaiting delivery and remaining payment.', 'egydevinfo-down-payment-for-woocommerce' )
			);
		}
	}

	/**
	 * Prevent auto-completion of down payment orders
	 *
	 * This is the PRIMARY method to prevent auto-completion.
	 * It filters the status returned by payment_complete().
	 *
	 * NEW: Only applies to orders where customer chose 'partial' payment.
	 * Full payment orders are treated as normal orders.
	 *
	 * @param string   $status   New status that would be set.
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order object (may be null in older WC versions).
	 * @return string Filtered status.
	 */
	public function prevent_auto_complete( $status, $order_id, $order = null ) {
		// Get order if not provided
		if ( ! $order ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order ) {
			return $status;
		}

		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return $status;
		}

		// NEW: Check if full payment was selected - allow normal completion
		$payment_choice = $order->get_meta( '_wcdp_payment_choice' );
		if ( 'full' === $payment_choice ) {
			return $status; // Allow normal status flow
		}

		// FORCE: Never allow 'completed' status for PARTIAL payment orders via this hook
		if ( 'completed' === $status ) {
			// Determine appropriate status based on gateway
			$payment_method = $order->get_payment_method();

			// For COD and similar offline methods, use on-hold
			if ( in_array( $payment_method, array( 'cod', 'cheque', 'bacs' ), true ) ) {
				return 'on-hold';
			}

			// For online payment gateways that confirmed payment, use processing
			return 'processing';
		}

		return $status;
	}

	/**
	 * Display down payment info in admin order details
	 *
	 * NOTE: The CSS for this block is enqueued via WCDP_Loader::enqueue_admin_assets()
	 * using wp_add_inline_style() — no raw <style> tag is output here.
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public function display_admin_order_meta( $order ) {
		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		$original_total = $order->get_meta( '_original_order_total' );
		$down_payment   = $order->get_meta( '_down_payment_paid' );
		$remaining      = $order->get_meta( '_remaining_amount' );
		$type           = $order->get_meta( '_down_payment_type' );
		$value          = $order->get_meta( '_down_payment_value' );

		// FIX: this used to read '_wcdp_cod_deposit_mode', a meta key that is never
		// written to the order (only to the session, under a slightly different
		// name). The key actually saved on the order is '_wcdp_is_cod_deposit_order'
		// (see handle_cod_deposit_order_creation() in class-checkout-handler.php).
		// Because of the mismatch this admin panel never showed as a COD deposit
		// order, even when it was one.
		$is_cod_deposit   = 'yes' === $order->get_meta( '_wcdp_is_cod_deposit_order' );
		$deposit_method   = $order->get_meta( '_wcdp_deposit_payment_method' );
		$remaining_method = $order->get_meta( '_wcdp_remaining_payment_method' ); // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- reserved for future use.

		$type_label = ( 'percentage' === $type )
			? sprintf( '%s%%', $value )
			: wc_price( $value );

		?>
		<div class="wcdp-admin-order-meta">
			<h3><?php esc_html_e( 'Down Payment Details', 'egydevinfo-down-payment-for-woocommerce' ); ?></h3>

			<?php if ( $is_cod_deposit ) : ?>
			<div class="wcdp-admin-info" style="background: #e3f2fd; border-left: 4px solid #2196f3; padding: 10px; margin-bottom: 15px;">
				<strong style="color: #1565c0;">&#x1F4B3; <?php esc_html_e( 'COD Deposit Order', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
				<p style="color: #1565c0; margin: 5px 0 0 0; font-size: 12px;">
					<?php
					if ( 'wcdp_instapay' === $deposit_method ) {
						$deposit_title = __( 'InstaPay', 'egydevinfo-down-payment-for-woocommerce' );
					} elseif ( 'wcdp_wallet' === $deposit_method ) {
						$wallet_provider_admin = WCDP_Plugin::get_wallet_provider();
						$deposit_title         = $wallet_provider_admin
							? $wallet_provider_admin
							: __( 'Mobile Wallet', 'egydevinfo-down-payment-for-woocommerce' );
					} else {
						$gateways      = WC()->payment_gateways()->payment_gateways();
						$deposit_title = isset( $gateways[ $deposit_method ] )
							? $gateways[ $deposit_method ]->get_title()
							: $deposit_method;
					}
					printf(
						/* translators: %s: Payment method name */
						esc_html__( 'Deposit paid via: %s', 'egydevinfo-down-payment-for-woocommerce' ),
						esc_html( $deposit_title )
					);
					?>
					<br>
					<?php esc_html_e( 'Remaining: Cash on Delivery', 'egydevinfo-down-payment-for-woocommerce' ); ?>
				</p>
			</div>
			<?php else : ?>
			<div class="wcdp-admin-warning" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 10px; margin-bottom: 15px;">
				<strong style="color: #856404;">&#9888;&#65039; <?php esc_html_e( 'Important:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
				<span style="color: #856404;"><?php esc_html_e( 'Order total reflects down payment only. Remaining amount must be collected on delivery.', 'egydevinfo-down-payment-for-woocommerce' ); ?></span>
			</div>
			<?php endif; ?>

			<table class="wcdp-payment-table">
				<tr>
					<td><strong><?php esc_html_e( 'Original Order Total:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong></td>
					<td><?php echo wp_kses_post( wc_price( $original_total ) ); ?></td>
				</tr>
				<tr>
					<td>
						<strong><?php esc_html_e( 'Down Payment:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
						<small>(<?php echo esc_html( $type_label ); ?>)</small>
					</td>
					<td><span style="color: green; font-weight: bold;"><?php echo wp_kses_post( wc_price( $down_payment ) ); ?></span></td>
				</tr>
				<tr>
					<td><strong><?php esc_html_e( 'Remaining on Delivery:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong></td>
					<td><span style="color: #c00; font-weight: bold;"><?php echo wp_kses_post( wc_price( $remaining ) ); ?></span></td>
				</tr>
			</table>

			<p class="wcdp-refund-info" style="background: #f0f0f1; padding: 8px; margin-top: 10px; border-radius: 3px; font-size: 12px;">
				<strong><?php esc_html_e( 'Refund Limit:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
				<?php
				printf(
					/* translators: %s: Maximum refundable amount */
					esc_html__( 'Maximum refundable: %s (down payment only)', 'egydevinfo-down-payment-for-woocommerce' ),
					wp_kses_post( wc_price( $down_payment ) )
				);
				?>
			</p>
		</div>
		<?php
		// CSS is enqueued via WCDP_Loader::enqueue_admin_assets() — no inline <style> block here.
	}

	/**
	 * Add meta box to order edit page
	 *
	 * @return void
	 */
	public function add_order_meta_box() {
		// The plugin header claims WC 5.0+ support, but the HPOS container class
		// used below didn't exist before WC 6.x. Guard it so stores on an older
		// WooCommerce version don't get a fatal error on every order edit screen.
		$screen = 'shop_order';
		if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) ) {
			$screen = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
				? wc_get_page_screen_id( 'shop-order' )
				: 'shop_order';
		}

		add_meta_box(
			'wcdp_order_meta_box',
			__( 'Down Payment Information', 'egydevinfo-down-payment-for-woocommerce' ),
			array( $this, 'render_order_meta_box' ),
			$screen,
			'side',
			'high'
		);
	}

	/**
	 * Render order meta box content
	 *
	 * @param WP_Post|WC_Order $post_or_order Post object or Order object (HPOS).
	 * @return void
	 */
	public function render_order_meta_box( $post_or_order ) {
		// Get order object (HPOS compatible)
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Order not found.', 'egydevinfo-down-payment-for-woocommerce' ) . '</p>';
			return;
		}

		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			echo '<p>' . esc_html__( 'This is not a down payment order.', 'egydevinfo-down-payment-for-woocommerce' ) . '</p>';
			return;
		}

		$original_total = $order->get_meta( '_original_order_total' );
		$down_payment   = $order->get_meta( '_down_payment_paid' );
		$remaining      = $order->get_meta( '_remaining_amount' );

		?>
		<div class="wcdp-meta-box-content">
			<div class="wcdp-admin-notice" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 8px; margin-bottom: 12px;">
				<strong style="color: #856404;"><?php esc_html_e( 'Important:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong>
				<span style="color: #856404;"><?php esc_html_e( 'Order total reflects down payment only. Remaining amount must be collected on delivery.', 'egydevinfo-down-payment-for-woocommerce' ); ?></span>
			</div>
			<p>
				<strong><?php esc_html_e( 'Original Total:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong><br>
				<?php echo wp_kses_post( wc_price( $original_total ) ); ?>
			</p>
			<p>
				<strong><?php esc_html_e( 'Paid (Down Payment):', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong><br>
				<span style="color: green;"><?php echo wp_kses_post( wc_price( $down_payment ) ); ?></span>
			</p>
			<p>
				<strong><?php esc_html_e( 'Remaining:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong><br>
				<span style="color: #c00;"><?php echo wp_kses_post( wc_price( $remaining ) ); ?></span>
			</p>
			<hr>
			<p class="wcdp-notice">
				<em><?php esc_html_e( 'Collect remaining amount upon delivery.', 'egydevinfo-down-payment-for-woocommerce' ); ?></em>
			</p>
			<p class="wcdp-refund-notice" style="background: #f0f0f1; padding: 8px; margin-top: 10px; border-radius: 3px;">
				<strong><?php esc_html_e( 'Refund Note:', 'egydevinfo-down-payment-for-woocommerce' ); ?></strong><br>
				<small><?php
				printf(
					/* translators: %s: Maximum refundable amount */
					esc_html__( 'Maximum refundable amount: %s (down payment only)', 'egydevinfo-down-payment-for-woocommerce' ),
					wp_kses_post( wc_price( $down_payment ) )
				);
				?></small>
			</p>
		</div>
		<?php
	}

	/**
	 * Display down payment info in order emails
	 *
	 * @param WC_Order $order         Order object.
	 * @param bool     $sent_to_admin Whether email is sent to admin.
	 * @param bool     $plain_text    Whether email is plain text.
	 * @param WC_Email $email         Email object.
	 * @return void
	 */
	public function display_email_order_meta( $order, $sent_to_admin, $plain_text, $email = null ) {
		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		$original_total = $order->get_meta( '_original_order_total' );
		$down_payment   = $order->get_meta( '_down_payment_paid' );
		$remaining      = $order->get_meta( '_remaining_amount' );

		if ( $plain_text ) {
			// Plain text email format.
			// FIX: wp_strip_all_tags() is a sanitizer, not an escaper — PCP flags
			// it as OutputNotEscaped. esc_html() is the correct escaping function
			// and also strips tags, so wrapping with it satisfies PCP and PHPCS.
			echo "\n\n";
			echo "===========================================\n";
			echo esc_html__( 'DOWN PAYMENT DETAILS', 'egydevinfo-down-payment-for-woocommerce' ) . "\n";
			echo "===========================================\n";
			/* translators: %s: Original order total */
			printf( esc_html__( 'Original Order Total: %s', 'egydevinfo-down-payment-for-woocommerce' ) . "\n", esc_html( wp_strip_all_tags( wc_price( $original_total ) ) ) );
			/* translators: %s: Down payment amount */
			printf( esc_html__( 'Amount Paid Now: %s', 'egydevinfo-down-payment-for-woocommerce' ) . "\n", esc_html( wp_strip_all_tags( wc_price( $down_payment ) ) ) );
			/* translators: %s: Remaining amount */
			printf( esc_html__( 'Remaining on Delivery: %s', 'egydevinfo-down-payment-for-woocommerce' ) . "\n", esc_html( wp_strip_all_tags( wc_price( $remaining ) ) ) );
			echo "===========================================\n\n";
		} else {
			// HTML email format
			?>
			<div class="wcdp-email-breakdown" style="margin: 20px 0; padding: 15px; background: #f8f8f8; border: 1px solid #ddd; border-radius: 4px;">
				<h3 style="margin: 0 0 15px; padding: 0; font-size: 16px; color: #333;">
					<?php esc_html_e( 'Payment Breakdown', 'egydevinfo-down-payment-for-woocommerce' ); ?>
				</h3>
				<table style="width: 100%; border-collapse: collapse;">
					<tr>
						<td style="padding: 8px 0; border-bottom: 1px solid #eee;">
							<?php esc_html_e( 'Order Total', 'egydevinfo-down-payment-for-woocommerce' ); ?>
						</td>
						<td style="padding: 8px 0; border-bottom: 1px solid #eee; text-align: right;">
							<?php echo wp_kses_post( wc_price( $original_total ) ); ?>
						</td>
					</tr>
					<tr>
						<td style="padding: 8px 0; border-bottom: 1px solid #eee; color: green; font-weight: bold;">
							<?php esc_html_e( 'Amount Paid Now', 'egydevinfo-down-payment-for-woocommerce' ); ?>
						</td>
						<td style="padding: 8px 0; border-bottom: 1px solid #eee; text-align: right; color: green; font-weight: bold;">
							<?php echo wp_kses_post( wc_price( $down_payment ) ); ?>
						</td>
					</tr>
					<tr>
						<td style="padding: 8px 0; color: #c00; font-weight: bold;">
							<?php esc_html_e( 'Remaining on Delivery', 'egydevinfo-down-payment-for-woocommerce' ); ?>
						</td>
						<td style="padding: 8px 0; text-align: right; color: #c00; font-weight: bold;">
							<?php echo wp_kses_post( wc_price( $remaining ) ); ?>
						</td>
					</tr>
				</table>
			</div>
			<?php
		}
	}

	/**
	 * Display down payment info on thank you page
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public function display_frontend_order_meta( $order ) {
		$this->display_customer_order_breakdown( $order );
	}

	/**
	 * Display down payment info on my account order view
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function display_myaccount_order_meta( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->display_customer_order_breakdown( $order );
		}
	}

	/**
	 * Display customer-facing order breakdown
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	private function display_customer_order_breakdown( $order ) {
		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		$original_total = $order->get_meta( '_original_order_total' );
		$down_payment   = $order->get_meta( '_down_payment_paid' );
		$remaining      = $order->get_meta( '_remaining_amount' );
		$is_cod_deposit = 'yes' === $order->get_meta( '_wcdp_is_cod_deposit_order' );
		$deposit_method = $order->get_meta( '_wcdp_deposit_payment_method' );

		?>
		<section class="wcdp-order-breakdown woocommerce-order-details">
			<h2 class="woocommerce-order-details__title"><?php esc_html_e( 'Payment Details', 'egydevinfo-down-payment-for-woocommerce' ); ?></h2>
			<table class="woocommerce-table woocommerce-table--order-details shop_table order_details">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order Total', 'egydevinfo-down-payment-for-woocommerce' ); ?></th>
						<td><?php echo wp_kses_post( wc_price( $original_total ) ); ?></td>
					</tr>
					<tr class="wcdp-paid">
						<th scope="row"><?php esc_html_e( 'Amount Paid', 'egydevinfo-down-payment-for-woocommerce' ); ?></th>
						<td><strong><?php echo wp_kses_post( wc_price( $down_payment ) ); ?></strong></td>
					</tr>
					<tr class="wcdp-remaining">
						<th scope="row"><?php esc_html_e( 'Remaining on Delivery', 'egydevinfo-down-payment-for-woocommerce' ); ?></th>
						<td><strong><?php echo wp_kses_post( wc_price( $remaining ) ); ?></strong></td>
					</tr>
				</tbody>
			</table>
		</section>

		<?php
		// Show deposit payment instructions when the customer chose a custom deposit method
		if ( $is_cod_deposit && in_array( $deposit_method, array( 'wcdp_instapay', 'wcdp_wallet' ), true ) ) {
			$this->display_deposit_payment_instructions( $order, $deposit_method, $down_payment );
		}
	}

	/**
	 * Display deposit payment instructions on the thank-you and my-account order pages.
	 *
	 * Shows the payment link / wallet number and a WhatsApp "send proof" button so
	 * the customer knows exactly how to complete their deposit and confirm it.
	 *
	 * @param WC_Order $order          Order object.
	 * @param string   $deposit_method Virtual deposit method ID ('wcdp_instapay' or 'wcdp_wallet').
	 * @param float    $down_payment   Deposit amount.
	 * @return void
	 */
	private function display_deposit_payment_instructions( $order, $deposit_method, $down_payment ) {
		$order_number = $order->get_order_number();

		if ( 'wcdp_instapay' === $deposit_method ) {
			$instapay_link = WCDP_Plugin::get_instapay_link();
			$whatsapp_num  = WCDP_Plugin::get_instapay_whatsapp();
			/* translators: %s: order number */
			$wa_text = rawurlencode( sprintf( __( 'Deposit proof for Order #%s', 'egydevinfo-down-payment-for-woocommerce' ), $order_number ) );

			?>
			<section class="wcdp-deposit-instructions woocommerce-order-details">
				<h2 class="woocommerce-order-details__title">
					&#x1F4B3; <?php esc_html_e( 'Complete Your Deposit', 'egydevinfo-down-payment-for-woocommerce' ); ?>
				</h2>
				<p>
					<?php
					printf(
						/* translators: %s: deposit amount */
						esc_html__( 'Please send %s via InstaPay to complete your deposit.', 'egydevinfo-down-payment-for-woocommerce' ),
						wp_kses_post( wc_price( $down_payment ) )
					);
					?>
				</p>
				<?php if ( $instapay_link ) : ?>
				<p>
					<a href="<?php echo esc_url( $instapay_link ); ?>"
					   target="_blank"
					   rel="noopener noreferrer"
					   class="button alt wcdp-pay-instapay-btn">
						<?php esc_html_e( 'Pay via InstaPay', 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</a>
				</p>
				<?php endif; ?>
				<?php if ( $whatsapp_num ) : ?>
				<p><?php esc_html_e( 'After paying, please send the payment screenshot via WhatsApp so we can confirm your order:', 'egydevinfo-down-payment-for-woocommerce' ); ?></p>
				<p>
					<a href="https://wa.me/<?php echo esc_attr( $whatsapp_num ); ?>?text=<?php echo $wa_text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rawurlencode output is already safe ?>"
					   target="_blank"
					   rel="noopener noreferrer"
					   class="button wcdp-whatsapp-btn">
						&#x1F4F1; <?php esc_html_e( 'Send Payment Proof via WhatsApp', 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</a>
				</p>
				<?php endif; ?>
			</section>
			<?php

		} elseif ( 'wcdp_wallet' === $deposit_method ) {
			$wallet_provider = WCDP_Plugin::get_wallet_provider();
			$wallet_number   = WCDP_Plugin::get_wallet_number();
			$whatsapp_num    = WCDP_Plugin::get_wallet_whatsapp();
			$provider_label  = $wallet_provider
				? $wallet_provider
				: __( 'Mobile Wallet', 'egydevinfo-down-payment-for-woocommerce' );
			/* translators: %s: order number */
			$wa_text = rawurlencode( sprintf( __( 'Deposit proof for Order #%s', 'egydevinfo-down-payment-for-woocommerce' ), $order_number ) );

			?>
			<section class="wcdp-deposit-instructions woocommerce-order-details">
				<h2 class="woocommerce-order-details__title">
					&#x1F4B3; <?php esc_html_e( 'Complete Your Deposit', 'egydevinfo-down-payment-for-woocommerce' ); ?>
				</h2>
				<p>
					<?php
					printf(
						/* translators: 1: deposit amount, 2: wallet provider name */
						esc_html__( 'Please send %1$s via %2$s to complete your deposit.', 'egydevinfo-down-payment-for-woocommerce' ),
						wp_kses_post( wc_price( $down_payment ) ),
						esc_html( $provider_label )
					);
					?>
				</p>
				<?php if ( $wallet_number ) : ?>
				<p class="wcdp-wallet-number-display">
					<strong><?php echo esc_html( $wallet_number ); ?></strong>
				</p>
				<?php endif; ?>
				<?php if ( $whatsapp_num ) : ?>
				<p><?php esc_html_e( 'After paying, please send the payment screenshot via WhatsApp so we can confirm your order:', 'egydevinfo-down-payment-for-woocommerce' ); ?></p>
				<p>
					<a href="https://wa.me/<?php echo esc_attr( $whatsapp_num ); ?>?text=<?php echo $wa_text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rawurlencode output is already safe ?>"
					   target="_blank"
					   rel="noopener noreferrer"
					   class="button wcdp-whatsapp-btn">
						&#x1F4F1; <?php esc_html_e( 'Send Payment Proof via WhatsApp', 'egydevinfo-down-payment-for-woocommerce' ); ?>
					</a>
				</p>
				<?php endif; ?>
			</section>
			<?php
		}
	}

	/**
	 * Format order total display in admin list
	 *
	 * @param string   $formatted_total Formatted total.
	 * @param WC_Order $order           Order object.
	 * @return string
	 */
	public function format_admin_order_total( $formatted_total, $order ) {
		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return $formatted_total;
		}

		$remaining = $order->get_meta( '_remaining_amount' );

		if ( $remaining > 0 ) {
			$formatted_total .= sprintf(
				' <small style="color: #c00;">(%s %s)</small>',
				esc_html__( 'Remaining:', 'egydevinfo-down-payment-for-woocommerce' ),
				wp_kses_post( wc_price( $remaining ) )
			);
		}

		return $formatted_total;
	}

	/**
	 * Limit refund amount display to down payment only
	 *
	 * This caps the displayed refunded amount to the down payment,
	 * helping prevent confusion in admin.
	 *
	 * @param float    $total_refunded Total refunded amount.
	 * @param WC_Order $order          Order object.
	 * @return float
	 */
	public function limit_refund_amount( $total_refunded, $order ) {
		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return $total_refunded;
		}

		// Get the down payment amount (maximum refundable)
		$down_payment = (float) $order->get_meta( '_down_payment_paid' );

		// Cap the displayed refund to down payment amount
		if ( $total_refunded > $down_payment ) {
			return $down_payment;
		}

		return $total_refunded;
	}

	/**
	 * Add warning note when refund is created on down payment order
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 * @return void
	 */
	public function add_refund_warning_note( $order_id, $refund_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Check if this is a down payment order
		if ( 'yes' !== $order->get_meta( '_down_payment_enabled' ) ) {
			return;
		}

		$down_payment   = (float) $order->get_meta( '_down_payment_paid' );
		$total_refunded = (float) $order->get_total_refunded();

		// If refund exceeds down payment, add warning
		if ( $total_refunded > $down_payment ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Total refunded, 2: Down payment amount */
					__( 'Warning: Total refunded (%1$s) exceeds the down payment amount (%2$s). The remaining amount was never collected online.', 'egydevinfo-down-payment-for-woocommerce' ),
					wc_price( $total_refunded ),
					wc_price( $down_payment )
				),
				0,
				true
			);
		}
	}

	/**
	 * Maybe show refund warning in admin
	 *
	 * @param bool     $render   Whether to render refunds.
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order object.
	 * @return bool
	 */
	public function maybe_show_refund_warning( $render, $order_id, $order = null ) {
		// This filter just passes through - warning is shown via meta box
		return $render;
	}

	/**
	 * Check if an order is a down payment order
	 *
	 * @param int|WC_Order $order Order ID or object.
	 * @return bool
	 */
	public static function is_down_payment_order( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order ) {
			return false;
		}

		return 'yes' === $order->get_meta( '_down_payment_enabled' );
	}

	/**
	 * Get down payment order data
	 *
	 * @param int|WC_Order $order Order ID or object.
	 * @return array|false
	 */
	public static function get_order_down_payment_data( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order || ! self::is_down_payment_order( $order ) ) {
			return false;
		}

		return array(
			'enabled'        => $order->get_meta( '_down_payment_enabled' ),
			'type'           => $order->get_meta( '_down_payment_type' ),
			'value'          => $order->get_meta( '_down_payment_value' ),
			'paid'           => $order->get_meta( '_down_payment_paid' ),
			'remaining'      => $order->get_meta( '_remaining_amount' ),
			'original_total' => $order->get_meta( '_original_order_total' ),
		);
	}
}
