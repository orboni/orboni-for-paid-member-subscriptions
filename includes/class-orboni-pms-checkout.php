<?php

defined('ABSPATH') || exit;

/**
 * A payment's page at Orboni. Paid Member Subscriptions' forms (sign-up,
 * new subscription, renewal, plan change, retry) choose the payment method;
 * before Paid Member Subscriptions saves anything, {@see validate()} refuses
 * what crypto cannot take; once it has saved the pending payment and hands
 * the checkout to the gateway, {@see process()} opens its page and sends the
 * member there. The payment's "Pay with crypto" link comes here too; the
 * payment then follows what is paid ({@see Orboni_PMS_Payments}).
 */
class Orboni_PMS_Checkout
{
    /**
     * Time a payment page must still have to be reused when the member opens
     * it again: less, and they get a new one. A page Orboni still calls open
     * may be past its time (held open while a network cannot be read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /**
     * The visitor's tries to make a page (`orboni_paid_member_subscriptions_limits`):
     * `visitor`, in `window` seconds, each counted when Orboni is asked, made or refused.
     */
    public const LIMITS = ['visitor' => 20, 'window' => 600];

    public static function register()
    {
        // Before Paid Member Subscriptions saves the user, the subscription or the payment (its own checks have run).
        add_action('pms_process_checkout_validations', [self::class, 'validate'], 20);
        // Once it has saved the payment of a new try: the subscription's earlier crypto pages nobody is paying closed.
        add_action('pms_register_payment', [self::class, 'saved'], 20, 1);
        // Off the forms while it cannot take a payment (no key of Test Mode's mode, a currency Orboni does not take).
        add_filter('pms_active_payment_gateways', [self::class, 'offered'], 20, 2);
        // The line under Crypto on the forms, shown while it is chosen.
        add_filter('pms_output_payment_gateway_input_radio', [self::class, 'input'], 20, 2);
        add_filter('pms_output_payment_gateway_input_hidden', [self::class, 'input'], 20, 2);
        add_action('pms_get_output_payment_gateways_after_paygates', [self::class, 'line'], 20, 2);
        // Why a checkout handed to crypto made no page, on Paid Member Subscriptions' own error page.
        add_filter('pms_payment_error_message', [self::class, 'error_message'], 30, 3);
    }

    /**
     * Crypto off the forms while it cannot take a payment: no secret key of
     * the current mode, or Paid Member Subscriptions' currency one Orboni does
     * not take; and off Profile Builder's register form, which Paid Member
     * Subscriptions processes inside Profile Builder's own save and answers
     * by script ({@see profile_builder()}). The settings screen still lists
     * it, so its settings can be reached; a form sent with it anyway is
     * refused ({@see validate()}).
     *
     * @param  mixed  $gateways
     * @return mixed
     */
    public static function offered($gateways, $form_location = '')
    {
        if (! is_array($gateways) || ! in_array(Orboni_PMS_Settings::ID, $gateways, true) || (Orboni_PMS_Settings::is_ready() && ! self::profile_builder($form_location))) {
            return $gateways;
        }

        return array_values(array_diff($gateways, [Orboni_PMS_Settings::ID]));
    }

    /**
     * A Profile Builder register form carrying Paid Member Subscriptions'
     * plans: its fields are saved, and the checkout run, inside Profile
     * Builder's own save, which answers by script; a payment page there is
     * not offered.
     */
    public static function profile_builder($form_location = '')
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only which form the request came from.
        $type = isset($_REQUEST['form_type']) && is_string($_REQUEST['form_type']) ? sanitize_key(wp_unslash($_REQUEST['form_type'])) : '';

