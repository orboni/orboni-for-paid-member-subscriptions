<?php

// Deleted from the Plugins screen: the gateway's settings go (its keys and
// signing secrets with them), Paid Member Subscriptions' Active Payment
// Gateways no longer name it, and its scheduled read-backs and closes are
// dropped, with the closes kept for them (a paid payment's other pages, the
// pages a member's "Abandon" left open) and the locks an interrupted request
// left. Payments keep their transaction, status, logs and Orboni's session
// ids, and subscriptions what they were given: they are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('orboni_pms_settings');

$orboni_pms_payments = get_option('pms_payments_settings');
if (is_array($orboni_pms_payments)) {
    if (isset($orboni_pms_payments['active_pay_gates']) && is_array($orboni_pms_payments['active_pay_gates'])) {
        $orboni_pms_payments['active_pay_gates'] = array_values(array_diff($orboni_pms_payments['active_pay_gates'], ['orboni']));
    }
    if (isset($orboni_pms_payments['default_payment_gateway']) && $orboni_pms_payments['default_payment_gateway'] === 'orboni') {
        unset($orboni_pms_payments['default_payment_gateway']);
    }
    update_option('pms_payments_settings', $orboni_pms_payments);
}

wp_unschedule_hook('orboni_paid_member_subscriptions_check_payment');
wp_unschedule_hook('orboni_paid_member_subscriptions_close_pages');

global $wpdb;

$orboni_pms_meta = $wpdb->prefix.'pms_paymentmeta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paid Member Subscriptions' payment meta table: the closes kept there are the plugin's alone; Paid Member Subscriptions itself may be gone already.
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orboni_pms_meta))) === $orboni_pms_meta) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key IN (%s, %s)', $orboni_pms_meta, '_orboni_close', '_orboni_cancel_spared'));
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_pms_lock_').'%'));
