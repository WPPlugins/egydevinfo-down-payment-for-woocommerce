/**
 * Down Payment for COD & Gateways - Checkout JavaScript
 *
 * Handles dynamic recalculation of totals when payment method changes.
 *
 * @package WC_Down_Payment
 */

(function($) {
    'use strict';

    /**
     * WCDP Checkout Handler
     */
    var WCDP_Checkout = {

        /**
         * Initialize the checkout handler
         */
        init: function() {
            // Check if we have the required params
            if (typeof wcdp_params === 'undefined') {
                console.warn('WCDP: Missing configuration parameters');
                return;
            }

            // Only run if down payment is enabled
            if (!wcdp_params.is_enabled) {
                return;
            }

            this.bindEvents();
            this.checkInitialPaymentMethod();
        },

        /**
         * Bind event listeners
         */
        bindEvents: function() {
            var self = this;

            // Listen for payment method changes
            $(document.body).on('payment_method_selected', function() {
                self.handlePaymentMethodChange();
            });

            // Also listen for direct radio button changes
            $(document.body).on('change', 'input[name="payment_method"]', function() {
                self.handlePaymentMethodChange();
            });

            // Listen for payment choice changes (partial vs full)
            $(document.body).on('change', 'input[name="wcdp_payment_choice"]', function() {
                self.handlePaymentChoiceChange();
            });

            // Listen for deposit payment method changes
            $(document.body).on('change', 'input[name="wcdp_deposit_payment_method"]', function() {
                self.handleDepositMethodChange();
            });

            // Listen for checkout updates (WooCommerce AJAX)
            $(document.body).on('updated_checkout', function() {
                self.onCheckoutUpdated();
            });

            // Listen for cart fragments refresh
            $(document.body).on('wc_fragments_refreshed', function() {
                self.onFragmentsRefreshed();
            });
        },

        /**
         * Check initial payment method on page load
         */
        checkInitialPaymentMethod: function() {
            var selectedMethod = $('input[name="payment_method"]:checked').val();

            if (selectedMethod) {
                this.updateBreakdownVisibility(selectedMethod);
            }
        },

        /**
         * Handle payment method change
         */
        handlePaymentMethodChange: function() {
            var selectedMethod = $('input[name="payment_method"]:checked').val();

            if (!selectedMethod) {
                return;
            }

            // Add loading state
            this.setLoadingState(true);

            // Update visibility based on selected method
            this.updateBreakdownVisibility(selectedMethod);

            // Also update payment choice visibility
            this.updatePaymentChoiceVisibility(selectedMethod);

            // Trigger WooCommerce checkout update
            $(document.body).trigger('update_checkout');
        },

        /**
         * Handle payment choice change (partial vs full)
         */
        handlePaymentChoiceChange: function() {
            var choice = $('input[name="wcdp_payment_choice"]:checked').val();

            // Add loading state
            this.setLoadingState(true);

            // Update breakdown visibility based on choice
            if (choice === 'full') {
                $('.wcdp-breakdown').hide();  // hides the <tr> wrapper
                $('#wcdp-deposit-payment-methods').hide();
            }

            // Trigger WooCommerce checkout update to recalculate totals
            $(document.body).trigger('update_checkout');
        },

        /**
         * Handle deposit payment method change
         */
        handleDepositMethodChange: function() {
            // Toggle .wcdp-selected so the instruction block shows immediately
            // (before the AJAX fragment response arrives).
            var $items = $('.wcdp-deposit-gateway-item');
            $items.removeClass('wcdp-selected');
            $('input[name="wcdp_deposit_payment_method"]:checked')
                .closest('.wcdp-deposit-gateway-item')
                .addClass('wcdp-selected');

            // Persist the selection via WooCommerce AJAX.
            $(document.body).trigger('update_checkout');
        },

        /**
         * Update payment choice section visibility based on payment method
         *
         * @param {string} method Selected payment method ID
         */
        updatePaymentChoiceVisibility: function(method) {
            var $paymentChoice = $('#wcdp-payment-choice');
            var $depositMethods = $('#wcdp-deposit-payment-methods');

            // Show payment choice for all allowed gateways including COD
            if (this.isGatewayAllowed(method)) {
                $paymentChoice.show();
                // Update the data attribute for COD-specific behavior
                if (method === 'cod') {
                    $paymentChoice.attr('data-is-cod', 'yes');
                } else {
                    $paymentChoice.attr('data-is-cod', 'no');
                }
            } else {
                $paymentChoice.hide();
                $depositMethods.hide();
            }
        },

        /**
         * Update breakdown visibility based on payment method
         *
         * @param {string} method Selected payment method ID
         */
        updateBreakdownVisibility: function(method) {
            var isAllowed = this.isGatewayAllowed(method);
            var $row  = $('.wcdp-breakdown');
            var $card = $('.wcdp-breakdown-card');

            if (isAllowed) {
                $row.show();
                $card.addClass('wcdp-animate');
                setTimeout(function() {
                    $card.removeClass('wcdp-animate');
                }, 500);
            } else {
                $row.hide();
            }
        },

        /**
         * Check if a gateway is allowed for down payment
         *
         * @param {string} gatewayId Gateway ID
         * @return {boolean}
         */
        isGatewayAllowed: function(gatewayId) {
            if (!wcdp_params.allowed_gateways || !Array.isArray(wcdp_params.allowed_gateways)) {
                return false;
            }

            return wcdp_params.allowed_gateways.indexOf(gatewayId) !== -1;
        },

        /**
         * Set loading state on breakdown
         *
         * @param {boolean} isLoading Loading state
         */
        setLoadingState: function(isLoading) {
            var $card = $('.wcdp-breakdown-card');
            var $orderReview = $('#order_review');

            if (isLoading) {
                $card.addClass('wcdp-updating');
                $orderReview.addClass('wcdp-updating');
            } else {
                $card.removeClass('wcdp-updating');
                $orderReview.removeClass('wcdp-updating');
            }
        },

        /**
         * Handle checkout updated event
         */
        onCheckoutUpdated: function() {
            this.setLoadingState(false);

            var selectedMethod = $('input[name="payment_method"]:checked').val();

            if (selectedMethod) {
                // Update visibility based on selected method
                this.updateBreakdownVisibility(selectedMethod);
                this.updatePaymentChoiceVisibility(selectedMethod);
            }
        },

        /**
         * Handle fragments refreshed event
         */
        onFragmentsRefreshed: function() {
            this.setLoadingState(false);
        },

    };

    /**
     * Initialize on document ready
     */
    $(document).ready(function() {
        WCDP_Checkout.init();
    });

    /**
     * Expose to global scope for debugging
     */
    window.WCDP_Checkout = WCDP_Checkout;

})(jQuery);
