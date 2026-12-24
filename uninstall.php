<?php
/**
 * Uninstall handler
 *
 * This file runs when the plugin is deleted from WordPress admin.
 * It cleans up all plugin data from the database.
 *
 * @package WCDP
 */

// If uninstall is not called from WordPress, exit
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean up plugin options
 */
function wcdp_uninstall_cleanup() {
    global $wpdb;

    // Delete plugin options
    $options = array(
        'wcdp_enabled',
        'wcdp_type',
        'wcdp_value',
        'wcdp_allowed_gateways',
        // wcdp_allow_full_payment: the admin field for this was removed (it was
        // never actually read anywhere), but stores that had it saved still have
        // the option row - clean it up too.
        'wcdp_allow_full_payment',
    );

    foreach ( $options as $option ) {
        delete_option( $option );
    }

    // Delete transients
    delete_transient( 'wcdp_gateways_cache' );

    // Optionally delete order meta (uncomment if you want to remove all order meta on uninstall)
    // WARNING: This will permanently delete all down payment data from orders
    /*
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s, %s, %s)",
            '_down_payment_enabled',
            '_down_payment_type',
            '_down_payment_value',
            '_down_payment_paid',
            '_remaining_amount',
            '_original_order_total'
        )
    );

    // For HPOS compatibility - delete from wc_orders_meta if exists
    if ( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}wc_orders_meta'" ) ) {
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key IN (%s, %s, %s, %s, %s, %s)",
                '_down_payment_enabled',
                '_down_payment_type',
                '_down_payment_value',
                '_down_payment_paid',
                '_remaining_amount',
                '_original_order_total'
            )
        );
    }
    */

    // Clear any cached data
    wp_cache_flush();
}

// Run cleanup
wcdp_uninstall_cleanup();
