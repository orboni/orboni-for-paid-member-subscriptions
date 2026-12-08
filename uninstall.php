<?php

// Deleted from the Plugins screen: the gateway's settings go (its keys and
// signing secrets with them), Paid Member Subscriptions' Active Payment
// Gateways no longer name it, and its scheduled read-backs are dropped.
// Payments keep their transaction, status, logs and Orboni's session ids, and
// subscriptions what they were given: they are the site's records.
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
