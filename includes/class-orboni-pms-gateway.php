<?php

defined('ABSPATH') || exit;

/**
 * The gateway as Paid Member Subscriptions lists it (Settings → Payments →
 * Gateways → Active Payment Gateways). A checkout sent with it is handed to
 * {@see Orboni_PMS_Checkout::process()}, which sends the member to Orboni's
 * payment page.
 *
 * It supports a sign-up fee, charged in the first payment as Paid Member
 * Subscriptions charges it, and nothing that charges again: no
 * `recurring_payments` (the forms hide it while "Automatically renew" is
 * ticked or the plan always renews, and Paid Member Subscriptions refuses
 * such a checkout with it), no `subscription_free_trial` (a plan's trial is
 * not given with it: its forms hide it for such a plan), no
 * `billing_cycles` (payment installments), no `plugin_scheduled_payments`.
 * A subscription paid with it runs to its end, and the member renews it
 * from their account.
 */
class Orboni_PMS_Gateway extends PMS_Payment_Gateway
{
    public function init()
    {
        $this->supports = ['subscription_sign_up_fee'];
    }

    public function process_sign_up()
    {
        Orboni_PMS_Checkout::process($this);
    }

    /** Webhooks arrive at the plugin's own REST route ({@see Orboni_PMS_Webhook}), not Paid Member Subscriptions' listener. */
    public function process_webhooks() {}
}