        return $form_location === 'wppb_register' || $type === 'wppb' || doing_filter('wppb_check_form_field_subscription-plans')
            || doing_action('wppb_save_form_field') || doing_action('wppb_backend_save_form_field');
    }

    /**
     * Crypto's choice on the form marked as one with a line of its own, which
     * Paid Member Subscriptions' script shows while it is chosen.
     *
     * @param  mixed  $html
     * @param  mixed  $slug
     * @return mixed
     */
    public static function input($html, $slug = '')
    {
        if ($slug !== Orboni_PMS_Settings::ID || ! is_string($html) || strpos($html, 'data-type=') !== false) {
            return $html;
        }

        return (string) preg_replace('#(<input\b[^>]*?)\s*/?>#', '$1 data-type="extra_fields" />', $html, 1);
    }

    /** The line under Crypto: where the member pays, and that the subscription does not renew by itself. */
    public static function line($settings = [], $form_location = '')
    {
        if (! Orboni_PMS_Settings::enabled() || ! Orboni_PMS_Settings::is_ready() || self::profile_builder((string) $form_location)) {
            return;
        }
        echo '<div class="pms-paygate-extra-fields pms-paygate-extra-fields-'.esc_attr(Orboni_PMS_Settings::ID).'"><p class="orboni-pms-note">'
            .esc_html__('After you send this form, you pay in USDT, USDC, BTC, ETH or another coin on Orboni\'s payment page, then come back here. A crypto payment does not renew by itself: you renew your subscription from your account.', 'orboni-for-paid-member-subscriptions')
            .'</p></div>';
    }

    /**
     * What crypto cannot take, refused before Paid Member Subscriptions saves
     * anything: a currency Orboni does not take, no key, crypto not switched
     * on, under $1 in dollars, too many tries from one visitor. And, whichever
     * payment method is chosen, a new try for a subscription whose earlier
     * crypto payment has money on its way, held or part paid, paid and not
     * recorded yet, a step not done, a page that cannot be read just now, or
     * an open page with a coin chosen on it (the member may be paying it):
     * that payment would complete the subscription, and the new one pay it
     * twice. A crypto try whose page ran out, or that nobody is paying,
     * stops nothing: its page is closed once the new payment is saved
     * ({@see saved()}).
     *
     * Only for a form nothing else refused (Paid Member Subscriptions' own
     * checks run first).
     */
    public static function validate()
    {
        if (! function_exists('pms_errors') || pms_errors()->get_error_codes() !== []) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Paid Member Subscriptions checked the form's nonce before this action.
        $gateway = isset($_POST['pay_gate']) && is_string($_POST['pay_gate']) ? sanitize_key(wp_unslash($_POST['pay_gate'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $location = (string) PMS_Form_Handler::get_request_form_location();

        $subscription = self::target_subscription($location);
        if ($subscription > 0) {
            foreach (Orboni_PMS_Payments::subscription_payments($subscription, 0, true) as $earlier) {
                $picked = [];
                $why = self::attempt_refusal($earlier, $picked);
                if ($why === 'picking') {
                    // The way back to the page with a coin chosen on it: the payment's "Pay with crypto" link, which opens
                    // it again, for its current page; the page itself for an older one.
                    $back = Orboni_PMS_Plugin::back_to($earlier, $picked);
                    pms_errors()->add('payment_gateway', esc_html(self::refusal($why)).' <a class="orboni-pms-back" href="'.esc_url($back !== '' ? $back : Orboni_PMS_Plugin::return_url($earlier, 'pay')).'">'.esc_html__('Go back to the payment page', 'orboni-for-paid-member-subscriptions').'</a>');

                    return;
                }
                if ($why !== '') {
                    self::error($why);

                    return;
                }
            }
        }
        if ($gateway !== Orboni_PMS_Settings::ID) {
            return;
        }

        $currency = Orboni_PMS_Settings::currency();
        $why = '';
        if (! Orboni_PMS_Settings::supports_currency($currency)) {
            $why = 'currency';
        } elseif (! Orboni_PMS_Settings::is_ready() || ! Orboni_PMS_Settings::enabled()) {
            $why = 'unavailable';
        } elseif (! isset(Orboni_PMS_Payments::KINDS[$location]) || self::profile_builder($location)) {
            $why = 'form';
        } elseif (self::bumps()) {
            $why = 'bundle';
        } elseif ($currency === 'USD' && self::estimate($location) < Orboni_PMS_Settings::MIN_CENTS) {
            $why = 'minimum_usd';
        } elseif (! self::allowed(false)) {
            $why = 'busy';
        }
        if ($why !== '') {
            self::error($why, $currency);
        }
    }

    /**
     * Plans added to the checkout by Paid Member Subscriptions' Order Bumps
     * add-on: its boxes `pms_order_bumps[]`, as Paid Member Subscriptions'
     * own scripts read them (the add-on itself was not tried). One payment
     * for several plans is the add-on's to apply.
     */
    private static function bumps()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Paid Member Subscriptions checked the form's nonce before this action.
        $bumps = isset($_POST['pms_order_bumps']) ? array_map('absint', (array) wp_unslash($_POST['pms_order_bumps'])) : [];
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return array_filter($bumps) !== [];
    }

    /** An error on the form, where Paid Member Subscriptions shows its own about the payment method. */
    private static function error($code, $currency = '')
    {
        pms_errors()->add('payment_gateway', self::refusal($code, $currency));
    }

    /**
     * The member subscription a form acts on: the one an account form names
     * (renewal, plan change, retry), or the member's own on the plan chosen,
     * which Paid Member Subscriptions takes up again for a new subscription
     * (Profile Builder's email confirmation form too, whose member is named
     * by its activation key, signed in or not); 0 for a new one.
     */
    private static function target_subscription($location)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Paid Member Subscriptions checked the form's nonce before this action.
        $current = isset($_POST['pms_current_subscription']) && is_scalar($_POST['pms_current_subscription']) ? absint(wp_unslash($_POST['pms_current_subscription'])) : 0;
        $plan = isset($_POST['subscription_plans']) && is_scalar($_POST['subscription_plans']) ? absint(wp_unslash($_POST['subscription_plans'])) : 0;
        $key = isset($_REQUEST['activation_key']) && is_string($_REQUEST['activation_key']) ? sanitize_text_field(wp_unslash($_REQUEST['activation_key'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
        $user = get_current_user_id();
        if ($location === 'register_email_confirmation' && $key !== '' && function_exists('wppb_get_user_id_by_activation_key')) {
            // As Paid Member Subscriptions' handler of that form finds its member.
            $user = (int) wppb_get_user_id_by_activation_key($key);
        }
        if ($user <= 0) {
            return 0;
        }
        if ($current > 0) {
            $subscription = pms_get_member_subscription($current);

            return is_object($subscription) && (int) $subscription->user_id === $user ? (int) $subscription->id : 0;
        }
        if ($plan > 0 && function_exists('pms_get_member_subscriptions')) {
            $found = (array) pms_get_member_subscriptions(['user_id' => $user, 'subscription_plan_id' => $plan, 'number' => 1]);
            $subscription = $found[0] ?? null;

            return is_object($subscription) ? (int) $subscription->id : 0;
        }

        return 0;
    }

    /**
     * Why an earlier crypto payment of the subscription refuses a new try,
     * or '': its pages that could still take money read now and applied
     * (money that arrived since it was last read counts, and a payment found
     * paid is recorded), then its record ({@see record_refusal()}); a page
     * that cannot be read refuses it as "checking", and an open page with a
     * coin chosen on it as "picking" (that page in `$picked`).
     *
     * @param  array<string, mixed>  $picked
     */
    private static function attempt_refusal($payment_id, &$picked = [])
    {
        $busy = [];
        $pages = Orboni_PMS_Payments::read_open($payment_id, $busy);
        Orboni_PMS_Payments::fresh($payment_id);
        $why = self::record_refusal($payment_id);
        if ($why !== '') {
            return $why;
        }
        foreach ($busy as $session) {
            // Read while another request records it: on its way only for a page that pays the payment as it is now,
            // never for one paid short.
            if (self::money_moving($session)) {
                return self::arrived($payment_id, $session, 'again');
            }
        }
        if ($pages === null) {
            return 'checking';
        }
        foreach ($pages as $session) {
            if (($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid' && (int) ($session['expires_at'] ?? 0) > time()
                && ! empty($session['payment']) && Orboni_PMS_Payments::belongs($payment_id, $session)) {
                $picked = $session;

                return 'picking';
            }
        }

        return '';
    }

    /** What the payment's record says of its pages that refuses another try: paid, on its way, held, part paid, short; or ''. */
    private static function record_refusal($payment_id)
    {
        if (Orboni_PMS_Payments::paid_by_us($payment_id)) {
            return 'arrived';
        }
        if (Orboni_PMS_Payments::unfinished($payment_id) || Orboni_PMS_Payments::moving($payment_id)) {
            return 'again';
        }
        if (Orboni_PMS_Payments::held($payment_id)) {
            return 'held';
        }
        if (Orboni_PMS_Payments::part_paid_closed($payment_id)) {
            return 'part_paid';
        }
        if (Orboni_PMS_Payments::paid_short($payment_id)) {
            return 'settle';
        }

        return '';
    }

    /**
     * What the form's checkout will ask, in the currency's smallest unit, as
     * far as it can be known before anything is saved: the plan's price, its
     * sign-up fee where Paid Member Subscriptions charges one, less a valid
     * discount code (its own). An add-on that changes the amount (a tax, Pay
     * What You Want, a pro-rated credit) is counted once the payment is saved
     * ({@see process()}).
     */
    private static function estimate($location)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Paid Member Subscriptions checked the form's nonce before this action.
        $plan_id = isset($_POST['subscription_plans']) && is_scalar($_POST['subscription_plans']) ? absint(wp_unslash($_POST['subscription_plans'])) : 0;
        $code = isset($_POST['discount_code']) && is_string($_POST['discount_code']) ? sanitize_text_field(wp_unslash($_POST['discount_code'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $plan = pms_get_subscription_plan($plan_id);
        if (! is_object($plan) || empty($plan->id)) {
            return PHP_INT_MAX;
        }
        $amount = (float) $plan->price;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Paid Member Subscriptions' own filter, asked as its checkout asks it.
        $fee_locations = (array) apply_filters('pms_checkout_signup_fee_form_locations', ['register', 'new_subscription', 'retry_payment', 'register_email_confirmation', 'change_subscription', 'wppb_register'], $location, null);
        $fee = in_array($location, $fee_locations, true) ? (float) ($plan->sign_up_fee ?? 0) : 0.0;
        $amount += $fee;
        if ($code !== '' && function_exists('pms_in_get_discount_by_code') && function_exists('pms_in_calculate_discounted_amount') && function_exists('pms_in_dc_get_discount_error')) {
            $discount = pms_in_get_discount_by_code($code);
            if ($discount && empty(pms_in_dc_get_discount_error($discount->code, [$plan_id]))) {
                $amount = (float) pms_in_calculate_discounted_amount($amount, $discount);
            }
        }

        return Orboni_PMS_Settings::minor($amount, Orboni_PMS_Settings::currency());
    }

    /**
     * Paid Member Subscriptions saved the payment of a new try: the
     * subscription's earlier crypto payments still waiting have their open
     * page closed, while nobody may be paying it ({@see
     * Orboni_PMS_Payments::close_untouched()}), once the request ends.
     *
     * @param  mixed  $data  the payment's checkout data
     */
    public static function saved($data)
    {
        $payment_id = is_array($data) ? (int) ($data['payment_id'] ?? 0) : 0;
        if ($payment_id <= 0 || ! function_exists('pms_get_payment_meta')) {
            return;
        }
        $subscription = (int) pms_get_payment_meta($payment_id, 'subscription_id', true);
        foreach (Orboni_PMS_Payments::subscription_payments($subscription, $payment_id) as $earlier) {
            Orboni_PMS_Payments::later($earlier, sprintf(
                /* translators: %d: payment number */
                __('A new payment (#%d) was started for its subscription', 'orboni-for-paid-member-subscriptions'),
                $payment_id
            ), 'untouched');
        }
    }

    /**
     * Paid Member Subscriptions saved the payment and hands the checkout to
     * the gateway: the member is sent to the payment's page. When there is
     * none, the payment is marked Failed with a note, and Paid Member
     * Subscriptions sends the member to its own error page, which says why
     * ({@see error_message()}); the member tries again from their account,
     * which makes a new payment.
     */
    public static function process(Orboni_PMS_Gateway $gateway)
    {
        $payment_id = (int) $gateway->payment_id;
        $payment = Orboni_PMS_Payments::payment($payment_id);
        // Only the payment this checkout saved, for its member, still waiting.
        if (! $payment || (string) $payment->payment_gateway !== Orboni_PMS_Settings::ID || (string) $payment->status !== Orboni_PMS_Payments::PENDING
            || (int) $payment->user_id !== (int) $gateway->user_id || (int) $payment->user_id <= 0) {
            return;
        }
        $subscription = (int) $payment->member_subscription_id > 0 ? pms_get_member_subscription((int) $payment->member_subscription_id) : null;
        $location = (string) $gateway->form_location;
        $why = '';
        if (! is_object($subscription) || (int) $subscription->user_id !== (int) $payment->user_id) {
            $why = 'unavailable';
        } elseif (! isset(Orboni_PMS_Payments::KINDS[$location]) || self::profile_builder($location)) {
            $why = 'form';
        } elseif (function_exists('pms_get_payment_meta') && ! empty(pms_get_payment_meta($payment_id, '_pms_order_items', true))) {
            // One payment for several plans (Paid Member Subscriptions' Order Bumps add-on): applied by the add-on, not here.
            $why = 'bundle';
        }

        // The payment is crypto's from now on: its random key for the return, back and pay addresses, what it is for,
        // the mode, currency and language it is made in, and where the member comes back to.
        Orboni_PMS_Payments::token($payment_id);
        if (is_object($subscription)) {
            Orboni_PMS_Payments::set_list($payment_id, Orboni_PMS_Payments::META_CONTEXT, [
                'kind' => Orboni_PMS_Payments::KINDS[$location] ?? 'new',
                'location' => $location,
                'sub' => (int) $subscription->id,
                'plan' => (int) $payment->subscription_id,
                'from_plan' => (int) $subscription->subscription_plan_id,
                'from_status' => (string) $subscription->status,
                'from_expires' => (string) $subscription->expiration_date,
            ]);
        }
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_MODE, Orboni_PMS_Settings::mode());
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_CURRENCY, Orboni_PMS_Payments::currency($payment_id));
        $user = Orboni_PMS_Payments::user($payment_id);
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_LOCALE, (string) ($user ? get_user_locale($user) : determine_locale()));
        $return = (string) preg_replace('/#.*$/s', '', (string) $gateway->redirect_url);
        if ($return !== '' && wp_validate_redirect($return, '') !== '') {
            Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_RETURN, $return);
        }
        // This browser made the payment: its return and pay links show it what happened.
        Orboni_PMS_Plugin::make_mine($payment_id);

        if ($why !== '') {
            self::fail($payment_id, $why);

            return;
        }
        $page = self::payment_page($payment_id);
        if (is_string($page)) {
            self::redirect_to($page);
        }
        $code = $page->get_error_code();
        if ($code === 'paid') {
            wp_safe_redirect(Orboni_PMS_Plugin::view_url($payment_id), 303);
            exit;
        }
        self::fail($payment_id, $code);
    }

    /**
     * No page for the checkout: the payment marked Failed (nothing can be
     * paid on it), a note in the admin's words, and the code kept for the
     * error page Paid Member Subscriptions shows the member next.
     */
    private static function fail($payment_id, $code)
    {
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_REFUSAL, $code);
        if (Orboni_PMS_Payments::sessions($payment_id) !== [] || Orboni_PMS_Payments::status($payment_id) !== Orboni_PMS_Payments::PENDING) {
            return;
        }
        Orboni_PMS_Payments::note($payment_id, sprintf(
            /* translators: %s: why, e.g. "the amount is below the minimum of a crypto payment ($1)" */
            __('No Orboni payment page could be made for this checkout (%s), so the payment is marked Failed. The member was told on the error page, and can pay again from their account.', 'orboni-for-paid-member-subscriptions'),
            self::admin_reason($code, Orboni_PMS_Payments::currency($payment_id))
        ));
        $payment = Orboni_PMS_Payments::payment($payment_id);
        if ($payment) {
            // A form crypto never takes, refused before anything was saved and here only as a backstop, or another payment
            // of the subscription that is the one paying it (a newer one, an earlier one with money on it): no "payment
            // failed" email for a payment that was never going to be the one paid.
            $quiet = in_array($code, ['form', 'bundle', 'newer', 'again', 'moving', 'arrived', 'held', 'part_paid', 'settle', 'checking', 'replaced', 'elsewhere'], true);
            Orboni_PMS_Payments::without($quiet ? [Orboni_PMS_Payments::FAILED_EMAIL] : [], static function () use ($payment) {
                $payment->update(['status' => Orboni_PMS_Payments::FAILED]);
            });
        }
    }

    /** Why no page was made, in the admin's words, for the payment's notes. */
    private static function admin_reason($code, $currency)
    {
        $reasons = [
            'currency' => sprintf(
                /* translators: %s: currency code */
                __('Orboni does not take payments in %s', 'orboni-for-paid-member-subscriptions'),
                strtoupper((string) $currency)
            ),
            'minimum_usd' => __('the amount is below the minimum of a crypto payment ($1)', 'orboni-for-paid-member-subscriptions'),
            'minimum' => __('the amount is below what every network can take', 'orboni-for-paid-member-subscriptions'),
            'amount' => __('the amount is outside what Orboni takes', 'orboni-for-paid-member-subscriptions'),
            'busy' => __('too many tries from the member\'s connection', 'orboni-for-paid-member-subscriptions'),
            'form' => __('this form cannot be paid with crypto', 'orboni-for-paid-member-subscriptions'),
            'bundle' => __('one payment for several plans (Order Bumps) cannot be paid with crypto', 'orboni-for-paid-member-subscriptions'),
            'picking' => __('an earlier page of the payment has a coin chosen on it', 'orboni-for-paid-member-subscriptions'),
            'newer' => __('a newer payment for the subscription was saved meanwhile (the form sent again, say), and is the one to pay', 'orboni-for-paid-member-subscriptions'),
            'again' => __('an earlier crypto payment of the subscription has money on its way', 'orboni-for-paid-member-subscriptions'),
            'moving' => __('an earlier crypto payment of the subscription has money on its way', 'orboni-for-paid-member-subscriptions'),
            'arrived' => __('an earlier crypto payment of the subscription was paid meanwhile', 'orboni-for-paid-member-subscriptions'),
            'held' => __('money for an earlier crypto payment of the subscription is held for review', 'orboni-for-paid-member-subscriptions'),
            'part_paid' => __('an earlier crypto payment of the subscription was part paid', 'orboni-for-paid-member-subscriptions'),
            'settle' => __('money for an earlier crypto payment of the subscription does not cover it', 'orboni-for-paid-member-subscriptions'),
            'checking' => __('an earlier crypto payment of the subscription could not be checked', 'orboni-for-paid-member-subscriptions'),
            'replaced' => __('its subscription no longer waits for this payment', 'orboni-for-paid-member-subscriptions'),
            'elsewhere' => __('its subscription no longer waits for this payment', 'orboni-for-paid-member-subscriptions'),
            'closed' => __('the payment no longer waits for its money', 'orboni-for-paid-member-subscriptions'),
        ];

        return $reasons[$code] ?? __('Orboni was not reached, refused the key, or no key of the payment\'s mode is saved', 'orboni-for-paid-member-subscriptions');
    }

    /**
     * Why a checkout handed to crypto made no page, under Paid Member
     * Subscriptions' own "Something went wrong while trying to process the
     * payment." on its error page.
     *
     * @param  mixed  $html
     * @param  mixed  $is_register
     * @param  mixed  $payment_id
     * @return mixed
     */
    public static function error_message($html, $is_register = '', $payment_id = 0)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0 || ! is_string($html) || ! Orboni_PMS_Payments::ours($payment_id) || ! Orboni_PMS_Plugin::may_see($payment_id)) {
            return $html;
        }
        $code = Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_REFUSAL);
        if ($code === '') {
            return $html;
        }

        return '<div class="pms-payment-error orboni-pms-refusal"><p>'.esc_html(self::refusal($code, Orboni_PMS_Payments::currency($payment_id))).'</p></div>'.$html;
    }

    /** Orboni's payment page, a host of its own, allowed for one redirect. */
    public static function allow_host($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        self::allow_host($url);
        wp_safe_redirect($url, 303);
        exit;
    }

    /**
     * The payment's page: the open one for its amount and member, or a new
     * one.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when the payment is complete already
     */
    public static function payment_page($payment_id, $limited = false)
    {
        $payment_id = (int) $payment_id;
        if (! Orboni_PMS_Payments::ours($payment_id) || ! Orboni_PMS_Payments::is_crypto($payment_id)) {
            return self::refused('closed');
        }
        Orboni_PMS_Payments::fresh($payment_id);
        // Only a payment waiting for its money is paid: not one completed, refunded or failed meanwhile.
        $status = Orboni_PMS_Payments::status($payment_id);
        if ($status !== Orboni_PMS_Payments::PENDING || ! Orboni_PMS_Payments::waiting($payment_id)) {
            return self::refused(Orboni_PMS_Payments::paid_by_us($payment_id) ? 'paid' : ($status === Orboni_PMS_Payments::COMPLETED ? 'elsewhere' : 'closed'));
        }
        // Nor one whose subscription no longer waits for it (deleted, abandoned, given another way, changed).
        if (Orboni_PMS_Payments::still_right($payment_id) !== '') {
            return self::refused('replaced');
        }
        // Nor one a newer payment of the subscription replaced while that one is still Pending (a Retry, a Renew or a
        // Change sent since, with any payment method): paying both would pay the subscription twice.
        if (Orboni_PMS_Payments::newer_payment($payment_id, true)) {
            return self::refused('newer');
        }
        // Nor while an earlier crypto payment of the subscription has money on its way, held, part paid or short (it
        // was paid on a page left open when this one was made): it pays the subscription.
        foreach (Orboni_PMS_Payments::subscription_payments((int) (Orboni_PMS_Payments::context($payment_id)['sub'] ?? 0), $payment_id, true) as $earlier) {
            if ($earlier < $payment_id) {
                Orboni_PMS_Payments::fresh($earlier);
                $why = self::record_refusal($earlier);
                if ($why !== '') {
                    return self::refused($why);
                }
            }
        }

        $currency = Orboni_PMS_Payments::currency($payment_id);
        if (! Orboni_PMS_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        // The payment's own mode: a live payment never gets a test page when Test Mode is switched on later, nor a test payment a live one.
        $mode = Orboni_PMS_Payments::mode($payment_id);
        $key = Orboni_PMS_Settings::secret_key($mode);
        if ($key === '') {
            return self::refused('unavailable');
        }

        // What the payment's record says of every page (an older one may have money on it):
        // never a new page while money for it is on its way, held, closed part paid or short.
        if (Orboni_PMS_Payments::unfinished($payment_id) || Orboni_PMS_Payments::moving($payment_id)) {
            return self::refused('moving');
        }
        if (Orboni_PMS_Payments::held($payment_id)) {
            return self::refused('held');
        }
        if (Orboni_PMS_Payments::part_paid_closed($payment_id)) {
            return self::refused('part_paid');
        }
        if (Orboni_PMS_Payments::paid_short($payment_id)) {
            return self::refused('settle');
        }

        $amount = Orboni_PMS_Payments::amount($payment_id);
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_PMS_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }

        // Opened again while money for the payment is on its way, or paid meanwhile on the page open before: the
        // payment follows that, never a second page. A page that cannot be read now may be one of those: none is made then.
        $existing = Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_SESSION);
        $session = null;
        // A page of a mode whose key is gone, past its late window, is passed over as one Orboni has no record of.
        if ($existing !== '' && ! Orboni_PMS_Payments::keyless_gone($payment_id, $existing)) {
            $existing_key = Orboni_PMS_Settings::key_for_session($existing);
            $session = $existing_key !== '' ? (new Orboni_PMS_Api($existing_key))->get_session($existing) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
        }
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: could not read session %s, so no new one is made: %s', $payment_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if (is_array($session) && self::part_paid_closed($session)) {
            // Part of it arrived before the page closed: the site settles that first.
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_PMS_Payments::sync($payment_id, $existing);
            Orboni_PMS_Payments::fresh($payment_id);
            if (Orboni_PMS_Payments::paid_by_us($payment_id)) {
                return self::refused('paid');
            }
            // Short only once the payment's own record says so: paid in full and not recorded yet
            // (the webhook has the payment, or a step of it failed) is money on its way.
            if (Orboni_PMS_Payments::paid_short($payment_id)) {
                return self::refused('settle');
            }

            return self::refused(self::arrived($payment_id, $session, 'moving'));
        }

        return self::session_url($payment_id, new Orboni_PMS_Api($key), $amount, $currency, is_array($session) ? $session : null, $mode, $limited);
    }

    /**
     * What to tell the member of money on the payment's page that has not
     * completed it (yet), as read just now: for a page paid in full, `$moving`
     * when it pays the payment as it is now (still being recorded, by another
     * request that holds the subscription or after a step that failed),
     * `settle` when it does not; `held` for money held for the site's review;
     * `$moving` for anything else on its way.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $moving  the code for money on its way: `moving`, or `again` on a form
     */
    public static function arrived($payment_id, array $session, $moving)
    {
        if (($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid') {
            return Orboni_PMS_Payments::covered($payment_id, $session) ? $moving : 'settle';
        }

        return ($session['payment_status'] ?? '') === 'held' ? 'held' : $moving;
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the
     * payment follows. Part of the amount on a page that closed is not one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') !== 'expired');
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * A session the member can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /**
     * The payment page for the payment: the open session for its amount and
     * member, or a new one. A new one made because the amount or the
     * member's details changed, or the open one is about to run out, closes
     * the page open before it while nobody may be paying it. An open page
     * with a coin chosen on it (a transfer to it may be on its way) is never
     * replaced: the member goes back to it, whatever time it has left.
     *
     * @param  array<string, mixed>|null  $current  the payment's current session, already read
     * @return string|WP_Error the page's address, or what to tell the member
     */
    private static function session_url($payment_id, Orboni_PMS_Api $api, $amount, $currency, $current, $mode, $limited)
    {
        $body = self::session_body($payment_id, $amount, $currency);
        $priced = $amount.strtolower($currency).' '.substr(hash('sha256', (string) wp_json_encode($body)), 0, 12);

        // Opened again for the same amount and member: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS).
        if (self::reusable($current) && Orboni_PMS_Payments::belongs($payment_id, $current) && Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_AMOUNT) === $priced
            && strpos((string) $current['id'], $mode === 'test' ? 'cs_test_' : 'cs_live_') === 0) {
            Orboni_PMS_Log::info(sprintf('Payment %d: session %s reused.', $payment_id, $current['id']));

            return (string) $current['url'];
        }
        if (is_array($current) && ($current['status'] ?? '') === 'open' && ($current['payment_status'] ?? '') === 'unpaid' && ! empty($current['payment'])
            && (int) ($current['expires_at'] ?? 0) > time() && Orboni_PMS_Payments::belongs($payment_id, $current)) {
            // A coin is chosen on the open page: the member may be paying it. Not replaced: they go back to it, whatever
            // time it has left and whatever changed since it was made, to finish it there.
            if (is_string($current['url'] ?? null) && strpos((string) $current['id'], $mode === 'test' ? 'cs_test_' : 'cs_live_') === 0) {
                Orboni_PMS_Log::info(sprintf('Payment %d: session %s, with a coin chosen on it, opened again.', $payment_id, $current['id']));

                return (string) $current['url'];
            }

            return self::refused('picking');
        }

        // Each try to make a page counts, made or refused by Orboni; a page reused does not.
        $within = self::allowed();
        if ($limited && ! $within) {
            return self::refused('busy');
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_ATTEMPT) + 1;
        $session = $api->create_session($body, self::idempotency_key($payment_id, $amount, $currency, $attempt));
        // A lost try was sent with other details (the member's corrected email): Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($payment_id, $amount, $currency, $attempt));
        }
        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_PMS_Log::error(sprintf('Payment %d: Orboni refused a session (%s): %s', $payment_id, $type, $session->get_error_message()));
            Orboni_PMS_Payments::note($payment_id, sprintf(
                /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                __('Orboni did not open a payment page: %s', 'orboni-for-paid-member-subscriptions'),
                $type.': '.$session->get_error_message()
            ));
            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }
        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: Orboni answered without a session id or url.', $payment_id));

            return self::refused('unavailable');
        }

        $known = Orboni_PMS_Payments::sessions($payment_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the member sees the page: money on a page the payment does not
        // know would be nobody's. The same page comes back on the next try.
        Orboni_PMS_Payments::set_list($payment_id, Orboni_PMS_Payments::META_SESSIONS, array_values(array_unique($known)));
        Orboni_PMS_Payments::fresh($payment_id);
        if (! in_array($session['id'], Orboni_PMS_Payments::sessions($payment_id), true)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s was not saved with the payment.', $payment_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_SESSION, $session['id']);
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_AMOUNT, $priced);
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_ATTEMPT, (string) $attempt);
        Orboni_PMS_Payments::set_meta($payment_id, Orboni_PMS_Payments::META_EXPIRES, (string) $expires);
        Orboni_PMS_Payments::note($payment_id, sprintf(
            /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
            __('Member sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-paid-member-subscriptions'),
            $session['id'],
            Orboni_PMS_Settings::format_minor($amount, $currency)
        ));
        Orboni_PMS_Payments::schedule($payment_id, $expires);
        if (is_array($current) && Orboni_PMS_Payments::is_untouched($payment_id, $current)) {
            self::close_replaced($payment_id, $current);
        }

        Orboni_PMS_Log::info(sprintf('Payment %d: session %s for %s.', $payment_id, $session['id'], Orboni_PMS_Settings::format_minor($amount, $currency)));

        return (string) $session['url'];
    }

    /**
     * The page a new one replaced (the payment's amount or its member's
     * details changed, or it was about to run out), closed when nobody may be
     * paying it: open, unpaid, within its time and no coin chosen on it, as
     * just read. The member pays the new amount, from the corrected details,
     * on the new one only.
     *
     * @param  array<string, mixed>  $previous  the page current before, as read
     */
    private static function close_replaced($payment_id, array $previous)
    {
        $previous_key = Orboni_PMS_Settings::key_for_session((string) $previous['id']);
        $closed = $previous_key !== '' ? (new Orboni_PMS_Api($previous_key, true))->expire_session((string) $previous['id']) : new WP_Error('orboni_no_key', 'No key.');
        if (is_wp_error($closed)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s, replaced, could not be closed: %s', $payment_id, $previous['id'], $closed->get_error_message()));

            return;
        }
        if (! empty($closed['closed_at'])) {
            Orboni_PMS_Payments::closed_now((string) $previous['id']);
            Orboni_PMS_Payments::note($payment_id, sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The payment page %s, with nothing paid and no coin chosen on it, was closed: a new page was made in its place (the amount or the member\'s details changed, or it was about to run out).', 'orboni-for-paid-member-subscriptions'),
                (string) $previous['id']
            ));
        }
    }

    /**
     * The session for a payment: what it pays for, for whom, and where the
     * member comes back to. Made from the payment and its member as they are
     * now: an email the member corrected reaches it.
     *
     * @return array<string, mixed>
     */
    private static function session_body($payment_id, $amount, $currency)
    {
        $payment = Orboni_PMS_Payments::payment($payment_id);
        $context = Orboni_PMS_Payments::context($payment_id);
        $user = Orboni_PMS_Payments::user($payment_id);
        $email = $user ? trim((string) $user->user_email, " \t\n\r\0\x0B") : '';
        $locale = Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_LOCALE);
        $locale = $locale !== '' ? $locale : determine_locale();
        $plan_id = (int) ($context['plan'] ?? ($payment ? $payment->subscription_id : 0));
        $plan = Orboni_PMS_Payments::plan_name($plan_id);
        $kind = (string) ($context['kind'] ?? 'new');
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        if ($plan === '') {
            $what = sprintf(
                /* translators: %d: payment number */
                __('Payment #%d', 'orboni-for-paid-member-subscriptions'),
                $payment_id
            );
        } elseif ($kind === 'renew') {
            $what = sprintf(
                /* translators: %s: subscription plan name */
                __('%s (renewal)', 'orboni-for-paid-member-subscriptions'),
                $plan
            );
        } elseif ($kind === 'change') {
            $what = sprintf(
                /* translators: %s: subscription plan name */
                __('%s (plan change)', 'orboni-for-paid-member-subscriptions'),
                $plan
            );
        } else {
            $what = $plan;
        }

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit($what, 250),
            'details' => self::fit($plan !== '' ? sprintf(
                /* translators: 1: payment number, e.g. 42, 2: subscription plan name, 3: site name */
                __('Payment #%1$d for the %2$s subscription at %3$s', 'orboni-for-paid-member-subscriptions'),
                $payment_id,
                $plan,
                $site
            ) : sprintf(
                /* translators: 1: payment number, e.g. 42, 2: site name */
                __('Payment #%1$d for a subscription at %2$s', 'orboni-for-paid-member-subscriptions'),
                $payment_id,
                $site
            ), 500),
            'client_reference_id' => (string) $payment_id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the member comes back to the page they left.
            'success_url' => Orboni_PMS_Plugin::return_url($payment_id, 'return', Orboni_PMS_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_PMS_Plugin::return_url($payment_id, 'cancel', Orboni_PMS_Plugin::SESSION_PLACEHOLDER),
            'metadata' => array_filter([
                'pms_payment' => (string) $payment_id,
                'pms_subscription' => (string) (int) ($context['sub'] ?? 0),
                'pms_plan' => (string) $plan_id,
                'pms_site' => Orboni_PMS_Settings::site_key(),
            ], 'strlen'),
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the payment, the amount and the try. A hash of the payment's
     * own random key is in it too: a site restored from a backup numbers its
     * payments again, and Orboni keeps a key a day.
     */
    private static function idempotency_key($payment_id, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', Orboni_PMS_Payments::token($payment_id)), 0, 8);

        return sprintf('pms-%s-%d-%s-%d%s-%d', Orboni_PMS_Settings::site_key(), (int) $payment_id, $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    private static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /**
     * The limits, filterable (`orboni_paid_member_subscriptions_limits`):
     * `visitor`, the tries to make a page a visitor may send in `window`
     * seconds.
     *
     * @return array{visitor: int, window: int}
     */
    public static function limits()
    {
        $limits = apply_filters('orboni_paid_member_subscriptions_limits', self::LIMITS);
        $limits = is_array($limits) ? $limits : [];
        $out = [];
        foreach (self::LIMITS as $name => $default) {
            $out[$name] = max(1, (int) ($limits[$name] ?? $default));
        }

        return $out;
    }

    /**
     * This visitor, as a one-way hash of their address: their address as
     * the server sees it, or as `orboni_paid_member_subscriptions_visitor_address`
     * gives it (a site behind a proxy reads its forwarded header there).
     */
    public static function visitor()
    {
        $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $address = (string) apply_filters('orboni_paid_member_subscriptions_visitor_address', $address);
        // An IPv6 visitor is their /64: one connection is given a whole one.
        $packed = $address !== '' && strpos($address, ':') !== false ? @inet_pton($address) : false;
        if (is_string($packed) && strlen($packed) === 16) {
            $address = bin2hex(substr($packed, 0, 8)).'::/64';
        }

        return $address === '' ? '' : substr(hash_hmac('sha256', $address, wp_salt('nonce')), 0, 32);
    }

    /**
     * One more try to make a page for this visitor, counted: whether it is
     * within the limit. `$count` false only looks (the form, before Paid
     * Member Subscriptions saves anything).
     */
    public static function allowed($count = true)
    {
        $visitor = self::visitor();
        if ($visitor === '') {
            return true;
        }
        $limits = self::limits();
        if (wp_using_ext_object_cache()) {
            // A persistent object cache counts atomically: one counter for the visitor and the window.
            $key = $visitor.'_'.(int) floor(time() / $limits['window']);
            if (! $count) {
                $total = wp_cache_get($key, 'orboni_pms_limit');

                return $total === false || (int) $total < $limits['visitor'];
            }
            wp_cache_add($key, 0, 'orboni_pms_limit', $limits['window']);
            $total = wp_cache_incr($key, 1, 'orboni_pms_limit');

            return $total === false || (int) $total <= $limits['visitor'];
        }
        // Without one, a transient: two requests of the same instant may be counted as one.
        $name = 'orboni_pms_limit_'.$visitor;
        $seen = get_transient($name);
        $total = is_array($seen) ? (int) ($seen[0] ?? 0) : 0;
        $start = is_array($seen) ? (int) ($seen[1] ?? 0) : 0;
        if ($start <= time() - $limits['window']) {
            $total = 0;
            $start = time();
        }
        if (! $count) {
            return $total < $limits['visitor'];
        }
        $total++;
        set_transient($name, [$total, $start], max(1, $start + $limits['window'] - time()));

        return $total <= $limits['visitor'];
    }

    /**
     * What the member is told when crypto cannot take the payment: on the
     * form, on the error page after it, and on the page after the payment's
     * "Pay with crypto" link.
     *
     * @param  string  $currency  the currency, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                return __('This payment is complete. Thank you.', 'orboni-for-paid-member-subscriptions');

            case 'moving':
                return Orboni_PMS_Plugin::on_its_way();

            case 'arrived':
                return __('Your crypto payment for this subscription has just arrived and been recorded: there is no need to pay again.', 'orboni-for-paid-member-subscriptions');

            case 'again':
                return __('Your earlier crypto payment for this subscription is on its way. It is recorded by itself as soon as the network confirms the transfer: there is no need to pay again.', 'orboni-for-paid-member-subscriptions');

            case 'picking':
                return __('You have started paying for this subscription with crypto: a coin is chosen on its payment page. Finish that payment there, or try again once the page has closed (within the hour).', 'orboni-for-paid-member-subscriptions');

            case 'held':
                return __('Your payment arrived, and waits for the site to check it before your subscription is updated. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-paid-member-subscriptions');

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-paid-member-subscriptions');

            case 'settle':
                return __('Your payment arrived, but it does not cover what this subscription costs now. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-paid-member-subscriptions');

            case 'checking':
                return __('Your earlier crypto payment for this subscription could not be checked just now. Please try again in a few minutes.', 'orboni-for-paid-member-subscriptions');

            case 'replaced':
                return __('This payment is no longer needed: your subscription changed in the meantime. You can see it in your account.', 'orboni-for-paid-member-subscriptions');

            case 'newer':
                return __('A newer payment was started for this subscription, so this one can no longer be paid. Pay the newer one: your account shows what your subscription waits for.', 'orboni-for-paid-member-subscriptions');

            case 'closed':
                return __('This payment is no longer waiting, so it cannot be paid with crypto.', 'orboni-for-paid-member-subscriptions');

            case 'elsewhere':
                return __('This payment was completed another way. Thank you.', 'orboni-for-paid-member-subscriptions');

            case 'form':
                return __('This form cannot be paid with crypto: please choose another payment method.', 'orboni-for-paid-member-subscriptions');

            case 'bundle':
                return __('A crypto payment cannot pay for several plans at once: please choose another payment method.', 'orboni-for-paid-member-subscriptions');

            case 'currency':
                return $currency !== '' ? sprintf(
                    /* translators: %s: the currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-paid-member-subscriptions'),
                    strtoupper((string) $currency)
                ) : __('Crypto payments are not taken in this currency.', 'orboni-for-paid-member-subscriptions');

            case 'minimum_usd':
                return __('This amount is below the minimum for a crypto payment ($1).', 'orboni-for-paid-member-subscriptions');

            case 'minimum':
                return __('This amount is below the minimum for a crypto payment.', 'orboni-for-paid-member-subscriptions');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-paid-member-subscriptions');

            case 'busy':
                return __('Too many crypto payments from your connection just now. Please wait a few minutes and try again.', 'orboni-for-paid-member-subscriptions');
        }

        return __('Crypto payments are not available right now. Please try again in a minute, or choose another payment method.', 'orboni-for-paid-member-subscriptions');
    }
}
