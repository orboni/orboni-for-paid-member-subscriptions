<?php

defined('ABSPATH') || exit;

/**
 * The gateway in Paid Member Subscriptions: its parts registered, and the
 * addresses a member is sent to (back from Orboni's payment page once paid,
 * by its back link, and "Pay with crypto" for a payment still waiting). Each
 * is the checkout's own return page (Paid Member Subscriptions' Register
 * Success Page, or the form's own page: the account page for a renewal or a
 * plan change), which shows, above its content, what happened to the
 * payment, to the browser that made it and to the member signed in.
 */
class Orboni_PMS_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni_pms';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    /** The other query arguments, named apart from a page's own. */
    public const PAYMENT_ARG = 'orboni_pms_payment';

    public const KEY_ARG = 'orboni_pms_key';

    public const SESSION_ARG = 'orboni_session';

    /** The return page after the way back: which payment's box it shows (only to whoever may see it). */
    public const VIEW_ARG = 'orboni_pms_view';

    /** Seconds a line for the box waits to be shown: the next page load. */
    private const SAY_SECONDS = 300;

    /** @var bool whether the box was shown in this request */
    private static $shown = false;

    public static function register()
    {
        Orboni_PMS_Admin::register();
        Orboni_PMS_Checkout::register();
        Orboni_PMS_Payments::register();
        Orboni_PMS_Webhook::register();

        add_action('init', [self::class, 'option'], 5);
        add_action('template_redirect', [self::class, 'on_return'], 1);
        add_filter('the_content', [self::class, 'content'], 20);
    }

    /** The plugin's option made, not loaded with every page, on a site that had the plugin before it was activated. */
    public static function option()
    {
        if (get_option(Orboni_PMS_Settings::OPTION, null) === null) {
            add_option(Orboni_PMS_Settings::OPTION, [], '', false);
        }
    }

    /**
     * Among Paid Member Subscriptions' payment gateways (Settings → Payments
     * → Gateways → Active Payment Gateways, and its forms). Its labels are
     * translated once WordPress can.
     *
     * @param  mixed  $gateways
     * @return array<string, mixed>
     */
    public static function gateways($gateways)
    {
        $gateways = is_array($gateways) ? $gateways : [];
        $ready = did_action('after_setup_theme') > 0;
        $gateways[Orboni_PMS_Settings::ID] = [
            'display_name_user' => $ready ? __('Crypto', 'orboni-for-paid-member-subscriptions') : 'Crypto',
            'display_name_admin' => $ready ? __('Crypto (Orboni)', 'orboni-for-paid-member-subscriptions') : 'Crypto (Orboni)',
            'class_name' => 'Orboni_PMS_Gateway',
            'description' => $ready
                ? __('Payments in USDT, USDC, BTC, ETH and other coins, paid to your own wallets through Orboni. One-time payments: subscriptions paid this way do not renew by themselves.', 'orboni-for-paid-member-subscriptions')
                : 'Payments in USDT, USDC, BTC, ETH and other coins, paid to your own wallets through Orboni.',
        ];

        return $gateways;
    }

    /** The payment's return page, as its checkout gave it; the account page, or the home page, when it has none. */
    public static function base_url($payment_id)
    {
        $url = Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_RETURN);
        if ($url === '' && function_exists('pms_get_page')) {
            $url = (string) pms_get_page('account', true);
        }
        $url = (string) preg_replace('/#.*$/s', '', $url);

        return $url !== '' && wp_validate_redirect($url, '') !== '' ? $url : home_url('/');
    }

    /**
     * Where Orboni's payment page sends the member (`return` once paid,
     * `cancel` by its back link), with the page's id; and the payment's `pay`
     * link: the return page, carrying the payment and its random key, each
     * added by add_query_arg(), which encodes nothing: the placeholder's
     * braces, which Orboni looks for, stay as they are.
     */
    public static function return_url($payment_id, $action, $session = '')
    {
        $args = [
            self::ACTION_ARG => $action,
            self::PAYMENT_ARG => (string) (int) $payment_id,
            self::KEY_ARG => Orboni_PMS_Payments::token($payment_id),
        ];
        if ($session !== '') {
            $args[self::SESSION_ARG] = $session;
        }

        return add_query_arg($args, remove_query_arg([self::ACTION_ARG, self::PAYMENT_ARG, self::KEY_ARG, self::SESSION_ARG, self::VIEW_ARG], self::base_url($payment_id)));
    }

    /** The return page showing the payment's box: where the way back ends, and what a reload shows again. Never a redirect by itself. */
    public static function view_url($payment_id)
    {
        return add_query_arg(self::VIEW_ARG, (string) (int) $payment_id, remove_query_arg([self::ACTION_ARG, self::PAYMENT_ARG, self::KEY_ARG, self::SESSION_ARG, self::VIEW_ARG], self::base_url($payment_id)));
    }

    /**
     * The member back from the payment page, or paying a payment again. The
     * page they come from (the payment's current one when the address does
     * not name one of its own) is read and applied first, so the payment is
     * right even before the webhook comes, or without one; then they are
     * sent on to the return page, whose box says what happened: paid, on its
     * way, held, short; still open → the same payment page; ran out → "Pay
     * with crypto". By the page's back link, from the browser that made the
     * payment, that page, and no other, is closed while it is this site's,
     * open, with nothing paid on it. Never a page money is on its way to (its
     * "Cancel and go back" shows while a payment confirms), nor one that ran
     * out (its "Back to the site", while a transfer sent at its last second
     * may still come): closed, that payment would be held for review.
     *
     * The key in the address reads the payment back, as anyone could; only
     * the browser that made the payment (or its member, signed in) closes
     * its page, opens a new one, or sees what happened.
     */
    public static function on_return()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only whether the page shows a payment's box.
        if (isset($_GET[self::VIEW_ARG])) {
            // The member's own: no page cache keeps it.
            nocache_headers();
            if (! defined('DONOTCACHEPAGE')) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' own constant: this page is the member's alone.
                define('DONOTCACHEPAGE', true);
            }
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the site's own page; the payment's random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET[self::PAYMENT_ARG], $_GET[self::KEY_ARG]) || ! is_string($_GET[self::ACTION_ARG]) || ! is_string($_GET[self::PAYMENT_ARG]) || ! is_string($_GET[self::KEY_ARG])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $payment_id = absint(wp_unslash($_GET[self::PAYMENT_ARG]));
        $key = sanitize_text_field(wp_unslash($_GET[self::KEY_ARG]));
        $from = isset($_GET[self::SESSION_ARG]) && is_string($_GET[self::SESSION_ARG]) ? sanitize_text_field(wp_unslash($_GET[self::SESSION_ARG])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        if (! defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' own constant: this page is the member's alone.
            define('DONOTCACHEPAGE', true);
        }
        $token = Orboni_PMS_Payments::ours($payment_id) ? Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_TOKEN) : '';
        if ($token === '' || $key === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        $mine = self::may_see($payment_id);

        if ($action === 'pay') {
            if (! $mine) {
                // The key alone opens no page: the member's browser, or the member signed in.
                wp_safe_redirect(self::view_url($payment_id), 303);
                exit;
            }
            self::make_mine($payment_id);
            self::pay($payment_id);

            return;
        }

        // The page the member left, when it is one of the payment's own; otherwise its current one.
        $id = in_array($from, Orboni_PMS_Payments::sessions($payment_id), true) ? $from : Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_SESSION);
        $secret = $id !== '' ? Orboni_PMS_Settings::key_for_session($id) : '';
        $session = null;
        $result = '';
        if ($secret !== '') {
            $api = new Orboni_PMS_Api($secret);
            [$result, $session] = Orboni_PMS_Payments::sync($payment_id, $id);
            $left = $action === 'cancel' && $mine && $result === 'applied';
            if ($left && Orboni_PMS_Payments::picking($payment_id, $session)) {
                // A coin chosen on it: the member may have sent the money from an exchange, not seen yet. Left open, so
                // a transfer in time is never held for review; said once in the payment's log.
                if (Orboni_PMS_Payments::spare($payment_id, $id)) {
                    Orboni_PMS_Payments::note($payment_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The member went back from the Orboni payment page %s after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still completes this payment.', 'orboni-for-paid-member-subscriptions'),
                        $id
                    ));
                }
                self::say($payment_id, 'left_open', self::back_to($payment_id, $session));
            } elseif ($left && Orboni_PMS_Payments::is_untouched($payment_id, $session)) {
                // Left with nothing paid on it, no coin chosen, within its time: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_PMS_Log::error(sprintf('Payment %d: the member went back, but session %s could not be closed: %s', $payment_id, $id, $closed->get_error_message()));
                } else {
                    Orboni_PMS_Payments::closed_now($id);
                    if (! empty($closed['closed_at']) && ($closed['payment_status'] ?? '') === 'unpaid') {
                        Orboni_PMS_Payments::note($payment_id, __('The member left the Orboni payment page by its back link; the page was closed.', 'orboni-for-paid-member-subscriptions'));
                    }
                    // Paid in the meantime, it is answered as it is: the payment follows that.
                    [$result, $read] = Orboni_PMS_Payments::sync($payment_id, $id);
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at']) && ($session['payment_status'] ?? '') === 'unpaid') {
                        self::say($payment_id, 'left');
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the member.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_PMS_Checkout::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
                if ($action === 'cancel' && $mine && Orboni_PMS_Payments::picking($payment_id, $session)) {
                    self::say($payment_id, 'left_open', self::back_to($payment_id, $session));
                }
            }
            if ($action === 'cancel' && $mine && is_array($session) && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
                && ! Orboni_PMS_Payments::picking($payment_id, $session) && ! Orboni_PMS_Payments::is_untouched($payment_id, $session)) {
                // Gone back from a page still open past its time: neither cancelled nor kept for a coin.
                self::say($payment_id, 'unfinished');
            }
        }

        $state = self::state($payment_id);
        // A page paid in full and not recorded yet (the webhook has the payment, a step of it failed) is on its way,
        // never "does not cover": that is said only once the payment's own record says so.
        // A payment a newer one or a change replaced may still have been paid on a page left open: said the same way.
        $waits = in_array($state, ['open', 'expired', 'newer', 'replaced'], true);
        if ($waits && is_array($session) && Orboni_PMS_Checkout::money_moving($session)) {
            // On its way only for a page that pays the payment as it is now; one paid in full that does not, "does not cover".
            self::say($payment_id, Orboni_PMS_Checkout::arrived($payment_id, $session, 'moving'));
        } elseif ($state === 'open' && $action === 'return' && $mine && Orboni_PMS_Checkout::reusable($session) && (string) $session['id'] === $id) {
            // Still open: the page they came from, never another.
            Orboni_PMS_Checkout::redirect_to((string) $session['url']);
        } elseif ($waits && ! is_array($session) && $result !== 'gone' && $id !== '') {
            // Orboni could not be read: nothing is said to be paid or not.
            self::say($payment_id, 'checking');
        }

        wp_safe_redirect(self::view_url($payment_id), 303);
        exit;
    }

    /** "Pay with crypto" on a payment still waiting: its payment page, the one open or a new one; or the return page saying why not. */
    private static function pay($payment_id)
    {
        $lock = Orboni_PMS_Payments::lock_name($payment_id);
        if (! Orboni_PMS_Lock::take($lock)) {
            // Another request records the payment now: its current page read only, to say what it shows.
            $current = Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_SESSION);
            $key = $current !== '' ? Orboni_PMS_Settings::key_for_session($current) : '';
            $session = $key !== '' ? (new Orboni_PMS_Api($key))->get_session($current) : null;
            self::say($payment_id, is_array($session) && Orboni_PMS_Payments::belongs($payment_id, $session) && Orboni_PMS_Checkout::money_moving($session)
                ? Orboni_PMS_Checkout::arrived($payment_id, $session, 'moving') : 'checking');
        } else {
            try {
                // A new page counts toward the visitor's limit; the open one reused does not.
                $page = Orboni_PMS_Checkout::payment_page($payment_id, true);
            } finally {
                Orboni_PMS_Lock::release($lock);
            }
            if (is_string($page)) {
                Orboni_PMS_Checkout::redirect_to($page);
            }
            self::say($payment_id, $page->get_error_code());
        }
        wp_safe_redirect(self::view_url($payment_id), 303);
        exit;
    }

    /** The cookie that tells this browser made a payment: one a payment, for 30 days. */
    private static function mine_cookie($payment_id)
    {
        return 'orboni_pms_'.(int) $payment_id;
    }

    /** What that cookie holds: a hash of the payment and its key, which only this site can make. */
    private static function mine_token($payment_id)
    {
        return hash_hmac('sha256', 'orboni_pms_mine|'.(int) $payment_id.'|'.Orboni_PMS_Payments::token($payment_id), wp_salt('auth'));
    }

    /**
     * This browser made the payment (its checkout reached the gateway, or it
     * opened the payment's own pay link): its way back may close the page it
     * left, and its return page shows what happened.
     */
    public static function make_mine($payment_id)
    {
        $name = self::mine_cookie($payment_id);
        $token = self::mine_token($payment_id);
        $_COOKIE[$name] = $token;
        if (! headers_sent()) {
            setcookie($name, $token, [
                'expires' => time() + 30 * DAY_IN_SECONDS,
                'path' => COOKIEPATH ?: '/',
                'domain' => (string) COOKIE_DOMAIN,
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /** Whether this browser made the payment ({@see make_mine()}), or its member is signed in. */
    public static function may_see($payment_id)
    {
        $payment = Orboni_PMS_Payments::payment($payment_id);
        if ($payment && is_user_logged_in() && (int) $payment->user_id === get_current_user_id()) {
            return true;
        }
        $name = self::mine_cookie($payment_id);
        $given = isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? sanitize_text_field(wp_unslash($_COOKIE[$name])) : '';

        return $given !== '' && hash_equals(self::mine_token($payment_id), $given);
    }

    /** A line for the box the next time it shows (the return page, loaded next), once; `$link`, where its "Pay with crypto" goes instead. */
    public static function say($payment_id, $what, $link = '')
    {
        set_transient('orboni_pms_say_'.(int) $payment_id, (string) $what.($link !== '' ? '|'.$link : ''), self::SAY_SECONDS);
    }

    /**
     * The way back to a page left open for the coin chosen on it: the
     * payment's "Pay with crypto" link, which opens it again, when it is the
     * payment's current page; the page itself when it is an older one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function back_to($payment_id, array $session)
    {
        if ((string) ($session['id'] ?? '') !== Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_SESSION) && is_string($session['url'] ?? null)) {
            return (string) $session['url'];
        }

        return '';
    }

    public static function on_its_way()
    {
        return __('Your payment is on its way. Your subscription is updated by itself as soon as the network confirms the transfer; you can close this page.', 'orboni-for-paid-member-subscriptions');
    }

    /**
     * Where the payment is, for the member: `paid`, `recorded` (paid, but
     * the subscription had changed, so it was not applied), `moving`,
     * `held`, `part_paid`, `settle`, `open` (waiting, its page can be paid),
     * `expired` (its page ran out; still payable for a day), `failed` (no
     * longer waiting: paid again from the account), `replaced` (the
     * subscription no longer waits for it), `newer` (a newer payment of the
     * subscription is Pending: that one is paid), `elsewhere` (completed
     * another way) or `closed`.
     */
    public static function state($payment_id)
    {
        if (Orboni_PMS_Payments::paid_by_us($payment_id)) {
            return Orboni_PMS_Payments::decision($payment_id) === 'apply' ? 'paid' : 'recorded';
        }
        if (Orboni_PMS_Payments::unfinished($payment_id) || Orboni_PMS_Payments::moving($payment_id)) {
            return 'moving';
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
        $status = Orboni_PMS_Payments::status($payment_id);
        if ($status === Orboni_PMS_Payments::COMPLETED) {
            return 'elsewhere';
        }
        if (Orboni_PMS_Payments::waiting($payment_id)) {
            if ($status !== Orboni_PMS_Payments::PENDING) {
                return 'failed';
            }
            if (Orboni_PMS_Payments::still_right($payment_id) !== '') {
                return 'replaced';
            }
            if (Orboni_PMS_Payments::newer_payment($payment_id, true)) {
                return 'newer';
            }

            return Orboni_PMS_Payments::page_open($payment_id) ? 'open' : 'expired';
        }

        return 'closed';
    }

    /**
     * What happened to the crypto payment, on its return page, and "Pay with
     * crypto" while it can be paid. Never a redirect by itself: only the
     * form's own checkout and the member's own click send them to Orboni's
     * page.
     */
    public static function status_box($payment_id)
    {
        $state = self::state($payment_id);
        $said = (string) get_transient('orboni_pms_say_'.(int) $payment_id);
        if ($said !== '') {
            delete_transient('orboni_pms_say_'.(int) $payment_id);
        }
        [$said, $link] = array_pad(explode('|', $said, 2), 2, '');
        $kind = (string) (Orboni_PMS_Payments::context($payment_id)['kind'] ?? 'new');
        $paid = [
            'new' => __('Your payment is complete, and your subscription is active. Thank you.', 'orboni-for-paid-member-subscriptions'),
            'renew' => __('Your payment is complete, and your subscription is renewed. Thank you.', 'orboni-for-paid-member-subscriptions'),
            'change' => __('Your payment is complete, and your subscription is on its new plan. Thank you.', 'orboni-for-paid-member-subscriptions'),
        ];
        $texts = [
            'paid' => $paid[$kind] ?? $paid['new'],
            'recorded' => __('Your payment arrived, but your subscription changed in the meantime, so it was not applied to it. Do not pay again: please contact us about it.', 'orboni-for-paid-member-subscriptions'),
            'moving' => self::on_its_way(),
            'open' => __('Your subscription waits for its payment. Pay in crypto on Orboni\'s payment page.', 'orboni-for-paid-member-subscriptions'),
            'expired' => __('The payment page closed before a payment arrived. Your subscription waits for its payment: pay it again here.', 'orboni-for-paid-member-subscriptions'),
            'left' => __('The crypto payment was cancelled. Your subscription waits for its payment: pay it with crypto here, or choose another payment method from your account.', 'orboni-for-paid-member-subscriptions'),
            'left_open' => __('You left the payment page after choosing a coin, so it stays open until it expires: if you sent the payment, your subscription is updated by itself once the network confirms it. If not, you can finish paying here.', 'orboni-for-paid-member-subscriptions'),
            'unfinished' => __('You left the payment page before paying. Your subscription waits for its payment: pay it with crypto here.', 'orboni-for-paid-member-subscriptions'),
            'failed' => __('This payment is no longer waiting. To pay for your subscription, go to your account.', 'orboni-for-paid-member-subscriptions'),
            'checking' => __('Your payment could not be checked just now. If you paid, your subscription is updated by itself once the payment is confirmed; you can close this page.', 'orboni-for-paid-member-subscriptions'),
        ];
        $what = $state;
        // A line for this view only: what the member just did, while the payment's own record says nothing more.
        if ($said !== '' && (in_array($state, ['open', 'expired'], true) || (in_array($state, ['newer', 'replaced'], true) && in_array($said, ['moving', 'held', 'checking', 'settle'], true)))) {
            $what = $said;
        }
        $text = $texts[$what] ?? Orboni_PMS_Checkout::refusal($what, Orboni_PMS_Payments::currency($payment_id));
        // Never after "on its way", "held", "could not be checked" or a reason it cannot be paid: "Pay with crypto" would only say it again.
        $payable = in_array($state, ['open', 'expired'], true) && Orboni_PMS_Payments::is_crypto($payment_id)
            && ! in_array($what, ['moving', 'held', 'checking', 'picking', 'busy', 'again', 'arrived', 'part_paid', 'settle', 'replaced', 'newer', 'closed', 'paid', 'elsewhere'], true);
        $account = in_array($what, ['left', 'failed', 'replaced', 'newer', 'recorded'], true) && function_exists('pms_get_page') ? (string) pms_get_page('account', true) : '';
        $good = in_array($what, ['paid', 'moving', 'held', 'open', 'elsewhere', 'checking'], true);

        $html = '<div class="pms_success-messages-wrapper orboni-pms-status orboni-pms-status-'.esc_attr($what).($good ? ' is-good' : ' is-bad').'" role="status" style="margin:0 0 24px;padding:16px 20px;border-radius:8px;border:1px solid '.($good ? '#b7dfc3;background:#f1faf3' : '#f0c3c3;background:#fdf3f3').';">';
        $html .= '<p style="margin:0;">'.esc_html($text).'</p>';
        if ($payable || $account !== '') {
            $html .= '<p style="margin:12px 0 0;">';
            if ($payable) {
                $html .= '<a class="orboni-pms-pay" href="'.esc_url($what === 'left_open' && $link !== '' ? $link : self::return_url($payment_id, 'pay')).'">'.esc_html__('Pay with crypto', 'orboni-for-paid-member-subscriptions').'</a>';
            }
            if ($account !== '') {
                $html .= ($payable ? ' · ' : '').'<a class="orboni-pms-account" href="'.esc_url($account).'">'.esc_html__('Your account', 'orboni-for-paid-member-subscriptions').'</a>';
            }
            $html .= '</p>';
        }

        return $html.'</div>';
    }

    /**
     * On the return page after the way back: the payment's box, above the
     * page's content, to the browser that made the payment or its member
     * signed in.
     *
     * @param  mixed  $content
     * @return mixed
     */
    public static function content($content)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which payment's box to show; whoever may see it is checked.
        $payment_id = isset($_GET[self::VIEW_ARG]) && is_string($_GET[self::VIEW_ARG]) ? absint(wp_unslash($_GET[self::VIEW_ARG])) : 0;
        if ($payment_id <= 0 || self::$shown || ! is_string($content) || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }
        if (! Orboni_PMS_Payments::ours($payment_id) || ! self::may_see($payment_id)) {
            return $content;
        }
        self::$shown = true;

        return self::status_box($payment_id).$content;
    }
}
