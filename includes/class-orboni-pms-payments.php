<?php

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its Paid Member Subscriptions
 * payment and the member subscription it is for. The one place they change:
 * the webhook, the member's return, the page's back link and the scheduled
 * check all come here with the session as Orboni shows it now, so the
 * payment follows whatever arrives first, twice or out of order.
 *
 * Paid Member Subscriptions saves the pending payment (and, for a sign-up,
 * the pending subscription) before it hands the checkout to the gateway, and
 * leaves the subscription as it is until the payment completes: a renewal
 * keeps its end, a plan change its plan. Each try is a payment of its own;
 * the subscription is the record they are all for.
 *
 * - complete + paid → the payment Completed (its transaction the session),
 *   then, while the subscription still waits for it ({@see still_right()}),
 *   the subscription given what the checkout asked for, as Paid Member
 *   Subscriptions' PayPal Standard gives it: a new one active from now to
 *   its plan's end, a renewal extended once, a plan change made once. Paid
 *   Member Subscriptions sends its own emails (activation, renewal) on that
 *   one change of the subscription. Otherwise the money is kept on the
 *   payment, the subscription left alone, and the site's admin emailed;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the site's review (held) → a note; nothing changes;
 * - expired with nothing paid → a note; the payment stays Pending through
 *   the day a late payment may still arrive, then it is marked Failed;
 * - money that paid it left the chain → the payment Failed and the
 *   subscription put back as it was, while nothing else changed it since;
 *   paid in full again → given again, without Paid Member Subscriptions'
 *   emails a second time;
 * - deleted, marked Failed or Refunded by someone else, completed another
 *   way, its subscription deleted, abandoned, paid or changed another way →
 *   its pages that can still be paid are closed at Orboni; never one money is
 *   on its way to, which a note names instead.
 *
 * A payment is marked in steps ({@see META_STEP}), and Paid Member
 * Subscriptions' work for it can stop half way (another plugin ending the
 * request in an email): {@see META_ACTIONS} keeps whether that work began,
 * so a later call does what is left without doing anything twice.
 *
 * The notes are the payment's own logs (Paid Member Subscriptions →
 * Payments → the payment, "Payment Logs"); the member hears only Paid Member
 * Subscriptions' own emails. Money that needs the admins' hand also gets one
 * email to the site's admin address ({@see alert()}).
 */
class Orboni_PMS_Payments
{
    /** The random key the return, back and pay addresses carry. */
    public const META_TOKEN = '_orboni_token';

    /** "live" or "test": Paid Member Subscriptions' Test Mode when the member's checkout reached the gateway. */
    public const META_MODE = '_orboni_mode';

    /** The currency the payment's pages ask in. */
    public const META_CURRENCY = '_orboni_currency';

    /** The member's language at the checkout: every page of the payment speaks it. */
    public const META_LOCALE = '_orboni_locale';

    /** Where the member comes back to: the checkout's own return address, as Paid Member Subscriptions gave it. */
    public const META_RETURN = '_orboni_return';

    /**
     * What the payment is for (JSON): `kind` ("new", "renew", "change"), the
     * form it came from, the member subscription, the plan paid for, and the
     * subscription's plan, status and end when the checkout reached the
     * gateway.
     */
    public const META_CONTEXT = '_orboni_context';

    /** The session the payment is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the payment, as JSON: a member may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** What the current session asks and of whom: "<amount><currency> <a hash of the session's body>". */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page, as JSON: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /** How far its payment got, and the page that paid it: "paying cs_…", "paid cs_…", "reversing cs_…" or "reversed cs_…". */
    public const META_STEP = '_orboni_step';

    /** When the payment reached its step: one reversal is told from the next. */
    public const META_STEP_AT = '_orboni_step_at';

    /** The webhook events already taken, as JSON, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** "began" once Paid Member Subscriptions' work for the payment started, "ended" once all of it returned. */
    public const META_ACTIONS = '_orboni_actions';

    /** Sessions already said, in a note, to carry another site's marker (JSON). */
    public const META_FOREIGN = '_orboni_foreign';

    /** Sessions already said, in a note, to be passed over: their mode's key is gone and they can no longer be paid (JSON). */
    public const META_KEYLESS = '_orboni_keyless';

    /** What the payment page took: coin, amount, network (JSON). */
    public const META_PAID = '_orboni_payment';

    /** The reasons the site's admin was emailed about (JSON). */
    public const META_ALERTED = '_orboni_alerted';

    /**
     * The subscription as this payment found it and left it (JSON): what it
     * was to get (`decision`: "apply", or why not), its state `before`,
     * `after`, and `taken` after a reversal put it back; `completed` once
     * this plugin completed the payment (completed again, its discount code
     * is not counted twice).
     */
    public const META_SUBSCRIPTION = '_orboni_subscription';

    /** "1" while the payment has the Failed status this plugin gave it (its page ran out a day ago, its money left the chain). */
    public const META_FAILED = '_orboni_failed';

    /** Why no page could be made for the checkout (a code of {@see Orboni_PMS_Checkout::refusal()}), for the form's error page. */
    public const META_REFUSAL = '_orboni_refusal';

    /** The page paid in full again after its money left the chain, while that is being given: Paid Member Subscriptions' emails are not sent twice. */
    public const META_AGAIN = '_orboni_again';

    /**
     * "began" while a payment completed by someone else is being given its
     * subscription, "1" once it was ({@see by_hand()}); "stale" while a
     * reversed payment saved Completed by a stale screen stays so, given
     * nothing ({@see marked_again()}; cleared when its status moves on, and
     * set Failed then, it waits for its money again as before).
     */
    public const META_HAND = '_orboni_hand';

    /** When that first began (a Unix time): its read-backs go on for {@see WATCH_DAYS} from then. */
    public const META_HAND_AT = '_orboni_hand_at';

    /**
     * A paid payment's other pages, and its subscription's other crypto
     * payments' pages, still to be closed: kept ({@see keep_close()}: when
     * first kept, a token, the pages that failed, the pages it is for, the
     * step's time) while a webhook's request, or one that could not have the
     * subscription's lock, leaves the close to {@see CLOSE_HOOK} or the
     * payment's next read-back, read back for 14 days while it stays.
     */
    public const META_CLOSE = '_orboni_close';

    /** The pages the back link left open for the coin chosen on them, said once each (JSON). */
    public const META_SPARED = '_orboni_spared';

    /**
     * The pages the member's own "Abandon" left open for the coin chosen on
     * them, each with its end (JSON, page => time): closed an hour after it
     * ({@see close_spared()}).
     */
    public const META_CANCEL_SPARED = '_orboni_cancel_spared';

    /** Seconds after its end that a page with a coin chosen may still get a transfer sent from an exchange. */
    private const COIN_SECONDS = 3600;

    /** The WP-Cron event that closes what a webhook's request kept: its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_paid_member_subscriptions_close_pages';

    /** Seconds after a webhook's request kept its close before the event runs: that request holds the lock until it ends. */
    private const CLOSE_DELAY = 60;

    /** What the payment's screen posts as the payment's step when it was opened ({@see Orboni_PMS_Admin::payment_box()}). */
    public const SHOWN_FIELD = 'orboni_pms_shown';

    public const EVENTS_KEPT = 30;

    /** Paid Member Subscriptions' "payment failed" email to the member, sent when a payment becomes Failed. */
    public const FAILED_EMAIL = ['pms_payment_update', ['PMS_Emails', 'send_payment_failed_email']];

    /** Its count of a discount code's uses, counted each time a payment becomes Completed. */
    public const DISCOUNT_USE = ['pms_payment_update', 'pms_in_dc_update_discount_data_after_use'];

    /** Its cancelling of the member's earlier PayPal subscriptions of the plan's group when a checkout's payment becomes Completed (3.1.x). */
    public const PAYPAL_CANCEL = ['pms_payment_update', 'pms_cancel_previous_paypal_profiles'];

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** Paid Member Subscriptions' payment statuses. */
    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const REFUNDED = 'refunded';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_paid_member_subscriptions_check_payment';

    /** The payment logs' type of this plugin's notes. */
    public const LOG_TYPE = 'orboni_note';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The payment's newest pages read by a check: a member may have paid an older one. */
    private const PAGES_READ = 10;

    /** The forms Paid Member Subscriptions' checkout comes from, by what the payment does to the subscription. */
    public const KINDS = [
        'register' => 'new', 'register_email_confirmation' => 'new', 'wppb_register' => 'new', 'new_subscription' => 'new', 'retry_payment' => 'new',
        'renew_subscription' => 'renew',
        'upgrade_subscription' => 'change', 'downgrade_subscription' => 'change', 'change_subscription' => 'change',
    ];

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var array<string, true> pages closed in this request: a status change that follows does not read them again */
    private static $closed = [];

    /** @var bool while this plugin changes a payment or a subscription itself: its own change closes no page */
    private static $changing = false;

    /** @var array<int, array{why: string, how: string, only: list<string>|null, gone: bool, spare: bool}> payments whose pages are closed once the request ends */
    private static $later = [];

    /** @var array<int, string> subscriptions changed by someone else in this request: their crypto payments looked at once it ends */
    private static $touched = [];

    /** @var array<int, true> payments completed by someone else in this request */
    private static $by_hand = [];

    /** @var bool whether {@see close_later()} is hooked to the request's end */
    private static $hooked = false;

    /** @var bool this request is Orboni's webhook: a paid payment's other pages are closed apart from it */
    private static $answering = false;

    /** @var array<int, true> paid payments whose other pages are closed once this request's answer is sent */
    private static $paid_closes = [];

    /** @var bool whether {@see close_at_end()} is hooked */
    private static $closing = false;

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // A payment changed by anyone but this plugin: its screen (status, amount), the payments list, another plugin.
        add_action('pms_payment_update', [self::class, 'payment_changed'], 30, 3);
        // A payment deleted (Payments → Delete, or in bulk): its row is gone, its meta still there.
        add_action('pms_payment_delete', [self::class, 'payment_deleted'], 10, 1);
        // A member subscription changed or deleted by anyone but this plugin: the member's "Abandon", its screen, another payment.
        add_action('pms_member_subscription_update', [self::class, 'subscription_changed'], 30, 3);
        add_action('pms_member_subscription_delete', [self::class, 'subscription_deleted'], 10, 2);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
    }

    /** The payment as it is in the database now (Paid Member Subscriptions reads its row each time), or null. @return PMS_Payment|null */
    public static function payment($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0) {
            return null;
        }
        $payment = pms_get_payment($payment_id);

        return is_object($payment) && (int) ($payment->id ?? 0) === $payment_id ? $payment : null;
    }

    /** A payment this gateway took up, as it is now, or null. @return PMS_Payment|null */
    public static function ours($payment_id)
    {
        $payment = self::payment($payment_id);

        return $payment && self::meta($payment_id, self::META_TOKEN) !== '' ? $payment : null;
    }

    /** Its gateway is crypto. */
    public static function is_crypto($payment_id)
    {
        $payment = self::payment($payment_id);

        return $payment && (string) $payment->payment_gateway === Orboni_PMS_Settings::ID;
    }

    /** The payment's status as saved: pending, completed, failed, refunded. */
    public static function status($payment_id)
    {
        $payment = self::payment($payment_id);

        return $payment ? (string) $payment->status : '';
    }

    /** The payment's meta read again from the database: what another request saved. */
    public static function fresh($payment_id)
    {
        wp_cache_delete((int) $payment_id, 'payment_meta');
    }

    /** @return string the meta's value, or '' */
    public static function meta($payment_id, $key)
    {
        $value = get_metadata('payment', (int) $payment_id, $key, true);

        return is_scalar($value) ? (string) $value : '';
    }

    public static function set_meta($payment_id, $key, $value)
    {
        update_metadata('payment', (int) $payment_id, $key, wp_slash((string) $value));
    }

    /** @return array<mixed> a meta kept as JSON */
    public static function json_meta($payment_id, $key)
    {
        $value = json_decode(self::meta($payment_id, $key), true);

        return is_array($value) ? $value : [];
    }

    /** @param  array<mixed>  $value */
    public static function set_list($payment_id, $key, array $value)
    {
        self::set_meta($payment_id, $key, (string) wp_json_encode($value));
    }

    /** @return list<string> */
    public static function sessions($payment_id)
    {
        return array_values(array_filter(self::json_meta($payment_id, self::META_SESSIONS), 'is_string'));
    }

    /** The payment's random key for its return, back and pay addresses, made the first time it is asked. */
    public static function token($payment_id)
    {
        $token = self::meta($payment_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($payment_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /** The mode the payment was made in (Test Mode as it was then): its pages are made and read with that mode's key. */
    public static function mode($payment_id)
    {
        $saved = self::meta($payment_id, self::META_MODE);

        return $saved === 'test' || $saved === 'live' ? $saved : Orboni_PMS_Settings::mode();
    }

    /**
     * The currency the payment is in: as its pages were made; before that,
     * as Paid Member Subscriptions records it (the payment's own currency,
     * which its Multiple Currencies add-on sets), or the site's.
     */
    public static function currency($payment_id)
    {
        $saved = self::meta($payment_id, self::META_CURRENCY);
        if ($saved !== '') {
            return $saved;
        }
        $payment = self::payment($payment_id);
        $currency = $payment && function_exists('pms_get_payment_currency') ? (string) pms_get_payment_currency($payment) : '';
        if ($currency === '' && $payment) {
            $currency = (string) $payment->currency;
        }
        $currency = strtoupper(trim($currency, " \t\n\r\0\x0B"));

        return $currency !== '' ? $currency : Orboni_PMS_Settings::currency();
    }

    /** What the payment asks now, in its currency's smallest unit: its amount as Paid Member Subscriptions keeps it (a discount, a sign-up fee and a tax in it). */
    public static function amount($payment_id)
    {
        $payment = self::payment($payment_id);
        $amount = $payment && is_numeric($payment->amount ?? null) ? (float) $payment->amount : 0.0;

        return Orboni_PMS_Settings::minor($amount, self::currency($payment_id));
    }

    /** @return array<string, mixed> what the payment is for ({@see META_CONTEXT}) */
    public static function context($payment_id)
    {
        return self::json_meta($payment_id, self::META_CONTEXT);
    }

    /** The member subscription the payment is for, as it is now, or null. @return PMS_Member_Subscription|null */
    public static function subscription($payment_id)
    {
        $id = (int) (self::context($payment_id)['sub'] ?? 0);
        if ($id <= 0) {
            $payment = self::payment($payment_id);
            $id = $payment ? (int) $payment->member_subscription_id : 0;
        }
        $subscription = $id > 0 ? pms_get_member_subscription($id) : null;

        return is_object($subscription) && (int) ($subscription->id ?? 0) === $id ? $subscription : null;
    }

    /** The subscription plan's name, as the member sees it. */
    public static function plan_name($plan_id)
    {
        $plan = pms_get_subscription_plan((int) $plan_id);
        $name = is_object($plan) ? (string) ($plan->name ?? '') : '';

        return trim(wp_strip_all_tags(html_entity_decode($name, ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
    }

    /** The member: the payment's WordPress user. @return WP_User|null */
    public static function user($payment_id)
    {
        $payment = self::payment($payment_id);
        $user = $payment && (int) $payment->user_id > 0 ? get_userdata((int) $payment->user_id) : false;

        return $user instanceof WP_User ? $user : null;
    }

    /**
     * Waiting for its crypto money: crypto's, no page paid it, and Pending,
     * or Failed by this plugin (its page ran out a day ago, its money left
     * the chain). Not one completed, refunded or failed by someone else.
     */
    public static function waiting($payment_id)
    {
        $payment = self::payment($payment_id);
        if (! $payment || (string) $payment->payment_gateway !== Orboni_PMS_Settings::ID || in_array(self::step($payment_id)[0], [self::PAYING, self::PAID], true)) {
            return false;
        }
        $status = (string) $payment->status;

        return $status === self::PENDING || ($status === self::FAILED && self::meta($payment_id, self::META_FAILED) === '1');
    }

    /**
     * Whether the subscription still waits for what this payment pays for,
     * as Paid Member Subscriptions would give it: '' while it does, or why
     * not — `gone` (deleted, or another member's), `abandoned`, `elsewhere`
     * (given another way: activated, renewed or moved to the plan already)
     * or `changed` (its plan, status or end changed since the checkout).
     *
     * - a sign-up or a retry: the subscription is still Pending, on the plan paid for;
     * - a renewal: on the same plan, active, cancelled or expired, its end as it was at the checkout;
     * - a plan change: on the plan it had at the checkout, its end as it was then.
     */
    public static function still_right($payment_id)
    {
        $payment = self::payment($payment_id);
        $context = self::context($payment_id);
        $subscription = self::subscription($payment_id);
        if (! $payment || ! $subscription || (int) $subscription->user_id !== (int) $payment->user_id) {
            return 'gone';
        }
        $status = (string) $subscription->status;
        $plan = (int) $subscription->subscription_plan_id;
        $paid_for = (int) ($context['plan'] ?? $payment->subscription_id);
        if ($status === 'abandoned') {
            return 'abandoned';
        }
        $kind = (string) ($context['kind'] ?? 'new');
        if ($kind === 'new') {
            if ($status === 'pending' && $plan === $paid_for) {
                return '';
            }

            return $status === 'active' && $plan === $paid_for ? 'elsewhere' : 'changed';
        }
        if (! in_array($status, ['active', 'canceled', 'expired'], true)) {
            return 'changed';
        }
        $same_end = self::date((string) $subscription->expiration_date) === self::date((string) ($context['from_expires'] ?? ''));
        if ($kind === 'renew') {
            if ($plan !== $paid_for) {
                return 'changed';
            }

            return $same_end ? '' : 'elsewhere';
        }
        if ($plan === $paid_for) {
            return 'elsewhere';
        }

        return $plan === (int) ($context['from_plan'] ?? 0) && $same_end ? '' : 'changed';
    }

    /**
     * The payment's transaction as Paid Member Subscriptions keeps it: the
     * session that paid it, without its `cs_live_`/`cs_test_` (its column
     * holds 32 characters); the whole id is in the payment's screen and logs.
     */
    public static function transaction($session_id)
    {
        $id = (string) preg_replace('/^cs_(live|test)_/', '', (string) $session_id);

        return strlen($id) > 32 ? substr($id, -32) : $id;
    }

    /** A date as Paid Member Subscriptions keeps one, to compare: '' for none. */
    private static function date($value)
    {
        $value = trim((string) $value, " \t\n\r\0\x0B");

        return $value === '' || strpos($value, '0000-00-00') === 0 ? '' : $value;
    }

    /**
     * A note in the payment's logs, which Paid Member Subscriptions shows its
     * admins on the payment's screen. Without the payment (deleted), the
     * debug log has it.
     */
    public static function note($payment_id, $message)
    {
        $text = sanitize_textarea_field($message);
        $payment = self::payment($payment_id);
        if (! $payment) {
            Orboni_PMS_Log::error(sprintf('Payment %d: %s', (int) $payment_id, $text));

            return;
        }
        $payment->log_data(self::LOG_TYPE, ['note' => $text]);
    }

    /**
     * One email to the site's admin about a payment, once for each reason:
     * money that needs them (held for review, closed part paid, short of
     * what it costs now, arrived for a payment or a subscription not waiting
     * for it, paid twice, a subscription changed before a reversal, still not
     * complete after the watch). Plain text, a link to the payment's screen.
     * The reason is marked before the email goes (every one kept), so an
     * email the site's mailer refuses is logged as such and not sent again:
     * the payment's log says it all the same.
     *
     * @return bool whether it was sent now (false when it was sent before, or the mailer refused it)
     */
    public static function alert($payment_id, $reason, $text)
    {
        if (self::alerted($payment_id, $reason)) {
            return false;
        }
        $alerted = array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string'));
        $alerted[] = $reason;
        self::set_list($payment_id, self::META_ALERTED, $alerted);
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $summary = json_decode(self::meta($payment_id, self::META_PAID), true);
        $paid = is_array($summary) && isset($summary['amount'], $summary['coin'])
            ? sprintf('%s %s (%s)', $summary['amount'], $summary['coin'], (string) ($summary['received'] ?? ''))
            : '';
        $body = $text."\n\n"
            .($paid !== '' ? sprintf(
                /* translators: %s: what was paid, e.g. "25.00 USDT (25.00 USD)" */
                __('Paid: %s', 'orboni-for-paid-member-subscriptions'),
                $paid
            )."\n" : '')
            .sprintf(
                /* translators: %s: the payment's screen in the admin */
                __('The payment: %s', 'orboni-for-paid-member-subscriptions'),
                admin_url('admin.php?page=pms-payments-page&pms-action=edit_payment&payment_id='.(int) $payment_id)
            )."\n";
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: payment number */
                __('[%1$s] A crypto payment needs your attention: payment #%2$d', 'orboni-for-paid-member-subscriptions'),
                $site,
                (int) $payment_id
            ), $body);
        } catch (Throwable $e) {
            // Another plugin's mailer: the payment's log says it all the same.
            Orboni_PMS_Log::error(sprintf('Payment %d: the email to the site\'s admin failed (%s): %s', (int) $payment_id, $reason, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the payment's log says it all the same).
            Orboni_PMS_Log::error(sprintf('Payment %d: the email to the site\'s admin could not be sent (%s).', (int) $payment_id, $reason));

            return false;
        }
        Orboni_PMS_Log::error(sprintf('Payment %d: the site\'s admin was emailed (%s).', (int) $payment_id, $reason));

        return true;
    }

    /** Whether the site's admin was emailed (or the email tried) for this reason already. */
    private static function alerted($payment_id, $reason)
    {
        self::fresh($payment_id);

        return in_array($reason, array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string')), true);
    }

    /**
     * The session is this payment's (its id among the payment's pages, the
     * payment as its reference) but names another site: this site's address
     * changed (http to https, a www) after the page was made. It is left
     * alone, and a note says why, once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function foreign($payment_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        if ($id === '' || ! in_array($id, self::sessions($payment_id), true) || (string) ($session['client_reference_id'] ?? '') !== (string) (int) $payment_id) {
            return;
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_FOREIGN), 'is_string'));
        if (in_array($id, $said, true)) {
            return;
        }
        $said[] = $id;
        self::set_list($payment_id, self::META_FOREIGN, $said);
        self::note($payment_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Orboni\'s payment page %s was made for this payment, but under another address of this site (the site\'s address changed since, from http to https or to or from www, say). It is left alone here; check it in the Orboni dashboard and complete the payment by hand if it was paid.', 'orboni-for-paid-member-subscriptions'),
            $id
        ));
        Orboni_PMS_Log::error(sprintf('Payment %d: session %s was made under another address of this site; left alone.', (int) $payment_id, $id));
    }

    /**
     * A payment changed by someone else (its screen in the admin, another
     * plugin): Completed → its subscription given as for a crypto payment,
     * once, and its pages closed; Failed or Refunded → its pages closed (but
     * set Failed after a stale save that set it Completed again after its
     * money left the chain: waiting for that money again, as before); its
     * amount changed → its open page, asking the old one, closed while nobody
     * may be paying it. Worked out once the request ends.
     *
     * @param  mixed  $payment_id
     * @param  mixed  $data  what was changed
     * @param  mixed  $old  the payment before
     */
    public static function payment_changed($payment_id, $data, $old = [])
    {
        $payment_id = (int) $payment_id;
        if (self::$changing || ! is_array($data) || ! self::ours($payment_id)) {
            return;
        }
        $old = is_array($old) ? $old : [];
        $status = isset($data['status']) ? (string) $data['status'] : '';
        $was = (string) ($old['status'] ?? '');
        if ($status !== '' && $status !== $was) {
            if ($was === self::COMPLETED && self::paid_by_us($payment_id)) {
                // Paid with crypto, then saved with another status: said, and nothing else done.
                self::set_back($payment_id, $status);
            }
            if ($status === self::COMPLETED && self::step($payment_id)[0] === self::REVERSED_STEP && self::marked_again($payment_id)) {
                // Saved Completed by a screen opened before its money left the chain: told, the subscription not given again.
                self::set_meta($payment_id, self::META_HAND, 'stale');
            } elseif ($status === self::FAILED && self::meta($payment_id, self::META_HAND) === 'stale' && self::step($payment_id)[0] === self::REVERSED_STEP) {
                // Set back to Failed after that stale save, as its email says: as it was before it, waiting for its
                // crypto money again (given again when it is paid in full), its pages left open.
                self::unstale($payment_id);
                self::set_meta($payment_id, self::META_FAILED, '1');
                self::note($payment_id, __('The payment was set back to Failed after its stale save: it waits for its crypto money again, as before, and is given its subscription again if it is paid in full.', 'orboni-for-paid-member-subscriptions'));
            } elseif ($status === self::COMPLETED) {
                self::$by_hand[$payment_id] = true;
                self::hook();
            } elseif (in_array($status, [self::FAILED, self::REFUNDED], true)) {
                self::unstale($payment_id);
                self::set_meta($payment_id, self::META_FAILED, '');
                self::later($payment_id, $status === self::REFUNDED ? __('The payment was marked Refunded', 'orboni-for-paid-member-subscriptions') : __('The payment was marked Failed', 'orboni-for-paid-member-subscriptions'));
            } elseif ($status === self::PENDING) {
                // Waiting again, as anyone's pending payment: payable from its link.
                self::unstale($payment_id);
                self::set_meta($payment_id, self::META_FAILED, '');
            }
        }
        if (isset($data['amount']) && is_numeric($data['amount']) && isset($old['amount']) && abs((float) $data['amount'] - (float) $old['amount']) > 0.000001) {
            self::later($payment_id, __('The payment\'s amount was changed', 'orboni-for-paid-member-subscriptions'), 'untouched');
        }
    }

    /**
     * A payment crypto paid, set from Completed to another status by someone
     * else: a note. Paid Member Subscriptions' payment screen writes every
     * field that differs, so a screen opened while the payment was Pending
     * and saved after it was paid sets it back to Pending: told from a
     * change made on purpose by the payment's step that screen was opened
     * with ({@see SHOWN_FIELD}), and emailed to the site's admin. A change
     * from anywhere else (the payments list, another plugin) gets a plain
     * note. Its subscription is left as it is.
     */
    private static function set_back($payment_id, $status)
    {
        try {
            $label = self::status_label($status);
            $shown = self::shown($payment_id);
            if ($shown !== null && $shown !== self::step_mark($payment_id)) {
                $text = sprintf(
                    /* translators: 1: payment number, 2: a payment status, e.g. "Pending" */
                    __('Payment #%1$d was paid with crypto and Completed, and has just been set to %2$s by its screen in the admin, which was opened before the payment was recorded and saved after it: it saved the status the payment had then. Its subscription was left as it is: set the payment back to Completed if that was not meant.', 'orboni-for-paid-member-subscriptions'),
                    $payment_id,
                    $label
                );
                self::note($payment_id, $text);
                // Once a status and step: a stale save in a later round is emailed too.
                self::alert($payment_id, 'edited:'.$status.':'.self::meta($payment_id, self::META_STEP_AT), $text);
            } elseif ($shown !== null) {
                self::note($payment_id, sprintf(
                    /* translators: 1: payment number, 2: a payment status, e.g. "Refunded" */
                    __('Payment #%1$d, paid with crypto, was set to %2$s on its screen. Its subscription was left as it is.', 'orboni-for-paid-member-subscriptions'),
                    $payment_id,
                    $label
                ));
            } else {
                self::note($payment_id, sprintf(
                    /* translators: 1: payment number, 2: a payment status, e.g. "Pending" */
                    __('Payment #%1$d, paid with crypto, was set to %2$s, not on its screen (the payments list, or another plugin). Its subscription was left as it is.', 'orboni-for-paid-member-subscriptions'),
                    $payment_id,
                    $label
                ));
            }
        } catch (Throwable $e) {
            // A listener of Paid Member Subscriptions': the change itself goes on.
            Orboni_PMS_Log::error(sprintf('Payment %d: set to %s after it was paid, but that could not be noted: %s', (int) $payment_id, (string) $status, $e->getMessage()));
        }
    }

    /** A stale save's mark taken off as the admin sets the payment back: completed again then, it is given its subscription. */
    private static function unstale($payment_id)
    {
        if (self::meta($payment_id, self::META_HAND) === 'stale') {
            self::set_meta($payment_id, self::META_HAND, '');
        }
    }

    /**
     * A payment whose crypto money left the chain (Failed, its subscription
     * put back) set Completed again on its screen. A note. When the screen
     * was opened before the reversal ({@see SHOWN_FIELD} other than the step
     * now), its save is a stale one: the subscription is not given again
     * (the money is not in the wallet; giving it is the admin's to do on the
     * member's screen), and one email says so. A screen opened after it
     * (Completed on purpose) gives the subscription back as for any
     * completion by hand ({@see by_hand()}).
     *
     * @return bool whether it was a stale save, handled here
     */
    private static function marked_again($payment_id)
    {
        try {
            [, $paid_by] = self::step($payment_id);
            $shown = self::shown($payment_id);
            if ($shown === null) {
                return false;
            }
            if ($shown !== self::step_mark($payment_id)) {
                $text = sprintf(
                    /* translators: 1: payment number, 2: Orboni checkout session id */
                    __('The crypto money of payment #%1$d (Orboni payment page %2$s) left the chain, and the payment was marked Failed and its subscription put back; then its screen in the admin, opened before that, saved it as Completed again. The money is not in your wallet, so the subscription was not given again: set the payment back to Failed, or give the subscription on the member\'s screen if they paid another way.', 'orboni-for-paid-member-subscriptions'),
                    (int) $payment_id,
                    $paid_by
                );
                self::note($payment_id, $text);
                Orboni_PMS_Log::error(sprintf('Payment %d: reversed on session %s, marked Completed again by a screen opened before the reversal.', (int) $payment_id, $paid_by));
                // Once a reversal: a stale save after a later one is emailed too.
                self::alert($payment_id, 'marked_again:'.$paid_by.':'.self::meta($payment_id, self::META_STEP_AT), $text);

                return true;
            }
            self::note($payment_id, sprintf(
                /* translators: 1: payment number, 2: Orboni checkout session id */
                __('Payment #%1$d, whose crypto money (Orboni payment page %2$s) left the chain, was marked Completed on its screen.', 'orboni-for-paid-member-subscriptions'),
                (int) $payment_id,
                $paid_by
            ));
        } catch (Throwable $e) {
            // A listener of Paid Member Subscriptions': the change itself goes on.
            Orboni_PMS_Log::error(sprintf('Payment %d: marked Completed after its money left the chain, but that could not be noted: %s', (int) $payment_id, $e->getMessage()));
        }

        return false;
    }

    /**
     * The payment's step and when it was reached ("<step>|<when>"): a
     * reversal after another on the same page is told from the first.
     */
    private static function step_mark($payment_id)
    {
        return self::meta($payment_id, self::META_STEP).'|'.self::meta($payment_id, self::META_STEP_AT);
    }

    /** What the payment's screen carries ({@see SHOWN_FIELD}): "<payment>|<step>|<when>", the step "-" before there is one. */
    public static function shown_value($payment_id)
    {
        $step = self::meta($payment_id, self::META_STEP);

        return (int) $payment_id.'|'.($step !== '' ? $step : '-').'|'.self::meta($payment_id, self::META_STEP_AT);
    }

    /**
     * The payment's step its screen showed when it was opened, and when it
     * was reached ({@see step_mark()}), as Paid Member Subscriptions' own
     * save of that screen posts it; null outside that save, from a screen
     * that did not carry it, or from another payment's.
     *
     * @return string|null
     */
    private static function shown($payment_id)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- read inside Paid Member Subscriptions' own save of the payment's screen, which checked its nonce first.
        if (! is_admin() || ! isset($_POST['pms-action'], $_POST[self::SHOWN_FIELD]) || ! is_string($_POST['pms-action']) || ! is_string($_POST[self::SHOWN_FIELD])
            || sanitize_key(wp_unslash($_POST['pms-action'])) !== 'edit_payment') {
            return null;
        }
        $parts = explode('|', sanitize_text_field(wp_unslash($_POST[self::SHOWN_FIELD])), 3);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if (count($parts) !== 3 || (int) $parts[0] !== (int) $payment_id) {
            return null;
        }

        return ($parts[1] === '-' ? '' : $parts[1]).'|'.$parts[2];
    }

    /**
     * A payment deleted: its row is gone, its meta still there. Its pages
     * that can still be paid are closed once the request ends, and its
     * read-backs dropped.
     *
     * @param  mixed  $payment_id
     */
    public static function payment_deleted($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id > 0 && self::meta($payment_id, self::META_TOKEN) !== '') {
            self::later($payment_id, __('The payment was deleted', 'orboni-for-paid-member-subscriptions'), 'all', null, true);
        }
    }

    /**
     * A member subscription changed by someone else (the member's "Abandon",
     * its screen in the admin, another gateway's payment activating it, Paid
     * Member Subscriptions' daily expiry): its crypto payments still waiting
     * are looked at once the request ends ({@see still_right()}).
     *
     * @param  mixed  $subscription_id
     */
    public static function subscription_changed($subscription_id, $data = [], $old = [])
    {
        if (self::$changing || (int) $subscription_id <= 0) {
            return;
        }
        self::$touched[(int) $subscription_id] = '';
        self::hook();
    }

    /**
     * A member subscription deleted: the pages of its crypto payments still
     * waiting are closed once the request ends.
     *
     * @param  mixed  $subscription_id
     */
    public static function subscription_deleted($subscription_id, $old = [])
    {
        if ((int) $subscription_id <= 0) {
            return;
        }
        foreach (self::subscription_payments((int) $subscription_id) as $payment_id) {
            self::later($payment_id, __('Its subscription was deleted', 'orboni-for-paid-member-subscriptions'));
        }
    }

    /**
     * A member subscription's crypto payments that still wait for their
     * money ({@see waiting()}), oldest first; with `$unfinished`, those whose
     * page paid them and whose step is not done yet too.
     *
     * @return list<int>
     */
    public static function subscription_payments($subscription_id, $except = 0, $unfinished = false)
    {
        global $wpdb;

        if ((int) $subscription_id <= 0) {
            return [];
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paid Member Subscriptions' own tables, as they are now.
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT p.id FROM %i p JOIN %i s ON s.payment_id = p.id AND s.meta_key = %s AND s.meta_value = %s JOIN %i o ON o.payment_id = p.id AND o.meta_key = %s'
            .' WHERE p.payment_gateway = %s AND p.id <> %d ORDER BY p.id',
            $wpdb->prefix.'pms_payments',
            $wpdb->prefix.'pms_paymentmeta',
            'subscription_id',
            (string) (int) $subscription_id,
            $wpdb->prefix.'pms_paymentmeta',
            self::META_TOKEN,
            Orboni_PMS_Settings::ID,
            (int) $except
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return array_values(array_filter(array_map('intval', $ids), static function ($id) use ($unfinished) {
            return self::waiting($id) || ($unfinished && self::unfinished($id));
        }));
    }

    /**
     * A payment's pages closed once the request ends: `all` that can still be
     * paid (it was given up: deleted, marked Failed or Refunded, completed
     * another way, its subscription deleted, abandoned or given another way),
     * or `untouched`, only the open one nobody may be paying ({@see
     * untouched()}: a new try or a new amount replaced it).
     *
     * @param  list<string>|null  $only  these pages alone
     * @param  bool  $gone  the payment is deleted: notes go to the debug log
     * @param  bool  $spare  the member's own "Abandon": a page with a coin chosen on it is left open ({@see close_pages()})
     */
    public static function later($payment_id, $why, $how = 'all', $only = null, $gone = false, $spare = false)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0) {
            return;
        }
        self::hook();
        if (isset(self::$later[$payment_id]) && self::$later[$payment_id]['how'] === 'all' && $how !== 'all') {
            return;
        }
        $was = self::$later[$payment_id]['only'] ?? null;
        self::$later[$payment_id] = [
            'why' => (string) $why,
            'how' => $how,
            'only' => is_array($only) ? array_values(array_unique(array_merge((array) $was, $only))) : null,
            'gone' => $gone || ! empty(self::$later[$payment_id]['gone']),
            // Any other reason in the same request (the site's own) closes them at once.
            'spare' => $spare && (! isset(self::$later[$payment_id]) || ! empty(self::$later[$payment_id]['spare'])),
        ];
    }

    private static function hook()
    {
        if (! self::$hooked) {
            self::$hooked = true;
            add_action('shutdown', [self::class, 'close_later'], 1);
        }
    }

    /**
     * What someone else changed in this request, looked at now it ends, each
     * subscription's payments under its lock: payments completed by hand
     * given their subscription, payments whose subscription no longer waits
     * for them, and the pages to close.
     */
    public static function close_later()
    {
        $by_hand = array_keys(self::$by_hand);
        self::$by_hand = [];
        foreach ($by_hand as $payment_id) {
            self::locked($payment_id, static function () use ($payment_id) {
                self::by_hand($payment_id);
            });
        }
        $touched = array_keys(self::$touched);
        self::$touched = [];
        foreach ($touched as $subscription_id) {
            foreach (self::subscription_payments($subscription_id) as $payment_id) {
                if (isset(self::$later[$payment_id])) {
                    continue;
                }
                $why = self::still_right($payment_id);
                if ($why !== '') {
                    // The member's own "Abandon" spares a page with a coin chosen on it; the site's own change, never.
                    self::later($payment_id, self::given_up_text($why), 'all', null, false, $why === 'abandoned' && ! self::by_store());
                }
            }
        }
        $todo = self::$later;
        self::$later = [];
        foreach ($todo as $payment_id => $what) {
            $run = static function () use ($payment_id, $what) {
                if ($what['how'] === 'untouched') {
                    self::close_untouched($payment_id, $what['why']);
                } else {
                    self::close_pages($payment_id, ! $what['gone'], $what['why'], $what['only'], ! empty($what['spare']));
                }
                if ($what['gone']) {
                    wp_clear_scheduled_hook(self::CHECK_HOOK, [(int) $payment_id]);
                }
            };
            if ($what['gone']) {
                $run();
            } else {
                self::locked($payment_id, $run);
            }
        }
    }

    /**
     * A change the site made itself: by someone who may manage Paid Member
     * Subscriptions (its menu's capability), on a request of their own,
     * never WP-Cron's work. The member's own "Abandon" is not.
     */
    private static function by_store()
    {
        if (wp_doing_cron()) {
            return false;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Paid Member Subscriptions' own filter of the capability its screens need.
        $capability = (string) apply_filters('pms_submenu_page_capability', 'manage_options', 'pms-members-page');

        return current_user_can('manage_options') || ($capability !== '' && current_user_can($capability));
    }

    /** Some work on a payment under its subscription's lock; when another request holds it, a read-back soon. */
    private static function locked($payment_id, callable $work)
    {
        $lock = self::lock_name($payment_id);
        if (! Orboni_PMS_Lock::take($lock)) {
            self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);

            return;
        }
        try {
            $work();
        } catch (Throwable $e) {
            Orboni_PMS_Log::error(sprintf('Payment %d: %s Tried again later.', (int) $payment_id, $e->getMessage()));
            self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
        } finally {
            Orboni_PMS_Lock::release($lock);
        }
    }

    /** What happened to a payment's subscription, at the start of the notes about its pages. */
    public static function given_up_text($why)
    {
        $texts = [
            'gone' => __('Its subscription was deleted', 'orboni-for-paid-member-subscriptions'),
            'abandoned' => __('Its subscription was abandoned', 'orboni-for-paid-member-subscriptions'),
            'elsewhere' => __('Its subscription was paid another way', 'orboni-for-paid-member-subscriptions'),
        ];

        return $texts[$why] ?? __('Its subscription was changed', 'orboni-for-paid-member-subscriptions');
    }

    /**
     * A crypto payment marked Completed by someone else (on its screen in the
     * admin): the money came another way. Its subscription is given what the
     * payment was for, as for a crypto payment, once and while it still
     * waits for it; its pages that can still be paid are closed.
     */
    private static function by_hand($payment_id)
    {
        if (! self::ours($payment_id) || self::status($payment_id) !== self::COMPLETED || in_array(self::step($payment_id)[0], [self::PAYING, self::PAID, self::REVERSING], true)) {
            return;
        }
        self::fresh($payment_id);
        $hand = self::meta($payment_id, self::META_HAND);
        if ($hand === 'stale') {
            return;
        }
        if ($hand !== '1') {
            // Marked first, done after: a try that fails is finished by a later read-back ({@see check()}, {@see check_again()}).
            self::set_meta($payment_id, self::META_HAND, 'began');
            if ($hand === '') {
                self::set_meta($payment_id, self::META_HAND_AT, (string) time());
            }
            self::set_meta($payment_id, self::META_FAILED, '');
            $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
            $subscription = self::subscription($payment_id);
            try {
                if ($hand === 'began' && ($kept['decision'] ?? '') === 'apply' && ! isset($kept['taken']) && ! isset($kept['after']) && $subscription
                    && ! self::same(self::snapshot($subscription), (array) ($kept['before'] ?? [])) && self::has_what_it_gives($payment_id, $subscription)) {
                    // An earlier try gave it, and stopped after (another plugin's work on the subscription's change threw):
                    // given, not again.
                    $kept['after'] = self::snapshot($subscription);
                    self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
                    self::note($payment_id, __('The payment was marked Completed by someone else (on its screen, say): its subscription was given what the payment was for in an earlier try, which stopped after that (in another plugin\'s work, say). Nothing was given twice.', 'orboni-for-paid-member-subscriptions'));
                } elseif (isset($kept['taken'])) {
                    // Paid with crypto, then taken back when its money left the chain: given back as the payment left
                    // it, while nothing else changed the subscription since ({@see restore()}).
                    self::give($payment_id, false);
                    $subscription = self::subscription($payment_id);
                    if ($subscription && self::same(self::snapshot($subscription), (array) ($kept['after'] ?? []))) {
                        self::note($payment_id, __('The payment was marked Completed by someone else (on its screen, say): its subscription was given back as the payment had left it before its money left the chain.', 'orboni-for-paid-member-subscriptions'));
                    }
                } else {
                    $why = self::still_right($payment_id);
                    if ($why === '') {
                        self::give($payment_id, false);
                        self::note($payment_id, __('The payment was marked Completed by someone else (on its screen, say): its subscription was given what the payment was for, as for a crypto payment.', 'orboni-for-paid-member-subscriptions'));
                    } else {
                        self::note($payment_id, sprintf(
                            /* translators: %s: why, e.g. "Its subscription was abandoned" */
                            __('The payment was marked Completed by someone else (on its screen, say). Its subscription was not changed: %s since the checkout. Change it on the member\'s screen if the payment should apply to it.', 'orboni-for-paid-member-subscriptions'),
                            self::given_up_text($why)
                        ));
                    }
                }
            } catch (Throwable $e) {
                if ($hand === '') {
                    self::note($payment_id, sprintf(
                        /* translators: %s: what went wrong */
                        __('The payment was marked Completed by someone else (on its screen, say), but its subscription could not be given what the payment was for (%s). It is tried again at the next check.', 'orboni-for-paid-member-subscriptions'),
                        $e->getMessage()
                    ));
                } else {
                    // Tried again, and still not: the admin is told, once.
                    self::alert($payment_id, 'hand', sprintf(
                        /* translators: 1: payment number, 2: what went wrong */
                        __('Payment #%1$d was marked Completed by hand, but its subscription could still not be given what the payment was for (%2$s). It is tried again by itself for 14 days; check the subscription on the member\'s screen.', 'orboni-for-paid-member-subscriptions'),
                        (int) $payment_id,
                        $e->getMessage()
                    ));
                }
                throw $e;
            }
            self::set_meta($payment_id, self::META_HAND, '1');
        }
        // Its pages nobody may be paying closed, as when crypto pays it: one with a coin chosen on it is left, and money
        // on it said.
        self::close_paid($payment_id);
    }

    /**
     * One of the payment's sessions read back and applied, with the
     * subscription to itself: the webhook, the member's return and a check
     * can land in the same second, and a session read before the lock could
     * be older than what another request has applied. A step that fails is
     * logged, and a later call goes on from it; the event is taken only after
     * them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such payment) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer, or no key reads it) or
     *                                                        `failed`. Then the session, when it was read.
     */
    public static function sync($payment_id, $session_id, $event = '', $event_id = '')
    {
        $payment_id = (int) $payment_id;
        $lock = self::lock_name($payment_id);
        if (! Orboni_PMS_Lock::take($lock)) {
            self::check_again($payment_id);

            return ['busy', null];
        }

        $session = null;
        try {
            self::fresh($payment_id);
            if (! self::ours($payment_id)) {
                return ['none', null];
            }

            $taken = self::json_meta($payment_id, self::META_EVENTS);
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $key = Orboni_PMS_Settings::key_for_session($session_id);
            if ($key === '') {
                Orboni_PMS_Log::error(sprintf('Payment %d: no secret key of the mode of session %s is saved, so it cannot be read.', $payment_id, $session_id));

                return ['unavailable', null];
            }
            $read = (new Orboni_PMS_Api($key))->get_session($session_id);
            if (is_wp_error($read) && Orboni_PMS_Checkout::not_found($read)) {
                // Another key's, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_PMS_Log::info(sprintf('Payment %d: Orboni has no session %s.', $payment_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_PMS_Log::error(sprintf('Payment %d: could not read session %s: %s', $payment_id, $session_id, $read->get_error_message()));
                self::check_again($payment_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($payment_id, $session, $event);
            self::keep_end($payment_id, $session);
            self::keep_watching($payment_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_list($payment_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_PMS_Log::error(sprintf('Payment %d, session %s: %s Tried again later.', $payment_id, $session_id, $e->getMessage()));
            self::check_again($payment_id);

            return ['failed', $session];
        } finally {
            Orboni_PMS_Lock::release($lock);
        }
    }

    /**
     * While the payment's current page reads open past its time (Orboni holds
     * a page open while a network cannot be read), the end kept here is at
     * least now, and never moved back: the payment is marked Failed a day
     * after its real end, and the late window counts from it too. It is read
     * again CHECK_AGAIN minutes on, as long as it reads so; once it reads run
     * out, the read-backs after a page's end are set from the end kept.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_end($payment_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        if (! in_array($status, ['open', 'expired'], true) || (string) ($session['id'] ?? '') !== self::meta($payment_id, self::META_SESSION) || ! self::belongs($payment_id, $session)) {
            return;
        }
        $kept = (int) self::meta($payment_id, self::META_EXPIRES);
        if ($status === 'open') {
            if ($kept < time() || (int) ($session['expires_at'] ?? 0) <= time()) {
                if ($kept < time()) {
                    self::set_meta($payment_id, self::META_EXPIRES, (string) time());
                }
                // Open past its time: read again soon, whether or not another read-back was set.
                self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
            }

            return;
        }
        // Run out after it was read open past its time: the read-backs after a page's end, from the end kept
        // (those already set, or past, are left as they are).
        if ($kept > (int) ($session['expires_at'] ?? 0) + MINUTE_IN_SECONDS) {
            foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
                $at = $kept + $minutes * MINUTE_IN_SECONDS;
                if ($at > time()) {
                    wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $payment_id]);
                }
            }
        }
    }

    /** The name of a payment's lock: its subscription's, since every payment of a subscription changes the subscription. */
    public static function lock_name($payment_id)
    {
        $subscription = (int) (self::context($payment_id)['sub'] ?? 0);
        if ($subscription <= 0) {
            $payment = self::payment($payment_id);
            $subscription = $payment ? (int) $payment->member_subscription_id : 0;
        }

        return $subscription > 0 ? 'orboni_pms_lock_s'.$subscription : 'orboni_pms_lock_p'.(int) $payment_id;
    }

    /**
     * Read-backs for a new session: the payment is right even when no
     * webhook is set up and the member never comes back, and a payment that
     * arrives up to a day after the page expired is still found.
     */
    public static function schedule($payment_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $payment_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($payment_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$payment_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$payment_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    public static function add_check($payment_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $payment_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $payment_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the payment's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for as
     * long as {@see keep_watching()} would read it. While a close is kept
     * ({@see META_CLOSE}), whatever the page's age, further apart the longer
     * ago it was first kept, for 14 days: a payment completed by hand long
     * after its page ended may have a renewal's page still to close.
     */
    private static function check_again($payment_id)
    {
        $close = self::meta($payment_id, self::META_CLOSE);
        if ($close !== '') {
            $since = max(0, time() - (int) explode(' ', $close)[0]);
            if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
                self::add_check($payment_id, time() + self::back_off($since, DAY_IN_SECONDS));
            }
        }
        if (self::meta($payment_id, self::META_HAND) === 'began') {
            // Completed by hand and its subscription not given yet: tried again for 14 days from the first try,
            // whatever the page's age.
            $since = time() - (int) self::meta($payment_id, self::META_HAND_AT);
            if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
                self::add_check($payment_id, time() + self::back_off($since, DAY_IN_SECONDS));
            }
        }
        $past = time() - (int) self::meta($payment_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($payment_id)) {
            self::add_check($payment_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($payment_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the payment's pages, as last read back, has money on its way, held, or part paid while open, whether or not the payment waits for it. */
    private static function watched($payment_id)
    {
        foreach (self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way, held for review, or part paid on a page still open:
     * read back again, further apart the longer ago its page ended, for 14
     * days, so it is recorded once final (or accepted in the Orboni
     * dashboard) even when no webhook comes; on a payment that no longer
     * waits for it (completed, by another page or another way, refunded), so
     * its note and its email come once it lands or leaves the chain. When the
     * 14 days are over and it is still not complete, the site's admin is
     * emailed once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($payment_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        if (! $on_its_way || ! self::belongs($payment_id, $session)) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($payment_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));

            return;
        }

        // The last read of the watch: nothing reads it again by itself. Said once a page, the email sent or not.
        $reason = 'watch:'.(string) $session['id'];
        if (self::alerted($payment_id, $reason)) {
            return;
        }
        $waits = self::waiting($payment_id);
        self::alert($payment_id, $reason, sprintf(
            $waits
                /* translators: 1: payment number, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                ? __('A crypto payment (payment #%1$d) has not been completed after 14 days: its Orboni payment page %2$s still shows it %3$s. The payment is still waiting. Check it in the Orboni dashboard: accept it there, or settle it with the member.', 'orboni-for-paid-member-subscriptions')
                /* translators: 1: payment number, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                : __('A crypto payment on Orboni payment page %2$s of payment #%1$d, which no longer waits for it, has not been completed after 14 days: the page still shows it %3$s. Check it in the Orboni dashboard, and send the money back to the member if it arrives.', 'orboni-for-paid-member-subscriptions'),
            (int) $payment_id,
            (string) $session['id'],
            $payment
        ));
        self::note($payment_id, sprintf(
            /* translators: %s: Orboni session id */
            __('Its payment on Orboni page %s was still not complete 14 days after the page ended, and is no longer checked by itself; the site\'s admin was emailed. Accept it in the Orboni dashboard, or settle it with the member.', 'orboni-for-paid-member-subscriptions'),
            (string) $session['id']
        ));
    }

    /**
     * A scheduled read-back: the payment's newest pages, the oldest of them
     * first; then, under the subscription's lock, a payment whose page ended
     * a day ago with nothing paid is marked Failed ({@see release()}).
     */
    public static function check($payment_id)
    {
        $payment_id = (int) $payment_id;
        try {
            if (! self::ours($payment_id)) {
                wp_clear_scheduled_hook(self::CHECK_HOOK, [$payment_id]);

                return;
            }

            $unread = self::read_back($payment_id);
            $lock = self::lock_name($payment_id);
            if (! Orboni_PMS_Lock::take($lock)) {
                self::check_again($payment_id);

                return;
            }
            try {
                self::fresh($payment_id);
                if (self::status($payment_id) === self::COMPLETED && ! in_array(self::step($payment_id)[0], [self::PAYING, self::PAID, self::REVERSING], true)
                    && ! in_array(self::meta($payment_id, self::META_HAND), ['1', 'stale'], true)) {
                    // Completed by someone else in a request that could not look at it, or whose try failed.
                    self::by_hand($payment_id);
                }
                self::release($payment_id, $unread);
            } finally {
                Orboni_PMS_Lock::release($lock);
            }
            self::close_kept($payment_id);
            self::close_spared($payment_id);
        } catch (Throwable $e) {
            Orboni_PMS_Log::error(sprintf('Payment %d: %s Tried again later.', $payment_id, $e->getMessage()));
            try {
                self::check_again($payment_id);
            } catch (Throwable $again) {
                // The database itself failing, say: nothing is set, and the cron callback ends quietly.
                Orboni_PMS_Log::error(sprintf('Payment %d: the next read-back could not be set either: %s', $payment_id, $again->getMessage()));
            }
        }
    }

    /**
     * The payment's newest pages read back and applied now, the oldest of
     * them first.
     *
     * @return list<string> the pages that could not be (Orboni did not
     *                      answer, another request has the payment, a step
     *                      failed): none when all of them were
     */
    public static function read_back($payment_id)
    {
        $unread = [];
        foreach (array_slice(self::sessions($payment_id), -self::PAGES_READ) as $id) {
            if (self::keyless_gone($payment_id, $id)) {
                continue;
            }
            [$result] = self::sync($payment_id, $id);
            if (! in_array($result, ['applied', 'duplicate', 'gone'], true)) {
                $unread[] = $id;
            }
        }

        return $unread;
    }

    /**
     * The payment's pages that could still take money, as last recorded (not
     * paid, not ended over a day ago), read back and applied now: before a
     * new try for its subscription is taken, money that arrived on one since
     * it was last read is known.
     *
     * @param  array<string, array<string, mixed>>  $busy  filled with the pages another request holds, as read just now (read only)
     * @return array<string, array<string, mixed>>|null the pages read, by id; null when one of them could not be read
     */
    public static function read_open($payment_id, &$busy = [])
    {
        $states = self::states($payment_id);
        $ended = ! self::late($payment_id);
        $read = [];
        foreach (array_slice(self::sessions($payment_id), -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0) || self::keyless_gone($payment_id, $id)) {
                continue;
            }
            [$result, $session] = self::sync($payment_id, $id);
            if ($result === 'busy') {
                // Another request records it now: read only, to say what it shows.
                $key = Orboni_PMS_Settings::key_for_session($id);
                $seen = $key !== '' ? (new Orboni_PMS_Api($key))->get_session($id) : null;
                if (is_array($seen) && self::belongs($payment_id, $seen)) {
                    $busy[$id] = $seen;
                }
            }
            if (! in_array($result, ['applied', 'duplicate', 'gone'], true)) {
                return null;
            }
            if (is_array($session)) {
                $read[$id] = $session;
            }
        }

        return $read;
    }

    /**
     * A page whose mode's key is no longer saved (the site went live and its
     * test key was removed), and whose late window is over: it can no longer
     * be paid, so it is passed over as a page Orboni has no record of. A
     * note says so, once a page.
     */
    public static function keyless_gone($payment_id, $session_id)
    {
        if (Orboni_PMS_Settings::key_for_session($session_id) !== '' || self::late($payment_id)) {
            return false;
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_KEYLESS), 'is_string'));
        if (! in_array((string) $session_id, $said, true)) {
            $said[] = (string) $session_id;
            self::set_list($payment_id, self::META_KEYLESS, $said);
            self::note($payment_id, sprintf(
                /* translators: 1: Orboni checkout session id, 2: "live" or "test" */
                __('Orboni\'s payment page %1$s is a %2$s page, and no %2$s secret key is saved any more. It ended over a day ago, so it can no longer be paid: it is passed over. Check it in the Orboni dashboard if you think it was paid.', 'orboni-for-paid-member-subscriptions'),
                (string) $session_id,
                strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live'
            ));
        }

        return true;
    }

    /**
     * How far the payment got, and the page that paid it; two empty strings
     * while none has.
     *
     * @return array{0: string, 1: string}
     */
    public static function step($payment_id)
    {
        $parts = explode(' ', self::meta($payment_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step not done yet. */
    public static function unfinished($payment_id)
    {
        return in_array(self::step($payment_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** A page of this payment paid it, as this gateway recorded. */
    public static function paid_by_us($payment_id)
    {
        return self::step($payment_id)[0] === self::PAID;
    }

    /** What the payment did to its subscription once paid: "apply" (given), or why it was not ('' before it was paid). */
    public static function decision($payment_id)
    {
        return (string) (self::json_meta($payment_id, self::META_SUBSCRIPTION)['decision'] ?? '');
    }

    /** @return array<string, string> by page */
    public static function states($payment_id)
    {
        $states = [];
        foreach (self::json_meta($payment_id, self::META_STATE) as $id => $state) {
            if (is_string($state)) {
                $states[(string) $id] = $state;
            }
        }

        return $states;
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($payment_id, array $session)
    {
        self::set_list($payment_id, self::META_STATE, self::states_with($payment_id, $session));
    }

    /**
     * The payment's pages as last read back, with `$session` as it was just
     * read: what a page shows now, before it is kept, decides.
     *
     * @param  array<string, mixed>|null  $session
     * @return array<string, string>
     */
    private static function states_with($payment_id, $session = null)
    {
        $states = self::states($payment_id);
        if (is_array($session) && (string) ($session['id'] ?? '') !== '') {
            $states[(string) $session['id']] = self::state($session);
        }

        return $states;
    }

    /**
     * Money arrived, or is on its way, on one of the payment's pages: a
     * payment that completes by itself once it is final. Part of the amount
     * on a page that closed does not: the site settles it.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function on_its_way($payment_id, $states = null)
    {
        foreach ($states ?? self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way to one of the payment's pages, as last read back: on
     * the chain, or part of it on a page still open. Not held for review,
     * nor closed part paid: those wait for the site, not for the chain.
     */
    public static function moving($payment_id)
    {
        foreach (self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if ($payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money held for the site's review on one of the payment's pages, as last read back.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function held($payment_id, $states = null)
    {
        foreach ($states ?? self::states($payment_id) as $state) {
            if (substr((string) $state, -5) === ':held') {
                return true;
            }
        }

        return false;
    }

    /**
     * One of the payment's pages was paid in full, and the payment still
     * waits: what arrived did not cover what it costs now. Not on its way.
     */
    public static function paid_short($payment_id)
    {
        return in_array('complete:paid', self::states($payment_id), true) && ! self::unfinished($payment_id) && self::waiting($payment_id);
    }

    /**
     * One of the payment's pages closed with part of the amount paid: the member is to settle it with the site.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function part_paid_closed($payment_id, $states = null)
    {
        return in_array('expired:partially_paid', $states ?? self::states($payment_id), true);
    }

    /** The payment's current page is still open, by its own time: it can be paid. */
    public static function page_open($payment_id)
    {
        $id = self::meta($payment_id, self::META_SESSION);
        $state = (string) (self::states($payment_id)[$id] ?? '');

        return $id !== '' && (int) self::meta($payment_id, self::META_EXPIRES) > time() && strpos($state, 'expired:') !== 0 && strpos($state, 'complete:') !== 0;
    }

    /**
     * The payment's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it.
     */
    public static function late($payment_id)
    {
        return (int) self::meta($payment_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /** A page closed in this request (the member's back link): a status change that follows does not read it again. */
    public static function closed_now($session_id)
    {
        self::$closed[(string) $session_id] = true;
    }

    /**
     * A payment no longer to be paid: its pages that can still be paid are
     * closed at Orboni — the open ones, and those that ran out less than a
     * day ago, on which Orboni would still complete a late payment. Money
     * that still arrives on a closed page is held for the site's review in
     * the Orboni dashboard, never completed; a page paid meanwhile stays
     * paid, and the webhook or a check says so on the payment.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. So that page is left as it is, and a note names it.
     * Nor one that cannot be read just now: a note asks to look at it, and
     * nothing tries again. Only this site's pages ({@see belongs()}). Each
     * page is asked once, with a short wait: once Orboni is not reached, no
     * other page of that request is asked, and each page left unread gets its
     * note.
     *
     * @param  bool  $notes  whether the payment is to be told (no: the debug log)
     * @param  string  $why  what happened, at the start of the notes: "Its subscription was deleted"
     * @param  list<string>|null  $only  these pages alone
     * @param  bool  $spare  the member's own "Abandon", not the site's: a page with a coin chosen on it, open or
     *                       ended less than an hour ago, is left open (they may have sent the payment from an
     *                       exchange), kept with its end, and closed an hour after that end by a read-back
     *                       ({@see close_spared()})
     */
    public static function close_pages($payment_id, $notes, $why, $only = null, $spare = false)
    {
        $payment_id = (int) $payment_id;
        self::fresh($payment_id);
        $sessions = self::sessions($payment_id);
        if (is_array($only)) {
            $sessions = array_values(array_intersect($sessions, $only));
        }
        if ($sessions === []) {
            return;
        }

        $say = static function ($message) use ($payment_id, $notes) {
            if ($notes) {
                self::note($payment_id, $message);
            } else {
                Orboni_PMS_Log::error(sprintf('Payment %d: %s', $payment_id, $message));
            }
        };
        $states = self::states($payment_id);
        $ended = ! self::late($payment_id);
        $spared = [];
        foreach (array_slice($sessions, -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (isset(self::$closed[$id]) || strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $key = Orboni_PMS_Settings::key_for_session($id);
            if ($key === '' && $ended) {
                continue;
            }
            $api = new Orboni_PMS_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_PMS_Checkout::not_found($session)) {
                    Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be read to close it: %s', $payment_id, $id, $session->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "Its subscription was deleted", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-paid-member-subscriptions'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs($payment_id, $session)) {
                Orboni_PMS_Log::error(sprintf('Payment %d: session %s is not this site\'s; not closed.', $payment_id, $id));
                if ($notes) {
                    self::foreign($payment_id, $session);
                }

                continue;
            }
            if (self::money_on_its_way($session)) {
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "Its subscription was deleted", 2: Orboni checkout session id */
                    __('%1$s, but money for it is on its way to, or has arrived on, its Orboni payment page %2$s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-paid-member-subscriptions'),
                    $why,
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            if ($spare && self::coin_waits($payment_id, $session)) {
                Orboni_PMS_Log::info(sprintf('Payment %d: %s, but a coin is chosen on session %s; it is closed an hour after its end.', $payment_id, $why, $id));
                $spared[$id] = self::spare_end($payment_id, $session);
                if (! array_key_exists($id, self::json_meta($payment_id, self::META_CANCEL_SPARED))) {
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "Its subscription was abandoned", 2: Orboni checkout session id */
                        __('%1$s by the member, but a coin was chosen on its Orboni payment page %2$s, so the page was left open for now: they may have sent the payment from an exchange. An hour after the page\'s end it is closed, unless money is on its way on it. A payment that arrives on it meanwhile is noted here and emailed to you; the subscription is not changed by it.', 'orboni-for-paid-member-subscriptions'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_PMS_Checkout::not_found($closed)) {
                    Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be closed: %s', $payment_id, $id, $closed->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "Its subscription was deleted", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-paid-member-subscriptions'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "Its subscription was deleted", 2: Orboni checkout session id */
                    __('%1$s: its Orboni payment page %2$s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-paid-member-subscriptions'),
                    $why,
                    $id
                ));
            }
        }
        if ($spared !== []) {
            try {
                // Kept with their end, beside those kept before (read fresh): a read-back looks at each once it should have
                // run out, and closes it an hour after.
                self::fresh($payment_id);
                $all = self::json_meta($payment_id, self::META_CANCEL_SPARED);
                foreach ($spared as $id => $ends) {
                    // Never sooner than an end kept before: an "Abandon" again moves no page's close earlier.
                    $all[$id] = max((int) $ends, (int) ($all[$id] ?? 0));
                }
                self::set_list($payment_id, self::META_CANCEL_SPARED, $all);
                self::add_check($payment_id, min(array_map([self::class, 'spare_look'], $all)));
            } catch (Throwable $e) {
                Orboni_PMS_Log::error(sprintf('Payment %d: the pages left open for their coin could not be kept to close later: %s', $payment_id, $e->getMessage()));
            }
        }
    }

    /**
     * The pages the member's own "Abandon" left open for the coin chosen on
     * them ({@see close_pages()}), each with its end. A read-back that finds
     * one past that end reads it, under the subscription's lock, while the
     * payment still waits and its subscription is still abandoned. Still
     * open, held by Orboni past its time (a network it cannot read), it is
     * looked at again a quarter of an hour later, its end kept as that look
     * ({@see spare_end()}). Run out, it waits until an hour after the later
     * of that end and Orboni's, then it is closed while it is this payment's,
     * nothing is paid or on its way on it, and Orboni could still complete a
     * payment on it ({@see payable()}). One Orboni could not be read about,
     * or would not close, is tried again a quarter of an hour later. Past
     * LATE_HOURS after its end it is let go: Orboni completes nothing on it
     * any more.
     */
    private static function close_spared($payment_id)
    {
        self::fresh($payment_id);
        if (self::meta($payment_id, self::META_CANCEL_SPARED) === '') {
            return;
        }
        $lock = self::lock_name($payment_id);
        if (! Orboni_PMS_Lock::take($lock)) {
            self::check_again($payment_id);

            return;
        }
        $retry = false;
        try {
            self::fresh($payment_id);
            $spared = self::json_meta($payment_id, self::META_CANCEL_SPARED);
            $left = [];
            // Still given up by the member: a subscription taken up again lets its pages go.
            $abandoned = self::waiting($payment_id) && self::still_right($payment_id) === 'abandoned';
            foreach ($spared as $id => $ends) {
                $id = (string) $id;
                $ends = (int) $ends;
                if (! $abandoned || $ends < time() - self::LATE_HOURS * HOUR_IN_SECONDS) {
                    continue;
                }
                if ($ends > time()) {
                    // Not run out yet, as far as anyone knows: nothing to look at.
                    $left[$id] = $ends;

                    continue;
                }
                $key = Orboni_PMS_Settings::key_for_session($id);
                $api = new Orboni_PMS_Api($key, true);
                $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
                if (is_wp_error($session)) {
                    if (! Orboni_PMS_Checkout::not_found($session)) {
                        Orboni_PMS_Log::error(sprintf('Payment %d: session %s, left open for its coin, could not be read to close it: %s', (int) $payment_id, $id, $session->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                if (! self::belongs($payment_id, $session)) {
                    continue;
                }
                if (($session['status'] ?? '') === 'open') {
                    $left[$id] = max($ends, self::spare_end($payment_id, $session));

                    continue;
                }
                // The later of its end as kept (it was seen open until then) and Orboni's.
                $ends = max($ends, self::ends_kept($payment_id, $session));
                if ($ends + self::COIN_SECONDS > time()) {
                    $left[$id] = $ends;

                    continue;
                }
                if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! self::payable($session)) {
                    continue;
                }
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_PMS_Checkout::not_found($closed)) {
                        Orboni_PMS_Log::error(sprintf('Payment %d: session %s, left open for its coin, could not be closed: %s', (int) $payment_id, $id, $closed->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    self::$closed[$id] = true;
                    Orboni_PMS_Log::info(sprintf('Payment %d: session %s, left open for its coin, closed an hour after its end.', (int) $payment_id, $id));
                    self::note($payment_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('Its Orboni payment page %s, left open for the coin chosen on it when the member abandoned the subscription, is closed now, an hour after its end: a payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-paid-member-subscriptions'),
                        $id
                    ));
                }
            }
            if ($left !== $spared) {
                if ($left === []) {
                    delete_metadata('payment', (int) $payment_id, self::META_CANCEL_SPARED);
                } else {
                    self::set_list($payment_id, self::META_CANCEL_SPARED, $left);
                }
            }
            if ($left !== []) {
                $next = min(array_map([self::class, 'spare_look'], $left));
                // Never sooner than CHECK_AGAIN minutes after a read or close that failed, nor in a loop.
                self::add_check($payment_id, max($next, time() + ($retry ? self::CHECK_AGAIN * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS)));
            }
        } catch (Throwable $e) {
            Orboni_PMS_Log::error(sprintf('Payment %d: the pages left open for their coin were not closed: %s', (int) $payment_id, $e->getMessage()));
            self::check_again($payment_id);
        } finally {
            Orboni_PMS_Lock::release($lock);
        }
    }

    /**
     * A page with a coin chosen, left open by the member's "Abandon": when it
     * ends, as kept. Orboni's end while it is open before it; one Orboni
     * still shows open past its time (a network it cannot read) is open at
     * least until it is looked at again, CHECK_AGAIN minutes on, so the hour
     * after it counts from no sooner than it ran out.
     *
     * @param  array<string, mixed>  $session
     */
    private static function spare_end($payment_id, array $session)
    {
        $ends = self::ends_kept($payment_id, $session);

        return ($session['status'] ?? '') === 'open' && $ends <= time() ? time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS : $ends;
    }

    /** When a page the member's "Abandon" left open is to be looked at: at its end while that is ahead, an hour after it once it is past. */
    private static function spare_look($ends)
    {
        return (int) $ends > time() ? (int) $ends : (int) $ends + self::COIN_SECONDS;
    }

    /**
     * A page with a coin chosen on it, open or ended less than an hour ago
     * (COIN_SECONDS): an address was shown, and a transfer sent from an
     * exchange may not be seen yet. Its end the latest known: Orboni's, the
     * end kept for the current page, and the one an earlier "Abandon" kept
     * for it ({@see META_CANCEL_SPARED}).
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_waits($payment_id, array $session)
    {
        $ends = max(self::ends_kept($payment_id, $session), (int) (self::json_meta($payment_id, self::META_CANCEL_SPARED)[(string) ($session['id'] ?? '')] ?? 0));

        return ! empty($session['payment'])
            && (($session['status'] ?? '') === 'open' || $ends > time() - self::COIN_SECONDS);
    }

    /**
     * When the page ended: Orboni's end, or, for the payment's current page,
     * the end kept here when that is later ({@see keep_end()}: Orboni held
     * the page open past its time, and its own end stayed where it was).
     *
     * @param  array<string, mixed>  $session
     */
    private static function ends_kept($payment_id, array $session)
    {
        $ends = (int) ($session['expires_at'] ?? 0);
        if ((string) ($session['id'] ?? '') === self::meta($payment_id, self::META_SESSION)) {
            $ends = max($ends, (int) self::meta($payment_id, self::META_EXPIRES));
        }

        return $ends;
    }

    /**
     * The payment's current page closed when nobody may be paying it: a new
     * try for its subscription, or a new amount, replaced it. As Orboni shows
     * it now ({@see untouched()}); a page with a coin picked on it, a
     * transfer to it perhaps on its way, is left open, and a note says so.
     */
    public static function close_untouched($payment_id, $why)
    {
        $payment_id = (int) $payment_id;
        $current = self::meta($payment_id, self::META_SESSION);
        if ($current === '' || isset(self::$closed[$current]) || ! self::page_open($payment_id)) {
            return;
        }
        $session = self::untouched($payment_id, $current);
        if ($session === null) {
            self::note($payment_id, sprintf(
                /* translators: 1: what happened, e.g. "A new payment was started for its subscription", 2: Orboni checkout session id */
                __('%1$s, but its Orboni payment page %2$s was left open: a coin is chosen on it, or it could not be checked, so the member may be paying it. A payment on it is still recorded.', 'orboni-for-paid-member-subscriptions'),
                $why,
                $current
            ));

            return;
        }
        $closed = (new Orboni_PMS_Api(Orboni_PMS_Settings::key_for_session($current), true))->expire_session($current);
        if (is_wp_error($closed) || empty($closed['closed_at'])) {
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be closed.', $payment_id, $current));

            return;
        }
        self::$closed[$current] = true;
        self::note($payment_id, sprintf(
            /* translators: 1: what happened, e.g. "A new payment was started for its subscription", 2: Orboni checkout session id */
            __('%1$s: its Orboni payment page %2$s, with nothing paid and no coin chosen on it, was closed.', 'orboni-for-paid-member-subscriptions'),
            $why,
            $current
        ));
    }

    /**
     * The page, as Orboni shows it now, is one nobody may be paying: this
     * site's, open, unpaid, within its time, and no coin picked on it yet.
     * A page closed while a transfer to it is being sent would hold that
     * transfer for review; Orboni keeps a page open past its time while it
     * cannot read a network.
     *
     * @return array<string, mixed>|null the page, when it is one
     */
    public static function untouched($payment_id, $session_id)
    {
        $key = $session_id !== '' ? Orboni_PMS_Settings::key_for_session($session_id) : '';
        $session = $key !== '' ? (new Orboni_PMS_Api($key, true))->get_session($session_id) : null;
        if (is_wp_error($session)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be read to see whether it can be closed: %s', (int) $payment_id, $session_id, $session->get_error_message()));
        }

        return self::is_untouched($payment_id, $session) ? $session : null;
    }

    /**
     * Whether the page, paid in full, pays the payment as it is now (its
     * amount, in its currency and mode): read only, nothing noted. What the
     * member is told while another request records it.
     *
     * @param  array<string, mixed>  $session
     */
    public static function covered($payment_id, array $session)
    {
        $due = self::amount($payment_id);

        return ! empty($session['livemode']) === (self::mode($payment_id) === 'live')
            && strtoupper((string) ($session['currency'] ?? '')) === self::currency($payment_id)
            && $due > 0 && (int) ($session['amount_total'] ?? 0) >= $due;
    }

    /**
     * A page of this payment, open with nothing paid, with a coin chosen on
     * it: the member may be paying it.
     *
     * @param  mixed  $session
     */
    public static function picking($payment_id, $session)
    {
        return is_array($session) && self::belongs($payment_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the member
     * comes back by it.
     */
    public static function spare($payment_id, $session_id)
    {
        $spared = array_values(array_filter(self::json_meta($payment_id, self::META_SPARED), 'is_string'));
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_list($payment_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /** @param  mixed  $session  a page as just read */
    public static function is_untouched($payment_id, $session)
    {
        return is_array($session) && self::belongs($payment_id, $session) && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time() && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the site's
     * review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This payment's session: made for it by this site. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($payment_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, self::sessions($payment_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) (int) $payment_id
            && (string) (((array) ($session['metadata'] ?? []))['pms_site'] ?? '') === Orboni_PMS_Settings::site_key();
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($payment_id, array $session, $event = '')
    {
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($payment_id, $session)) {
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s is not this payment\'s; left alone.', $payment_id, $id));
            self::foreign($payment_id, $session);

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        [$step, $paid_by] = self::step($payment_id);
        if ($paid_by !== '') {
            self::follow($payment_id, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($payment_id)[$id] ?? '') === $state) {
            return;
        }

        if (! self::waiting($payment_id)) {
            // Completed another way, refunded or failed by an admin meanwhile: not changed by itself. Money that arrives anyway is said,
            // and so is money seen there before that is gone.
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($payment_id, $session);
            } else {
                self::vanished($payment_id, $session, __('This payment no longer waits for it: nothing is to be sent back for it.', 'orboni-for-paid-member-subscriptions'));
            }
        } elseif ($paid_here) {
            if (! self::complete($payment_id, $session)) {
                return;
            }
        } else {
            self::note_unpaid($payment_id, $session);
        }

        self::set_state($payment_id, $session);
    }

    /**
     * Money arrived for a payment that is not waiting for it: one note, and
     * one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($payment_id, array $session)
    {
        $status = self::status($payment_id);
        if ((string) ($session['payment_status'] ?? '') === 'processing') {
            // On its way only: said once a page (not again as the page's own status moves on), and emailed once it
            // lands (or if it leaves the chain).
            if ((string) (explode(':', (string) (self::states($payment_id)[(string) $session['id']] ?? ''), 2)[1] ?? '') === 'processing') {
                return;
            }
            self::note($payment_id, sprintf(
                /* translators: 1: Orboni session id, 2: the payment's status, e.g. "Refunded" */
                __('A payment is on its way to Orboni session %1$s for this payment, whose status is %2$s. It is not counted for it: once it is final, a note here says so.', 'orboni-for-paid-member-subscriptions'),
                (string) $session['id'],
                self::status_label($status)
            ));

            return;
        }
        if ($status === self::COMPLETED) {
            $reason = 'not_waiting_completed';
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this payment, which was marked Completed another way before this one was recorded. Check whether the member also paid another way before sending anything back.', 'orboni-for-paid-member-subscriptions'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $reason = 'not_waiting_'.$status;
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the payment's status, e.g. "Refunded" */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this payment, whose status is %3$s. It was left as it is: send the money back from your wallet, or complete the payment by hand.', 'orboni-for-paid-member-subscriptions'),
                (string) $session['id'],
                self::money($session, 'amount_received'),
                self::status_label($status)
            );
        }
        self::note($payment_id, $text);
        Orboni_PMS_Log::error(sprintf('Payment %d: paid on session %s while %s.', $payment_id, $session['id'], $status));
        // Once a page and kind: held, part of it, or all of it.
        self::alert($payment_id, $reason.':'.(string) $session['id'].':'.(string) ($session['payment_status'] ?? ''), $text);
    }

    /**
     * Money a page had (on its way, held, part paid, paid) that Orboni now
     * shows unpaid: it left the chain, or never confirmed. Judged by the page
     * as just read; its state as last applied says what money was on it. A
     * note, and one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $then  what it means for the payment
     * @return bool whether it was so
     */
    private static function vanished($payment_id, array $session, $then)
    {
        $id = (string) $session['id'];
        $was = (string) (explode(':', (string) (self::states($payment_id)[$id] ?? ''), 2)[1] ?? '');
        if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            return false;
        }
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: payment number */
            __('The payment that was on its way to Orboni payment page %1$s (payment #%2$d), or that arrived on it, is no longer there: it left the chain, or was never confirmed. Nothing arrived from it.', 'orboni-for-paid-member-subscriptions'),
            $id,
            (int) $payment_id
        ).' '.$then;
        self::note($payment_id, $text);
        Orboni_PMS_Log::error(sprintf('Payment %d: the money on session %s (%s) is gone.', (int) $payment_id, $id, $was));
        self::alert($payment_id, 'vanished:'.$id.':'.$was, $text);

        return true;
    }

    /** "Refunded", "Completed": Paid Member Subscriptions' name for a payment status. */
    private static function status_label($status)
    {
        if ($status === '') {
            return __('deleted', 'orboni-for-paid-member-subscriptions');
        }
        $labels = function_exists('pms_get_payment_statuses') ? (array) pms_get_payment_statuses() : [];

        return (string) ($labels[$status] ?? $status);
    }

    /**
     * The note for a session that has not paid the payment; an email to the
     * site's admin when money arrived that waits for them.
     *
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($payment_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($payment_id, __('A payment is on the chain and waiting for confirmations. The payment is completed by itself once it is final.', 'orboni-for-paid-member-subscriptions'));

                return;

            case 'partially_paid':
                if ($status === 'expired') {
                    $text = sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the member (send it back, or ask for the difference and complete the payment by hand); Orboni will not complete this payment.', 'orboni-for-paid-member-subscriptions'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    );
                    self::note($payment_id, $text);
                    self::alert($payment_id, 'part_paid:'.(string) $session['id'], $text);

                    return;
                }
                self::note($payment_id, sprintf(
                    /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                    __('Partly paid so far: %1$s of %2$s. The payment page asks the member for the rest.', 'orboni-for-paid-member-subscriptions'),
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                ));

                return;

            case 'held':
                $text = sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this payment is completed.', 'orboni-for-paid-member-subscriptions'),
                    (string) ($session['review_reason'] ?? '—')
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'held:'.(string) $session['id'], $text);

                return;
        }

        // Money that was on its way to this page, or held on it, and is no longer there: it left the chain, or never
        // confirmed (Orboni shows the page unpaid again).
        self::vanished($payment_id, $session, __('The payment waits as for an unpaid page, and is marked Failed a day after its page ended if nothing else arrives.', 'orboni-for-paid-member-subscriptions'));

        if ($status === 'expired' && $payment === 'unpaid' && self::meta($payment_id, self::META_SESSION) === (string) $session['id']) {
            self::note($payment_id, __('The Orboni payment page expired with nothing paid. The payment stays Pending for a day, while a late payment on the page may still arrive and complete it: the member can pay it again from the "Pay with crypto" link. It is marked Failed after that.', 'orboni-for-paid-member-subscriptions'));
        }
    }

    /**
     * The payment's current page ended over LATE_HOURS ago with nothing
     * paid, as just read (`$unread`: the pages that could not be), and no
     * money is on its way, held or part paid on any of its pages: Orboni
     * can no longer complete it, so the payment is marked Failed, as Paid
     * Member Subscriptions marks a PayPal payment it never heard back of. A
     * current page that could not be read (its mode's key removed or replaced,
     * Orboni not reached) is judged the same way once that day is over, so a
     * payment never waits for good. The subscription is left as it is: the
     * member pays it again from their account.
     */
    private static function release($payment_id, array $unread)
    {
        if (self::late($payment_id) || self::status($payment_id) !== self::PENDING || ! self::waiting($payment_id) || self::unfinished($payment_id)) {
            return;
        }
        $states = self::states($payment_id);
        if (self::on_its_way($payment_id, $states) || self::held($payment_id, $states) || self::part_paid_closed($payment_id, $states)) {
            return;
        }
        $current = self::meta($payment_id, self::META_SESSION);
        $state = (string) ($states[$current] ?? '');
        // Read now, it decides; not read (Orboni not reached, its mode's key gone), its day over decides.
        $unreadable = in_array($current, $unread, true) || Orboni_PMS_Settings::key_for_session($current) === '';
        if ($current === '' || (! $unreadable && $state !== 'expired:unpaid')) {
            return;
        }
        // The member made a newer payment for the subscription, or it no longer waits for this one: Paid Member
        // Subscriptions' "payment failed" email would only mislead them.
        $quiet = self::still_right($payment_id) !== '' || self::newer_payment($payment_id);
        self::$changing = true;
        try {
            self::set_meta($payment_id, self::META_FAILED, '1');
            $payment = self::payment($payment_id);
            if ($payment) {
                self::without($quiet ? [self::FAILED_EMAIL] : [], static function () use ($payment) {
                    $payment->update(['status' => self::FAILED]);
                });
            }
        } finally {
            self::$changing = false;
        }
        if (self::status($payment_id) !== self::FAILED) {
            throw new RuntimeException('The payment was not marked Failed.');
        }
        self::note($payment_id, ($state === 'expired:unpaid'
            ? __('The Orboni payment page ended over a day ago with nothing paid, so the payment is marked Failed. The member can pay for the subscription again from their account.', 'orboni-for-paid-member-subscriptions')
            : __('The Orboni payment page could not be read for over a day after it ended (its key removed or replaced, or Orboni not reached), and no payment was recorded on it: the payment is marked Failed. A payment found on it later is still recorded.', 'orboni-for-paid-member-subscriptions'))
            .($quiet ? ' '.__('A newer payment was made for its subscription, or it no longer waits for this one, so Paid Member Subscriptions\' "payment failed" email was not sent.', 'orboni-for-paid-member-subscriptions') : ''));
    }

    /**
     * A payment made after this one for the same subscription, by any
     * gateway; with `$pending`, one still Pending.
     */
    public static function newer_payment($payment_id, $pending = false)
    {
        global $wpdb;

        $subscription = (int) (self::context($payment_id)['sub'] ?? 0);
        if ($subscription <= 0) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paid Member Subscriptions' own tables, as they are now.
        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT p.id FROM %i p JOIN %i s ON s.payment_id = p.id AND s.meta_key = %s AND s.meta_value = %s WHERE p.id > %d AND (%d = 0 OR p.status = %s) LIMIT 1',
            $wpdb->prefix.'pms_payments',
            $wpdb->prefix.'pms_paymentmeta',
            'subscription_id',
            (string) $subscription,
            (int) $payment_id,
            $pending ? 1 : 0,
            self::PENDING
        ));
    }

    /**
     * Some work with these hooks of Paid Member Subscriptions' on
     * `pms_payment_update` taken off for it (each put back as it was).
     *
     * @param  list<array{0: string, 1: callable}>  $hooks  the hook and its callback
     */
    public static function without(array $hooks, callable $work)
    {
        $removed = [];
        foreach ($hooks as [$hook, $callback]) {
            $priority = has_action($hook, $callback);
            if ($priority !== false) {
                remove_action($hook, $callback, $priority);
                $removed[] = [$hook, $callback, $priority];
            }
        }
        try {
            $work();
        } finally {
            foreach ($removed as [$hook, $callback, $priority]) {
                add_action($hook, $callback, $priority, 3);
            }
        }
    }

    /**
     * Paid in full: the page that paid it saved first, then the payment
     * completed and the subscription given.
     *
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when a step was not done
     */
    private static function complete($payment_id, array $session)
    {
        if (! self::covers($payment_id, $session)) {
            return true;
        }
        self::reach($payment_id, self::PAYING, (string) $session['id']);
        self::note($payment_id, self::paid_note($session));
        self::grant($payment_id, $session);

        return false;
    }

    /**
     * Whether the page asked the payment's whole amount, in its currency and
     * the payment's own mode. Not when it costs more now (its amount raised
     * by an admin), nor for a page of the other mode. Said once in a note,
     * and in one email to the site's admin, when it does not.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers($payment_id, array $session)
    {
        $mode = self::mode($payment_id);
        $new = (self::states($payment_id)[(string) $session['id']] ?? '') !== self::state($session);
        if (! empty($session['livemode']) !== ($mode === 'live')) {
            if ($new) {
                $text = sprintf(
                    /* translators: 1: Orboni session id, 2: the page's mode, "live" or "test", 3: the payment's mode */
                    __('Orboni completed a payment on page %1$s, a %2$s page, but this payment was made in %3$s mode. It was not completed: check it.', 'orboni-for-paid-member-subscriptions'),
                    (string) $session['id'],
                    empty($session['livemode']) ? 'test' : 'live',
                    $mode
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'mode:'.(string) $session['id'], $text);
                Orboni_PMS_Log::error(sprintf('Payment %d: session %s is of the other mode than the payment (%s).', $payment_id, (string) $session['id'], $mode));
            }

            return false;
        }
        $currency = self::currency($payment_id);
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = self::amount($payment_id);
        if ($asked_in === $currency && $asked >= $due && $due > 0) {
            if ($asked > $due && $new) {
                // Paid on a page made before the payment's amount was lowered: completed, and the difference is the site's to send back.
                $text = sprintf(
                    /* translators: 1: the amount the page asked, 2: the payment's amount now, 3: the difference, each with its currency */
                    __('Orboni completed a payment of %1$s, but this payment is for %2$s now (its amount was lowered). It was completed: send the %3$s paid over its amount back from your wallet, or settle it with the member.', 'orboni-for-paid-member-subscriptions'),
                    Orboni_PMS_Settings::format_minor($asked, $asked_in),
                    Orboni_PMS_Settings::format_minor($due, $currency),
                    Orboni_PMS_Settings::format_minor($asked - $due, $currency)
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'over:'.(string) $session['id'], $text);
            }

            return true;
        }

        if ($new) {
            $text = sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the payment's amount, with its currency */
                __('Orboni completed a payment of %1$s, but this payment is for %2$s. It was not completed: check it, and settle the difference with the member or complete it by hand.', 'orboni-for-paid-member-subscriptions'),
                Orboni_PMS_Settings::format_minor($asked, $asked_in),
                Orboni_PMS_Settings::format_minor($due, $currency)
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'short:'.(string) $session['id'], $text);
            Orboni_PMS_Log::error(sprintf('Payment %d: session %s paid %d %s, the payment is for %d %s.', $payment_id, (string) $session['id'], $asked, $asked_in, $due, $currency));
        }

        return false;
    }

    /**
     * What is left of a paid payment: the page that paid it as its
     * transaction, the payment Completed, and its subscription given what it
     * was for while it still waits for it ({@see still_right()}, decided once,
     * before anything changes); otherwise the money stays recorded on the
     * payment, the subscription is left alone, and the site's admin is
     * emailed. Then the payment's other pages, and the subscription's other
     * crypto payments' pages, are closed once the request ends.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($payment_id, array $session)
    {
        $id = (string) $session['id'];
        self::set_meta($payment_id, self::META_PAID, (string) wp_json_encode(self::payment_summary($session)));
        $payment = self::payment($payment_id);
        if (! $payment) {
            throw new RuntimeException('The payment is gone.');
        }
        // The transaction first, without the status: Paid Member Subscriptions' work runs on the status alone.
        $transaction = self::transaction($id);
        if ((string) $payment->transaction_id !== $transaction) {
            self::$changing = true;
            try {
                $payment->update(['transaction_id' => $transaction]);
            } finally {
                self::$changing = false;
            }
            $payment = self::payment($payment_id);
            if (! $payment || (string) $payment->transaction_id !== $transaction) {
                throw new RuntimeException('The payment\'s transaction was not saved.');
            }
        }
        $again = self::meta($payment_id, self::META_AGAIN) === $id;
        $stopped = self::give($payment_id, $again);

        if ($stopped) {
            self::note($payment_id, __('An earlier request stopped while Paid Member Subscriptions recorded this payment (another plugin ended it). Nothing was done twice: check that the subscription is as it should be, and that the member\'s emails went out.', 'orboni-for-paid-member-subscriptions'));
            Orboni_PMS_Log::error(sprintf('Payment %d: recorded in a request that stopped inside Paid Member Subscriptions\' work; finished now.', (int) $payment_id));
            self::alert($payment_id, 'stopped', sprintf(
                /* translators: %d: payment number */
                __('Payment #%d was being recorded as paid in a request that stopped half way. It is finished now; check its subscription, and that its emails went out.', 'orboni-for-paid-member-subscriptions'),
                (int) $payment_id
            ));
        }
        $decision = self::decision($payment_id);
        if ($decision !== 'apply' && ! $again) {
            self::record_only_note($payment_id, $session, $decision);
        }
        self::settle($payment_id, self::PAID, $session);
        self::set_meta($payment_id, self::META_AGAIN, '');
        // Its other pages, and its subscription's other crypto payments' pages, that nobody may be paying closed.
        self::close_paid($payment_id);
        Orboni_PMS_Log::info(sprintf('Payment %d: paid by session %s (%s).', (int) $payment_id, $id, $decision));
    }

    /**
     * The payment Completed and its subscription given what it is for, as
     * Paid Member Subscriptions' own work does it, once. What it is to get is
     * decided the first time ({@see still_right()}) and kept, with the
     * subscription as it was before; a later call (after a request that
     * stopped half way) does only what is left. `$again`: a payment paid in
     * full again after its money left the chain, given back without Paid
     * Member Subscriptions' emails.
     *
     * @return bool whether an earlier request began this work and stopped inside it
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function give($payment_id, $again)
    {
        $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
        if (($kept['decision'] ?? '') === '') {
            $why = self::still_right($payment_id);
            $subscription = self::subscription($payment_id);
            $kept = [
                'decision' => $why === '' ? 'apply' : $why,
                'id' => $subscription ? (int) $subscription->id : 0,
                'before' => $subscription ? self::snapshot($subscription) : null,
            ];
            self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
            if (self::decision($payment_id) !== $kept['decision']) {
                throw new RuntimeException('What the payment gives was not saved.');
            }
        }
        $began = self::meta($payment_id, self::META_ACTIONS) === 'began';
        $stopped = false;
        if (self::status($payment_id) !== self::COMPLETED) {
            if (! $began) {
                self::set_meta($payment_id, self::META_ACTIONS, 'began');
                if (self::meta($payment_id, self::META_ACTIONS) !== 'began') {
                    throw new RuntimeException('The mark that the payment is being recorded was not saved.');
                }
            }
            // Completed before (paid again, on any of its pages, after its money left the chain): its discount code is
            // not counted twice. Money recorded and not applied: the member's PayPal subscriptions are not cancelled
            // for a plan change or a renewal that did not happen.
            self::change_status($payment_id, self::COMPLETED, $again || ! empty($kept['completed']), ($kept['decision'] ?? '') !== 'apply');
            if (self::status($payment_id) !== self::COMPLETED) {
                throw new RuntimeException('Paid Member Subscriptions did not mark the payment Completed.');
            }
            self::set_meta($payment_id, self::META_FAILED, '');
        } elseif ($began) {
            // Completed in an earlier request, which stopped in Paid Member Subscriptions' work for it.
            $stopped = true;
        }
        if (self::status($payment_id) === self::COMPLETED && empty($kept['completed'])) {
            // Completed, in this request or one that stopped: completed again later, its discount code is not counted twice.
            $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
            $kept['completed'] = 1;
            self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
        }

        if (($kept['decision'] ?? '') === 'apply') {
            $subscription = self::subscription($payment_id);
            if (! $subscription) {
                throw new RuntimeException('The subscription is gone.');
            }
            if (isset($kept['taken'])) {
                // Paid in full again after a reversal took it back: given back as it was.
                self::restore($payment_id, 'after');
            } elseif (! isset($kept['after'])) {
                if (self::same(self::snapshot($subscription), (array) ($kept['before'] ?? []))) {
                    self::give_subscription($payment_id, $subscription, $again);
                    $subscription = self::subscription($payment_id);
                } elseif ($began) {
                    // Given in the request that stopped: not again.
                    $stopped = true;
                } else {
                    self::access_changed($payment_id, $subscription);
                }
                $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
                $kept['after'] = $subscription ? self::snapshot($subscription) : null;
                self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
            }
        }
        self::set_meta($payment_id, self::META_ACTIONS, 'ended');

        return $stopped;
    }

    /**
     * The subscription given what the payment is for, as Paid Member
     * Subscriptions' PayPal Standard gives it when its payment completes (its
     * own `update()`, so its emails, roles and logs follow): a new one
     * active from now to its plan's end; a renewal extended from its end, or
     * from now when that has passed (`pms_get_renew_subscription_expiration_date()`);
     * a plan change moved to the new plan, from now to its end. Nothing that
     * renews by itself: its billing schedule is left empty.
     */
    private static function give_subscription($payment_id, PMS_Member_Subscription $subscription, $quiet)
    {
        $context = self::context($payment_id);
        $kind = (string) ($context['kind'] ?? 'new');
        $plan = pms_get_subscription_plan((int) ($context['plan'] ?? 0));
        if (! is_object($plan) || empty($plan->id)) {
            throw new RuntimeException('The subscription plan is gone.');
        }
        $data = [
            'status' => 'active',
            'payment_gateway' => Orboni_PMS_Settings::ID,
            'payment_profile_id' => '',
            'billing_duration' => '',
            'billing_duration_unit' => '',
            'billing_next_payment' => '',
        ];
        $old_plan = (int) $subscription->subscription_plan_id;
        if ($kind === 'renew') {
            $data['expiration_date'] = (string) pms_get_renew_subscription_expiration_date($subscription, $plan);
        } else {
            $data['expiration_date'] = (string) $plan->get_expiration_date();
            $data['start_date'] = gmdate('Y-m-d H:i:s');
            if ($kind === 'change') {
                $data['subscription_plan_id'] = (int) $plan->id;
            }
        }

        self::$changing = true;
        $stop = static function () {
            return true;
        };
        if ($quiet) {
            add_filter('pms_mail_stop_emails', $stop);
        }
        try {
            $subscription->update($data);
        } finally {
            if ($quiet) {
                remove_filter('pms_mail_stop_emails', $stop);
            }
            self::$changing = false;
        }
        $now = pms_get_member_subscription((int) $subscription->id);
        if (! is_object($now) || (string) $now->status !== 'active' || ($kind === 'change' && (int) $now->subscription_plan_id !== (int) $plan->id)) {
            throw new RuntimeException('Paid Member Subscriptions did not save the subscription.');
        }
        if (function_exists('pms_delete_member_subscription_meta')) {
            pms_delete_member_subscription_meta((int) $subscription->id, 'pms_retry_payment');
        }
        if ($quiet) {
            return;
        }
        $until = ['until' => $data['expiration_date']];
        if ($kind === 'renew') {
            pms_add_member_subscription_log((int) $subscription->id, 'subscription_renewed_manually', $until);
        } elseif ($kind === 'change') {
            $location = (string) ($context['location'] ?? '');
            $what = $location === 'upgrade_subscription' ? 'upgrade' : ($location === 'downgrade_subscription' ? 'downgrade' : 'change');
            pms_add_member_subscription_log((int) $subscription->id, 'subscription_'.$what.'_success', ['old_plan' => $old_plan, 'new_plan' => (int) $plan->id]);
        } else {
            pms_add_member_subscription_log((int) $subscription->id, 'subscription_activated', $until);
        }
    }

    /** The parts of a subscription a payment gives and a reversal puts back. @return array<string, mixed> */
    private static function snapshot(PMS_Member_Subscription $subscription)
    {
        return [
            'status' => (string) $subscription->status,
            'plan' => (int) $subscription->subscription_plan_id,
            'start' => self::date((string) $subscription->start_date),
            'expires' => self::date((string) $subscription->expiration_date),
        ];
    }

    /** The same status, plan and end. @param  array<string, mixed>  $a @param  array<string, mixed>  $b */
    private static function same(array $a, array $b)
    {
        return (string) ($a['status'] ?? '') === (string) ($b['status'] ?? '')
            && (int) ($a['plan'] ?? 0) === (int) ($b['plan'] ?? 0)
            && (string) ($a['expires'] ?? '') === (string) ($b['expires'] ?? '');
    }

    /**
     * The subscription already has what the payment gives: active on the
     * plan paid for, and, for a renewal, an end later than it had before.
     */
    private static function has_what_it_gives($payment_id, PMS_Member_Subscription $subscription)
    {
        $context = self::context($payment_id);
        $before = (array) (self::json_meta($payment_id, self::META_SUBSCRIPTION)['before'] ?? []);
        if ((string) $subscription->status !== 'active' || (int) $subscription->subscription_plan_id !== (int) ($context['plan'] ?? 0)) {
            return false;
        }

        return (string) ($context['kind'] ?? 'new') !== 'renew' || strtotime(self::date((string) $subscription->expiration_date)) > strtotime((string) ($before['expires'] ?? ''));
    }

    /** The subscription changed between the payment's checkout and its money: nothing given, said once. */
    private static function access_changed($payment_id, PMS_Member_Subscription $subscription)
    {
        $text = sprintf(
            /* translators: %d: subscription number */
            __('Subscription #%d changed since this payment was made, so it was left as it is. Check it, and change it by hand if it should follow this payment.', 'orboni-for-paid-member-subscriptions'),
            (int) $subscription->id
        );
        self::note($payment_id, $text);
        self::alert($payment_id, 'access_changed:'.self::meta($payment_id, self::META_STEP_AT), $text);
    }

    /**
     * Paid in full for a subscription that no longer waits for this payment:
     * the money is recorded on the payment (Completed), the subscription
     * left as it is; a note, and one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function record_only_note($payment_id, array $session, $why)
    {
        $subscription = (int) (self::json_meta($payment_id, self::META_SUBSCRIPTION)['id'] ?? 0);
        $texts = [
            'gone' => __('The subscription this payment was for was deleted before the money arrived.', 'orboni-for-paid-member-subscriptions'),
            'abandoned' => __('The subscription this payment was for was abandoned before the money arrived.', 'orboni-for-paid-member-subscriptions'),
            'elsewhere' => __('The subscription this payment was for was already given what the payment pays for (paid another way, or by another payment) before the money arrived.', 'orboni-for-paid-member-subscriptions'),
            'changed' => __('The subscription this payment was for changed (its plan, status or end) before the money arrived.', 'orboni-for-paid-member-subscriptions'),
        ];
        $text = ($texts[$why] ?? $texts['changed']).' '.sprintf(
            /* translators: 1: the amount received, with its currency, 2: subscription number */
            __('The payment of %1$s was recorded as Completed, and subscription #%2$d was left as it is: send the money back from your wallet, or change the subscription by hand.', 'orboni-for-paid-member-subscriptions'),
            self::money($session, 'amount_received'),
            $subscription
        );
        self::note($payment_id, $text);
        self::alert($payment_id, 'record:'.$why, $text);
        Orboni_PMS_Log::error(sprintf('Payment %d: paid, its subscription not given (%s).', (int) $payment_id, $why));
    }

    /**
     * The subscription put back as it was `before` the payment gave it (a
     * reversal) or `after` (paid in full again). Only while nothing else has
     * changed it since; otherwise a note and one email ask to check it.
     *
     * Back to before: a new subscription expired now (its access ends, and
     * the member pays again from their account); a renewal or a plan change
     * to its earlier plan and end with its earlier status while that end is
     * still ahead, expired otherwise.
     */
    private static function restore($payment_id, $to)
    {
        $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
        $subscription = self::subscription($payment_id);
        if (! $subscription || (int) ($kept['id'] ?? 0) !== (int) $subscription->id || ! isset($kept['before'], $kept['after']) || ($kept['decision'] ?? '') !== 'apply') {
            return;
        }
        $now = self::snapshot($subscription);
        if ($to === 'before') {
            if (isset($kept['taken'])) {
                return;
            }
            if (! self::same($now, (array) $kept['after'])) {
                self::access_changed($payment_id, $subscription);

                return;
            }
            $before = (array) $kept['before'];
            $kind = (string) (self::context($payment_id)['kind'] ?? 'new');
            $runs_on = $kind !== 'new' && in_array((string) ($before['status'] ?? ''), ['active', 'canceled'], true) && self::ahead((string) ($before['expires'] ?? ''));
            $data = $runs_on
                ? ['status' => (string) $before['status'], 'expiration_date' => (string) $before['expires']]
                : ['status' => 'expired', 'expiration_date' => $kind === 'new' ? gmdate('Y-m-d H:i:s') : (string) ($before['expires'] ?? '')];
            if ($kind === 'change') {
                $data['subscription_plan_id'] = (int) ($before['plan'] ?? 0);
                if ((string) ($before['start'] ?? '') !== '') {
                    $data['start_date'] = (string) $before['start'];
                }
            }
            self::$changing = true;
            try {
                $subscription->update($data);
            } finally {
                self::$changing = false;
            }
            $subscription = self::subscription($payment_id);
            $kept['taken'] = $subscription ? self::snapshot($subscription) : null;
            self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
            if (function_exists('pms_add_member_subscription_log') && $subscription) {
                pms_add_member_subscription_log((int) $subscription->id, 'admin_subscription_edit', ['field' => 'status', 'old' => (string) ($kept['after']['status'] ?? ''), 'new' => (string) $subscription->status, 'who' => 0]);
            }

            return;
        }

        if (! isset($kept['taken'])) {
            return;
        }
        if (! self::same($now, (array) $kept['taken'])) {
            self::access_changed($payment_id, $subscription);
            unset($kept['taken']);
            self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);

            return;
        }
        $after = (array) $kept['after'];
        $data = ['status' => (string) ($after['status'] ?? 'active'), 'expiration_date' => (string) ($after['expires'] ?? ''), 'subscription_plan_id' => (int) ($after['plan'] ?? 0)];
        if ((string) ($after['start'] ?? '') !== '') {
            $data['start_date'] = (string) $after['start'];
        }
        self::$changing = true;
        $stop = static function () {
            return true;
        };
        // Given back: Paid Member Subscriptions' emails for it went out when it was first paid.
        add_filter('pms_mail_stop_emails', $stop);
        try {
            $subscription->update($data);
        } finally {
            remove_filter('pms_mail_stop_emails', $stop);
            self::$changing = false;
        }
        unset($kept['taken']);
        self::set_list($payment_id, self::META_SUBSCRIPTION, $kept);
    }

    /** A subscription's end that is still ahead, or none (unlimited). */
    private static function ahead($expires)
    {
        // Paid Member Subscriptions keeps its dates in UTC (WordPress runs PHP in it).
        return $expires === '' || strtotime($expires) > time();
    }

    /** This request is Orboni's webhook: a paid payment's other pages are closed apart from it ({@see close_paid()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * A completed payment's other pages, and the pages of its subscription's
     * other crypto payments still waiting, that nobody may be paying
     * ({@see is_untouched()}), closed apart from the request that completed
     * it, under the subscription's lock: paid with crypto (all but the page
     * that paid it), or completed another way. Never a page with money on its
     * way, a coin chosen on it, or past its time: a payment that still
     * arrives on one of those is said ("paid as well"), with an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five seconds
     * for its answer, and counts the ones it does not get): the close is kept
     * on the payment ({@see META_CLOSE}) and done by a WP-Cron event of its
     * own a minute later ({@see CLOSE_HOOK}), or by the payment's next
     * read-back. Any other request closes them once its answer is sent
     * ({@see close_at_end()}).
     */
    private static function close_paid($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0 || self::closable($payment_id) === []) {
            return;
        }
        if (self::$answering) {
            if (self::keep_close($payment_id)) {
                self::queue_close($payment_id);
            }

            return;
        }
        if (! self::$closing) {
            self::$closing = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        self::$paid_closes[$payment_id] = true;
    }

    /**
     * The pages that may still be open: the payment's newest, but for the
     * one that paid it, and those of its subscription's other crypto
     * payments still waiting; not those closed in this request, nor those
     * last read back paid or run out (final at Orboni).
     *
     * @return list<array{0: int, 1: string}> payment and page
     */
    private static function closable($payment_id)
    {
        $paid_by = self::step($payment_id)[1];
        $payments = array_merge([(int) $payment_id], self::subscription_payments((int) (self::context($payment_id)['sub'] ?? 0), (int) $payment_id));
        $pages = [];
        foreach ($payments as $id) {
            $states = self::states($id);
            foreach (array_slice(self::sessions($id), -self::PAGES_READ) as $page) {
                $was = explode(':', (string) ($states[$page] ?? ''))[0];
                if ($page !== $paid_by && ! isset(self::$closed[$page]) && $was !== 'complete' && $was !== 'expired') {
                    $pages[] = [(int) $id, $page];
                }
            }
        }

        return $pages;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): the paid payments' other pages,
     * each under its subscription's lock. When another request holds one,
     * the close is kept on the payment and queued ({@see queue_close()}).
     */
    public static function close_at_end()
    {
        $todo = array_keys(self::$paid_closes);
        self::$paid_closes = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $payment_id) {
            $lock = self::lock_name($payment_id);
            if (! Orboni_PMS_Lock::take($lock)) {
                if (self::keep_close($payment_id)) {
                    self::queue_close($payment_id);
                    Orboni_PMS_Log::info(sprintf('Payment %d: busy, so its other pages are closed a minute on.', $payment_id));
                }

                continue;
            }
            $failed = [];
            $kept = false;
            try {
                $failed = self::close_what($payment_id);
            } catch (Throwable $e) {
                Orboni_PMS_Log::error(sprintf('Payment %d: its other pages were not closed: %s', $payment_id, $e->getMessage()));
                $failed = ['*'];
            }
            try {
                // A page Orboni could not be asked about, or would not close: kept for the payment's next read-back,
                // under the lock still held.
                $kept = $failed !== [] && self::keep_close($payment_id, $failed);
            } catch (Throwable $e) {
                Orboni_PMS_Log::error(sprintf('Payment %d: its other pages to close could not be kept: %s', (int) $payment_id, $e->getMessage()));
            } finally {
                Orboni_PMS_Lock::release($lock);
            }
            if ($kept) {
                self::check_again($payment_id);
            }
        }
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /**
     * The close kept on the payment, so the queued event or a read-back does
     * it; read back, and a refusal logged. With the pages a try could not
     * read or close, whose notes are then not written again. Kept as
     * "<when first kept> <token> <failed pages> <pages> <step reached at>".
     *
     * @param  list<string>  $failed
     * @return bool whether it was kept
     */
    private static function keep_close($payment_id, array $failed = [], $pages = null)
    {
        self::fresh($payment_id);
        $before = self::meta($payment_id, self::META_CLOSE);
        $round = self::meta($payment_id, self::META_STEP_AT);
        // The same completion as the close kept before (no step reached since): its pages, and when it was first kept.
        $same = $before !== '' && self::kept_round($before) === $round;
        if ($failed === []) {
            // A newer close keeps the pages an earlier try could not read or close, so their notes are not written again.
            $failed = self::failed_before($before);
        }
        if ($pages === null) {
            // The pages to close are those of when the payment completed: a payment of the subscription made later is
            // never closed by this close. Completed again since (paid in full again after a reversal), the pages of
            // now are added: those made while it waited again are closed too.
            $now = $same ? [] : array_map(static function ($page) {
                return $page[0].':'.$page[1];
            }, self::closable($payment_id));
            $pages = array_values(array_unique(array_merge($before !== '' ? self::kept_pages($before) : [], $now)));
        }
        $first = $same ? (int) explode(' ', $before)[0] : 0;
        $value = ($first > 0 ? $first : time()).' '.wp_generate_password(12, false).' '.($failed !== [] ? implode(',', $failed) : '-').' '.($pages !== [] ? implode(',', $pages) : '-')
            .' '.($round !== '' ? $round : '-');
        try {
            self::set_meta($payment_id, self::META_CLOSE, $value);
            self::fresh($payment_id);
            $kept = self::meta($payment_id, self::META_CLOSE) === $value;
        } catch (Throwable $e) {
            $kept = false;
        }
        if (! $kept) {
            Orboni_PMS_Log::error(sprintf('Payment %d: its other pages to close could not be kept, so they are left open until they run out.', (int) $payment_id));
        }

        return $kept;
    }

    /**
     * The event that closes what was kept, a minute on, once the request
     * that kept it has let the lock go. One still to run is enough: WP-Cron
     * takes an event off its list before it runs it, so one running now
     * (which may have read the payment before this close was kept) does not
     * count. Refused, the payment's next read-back does it.
     */
    private static function queue_close($payment_id)
    {
        $payment_id = (int) $payment_id;
        $refused = '';
        try {
            if (wp_next_scheduled(self::CLOSE_HOOK, [$payment_id]) === false) {
                $queued = wp_schedule_single_event(time() + self::CLOSE_DELAY, self::CLOSE_HOOK, [$payment_id], true);
                if ($queued !== true) {
                    $refused = is_wp_error($queued) ? $queued->get_error_message() : 'WP-Cron did not take it';
                }
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_PMS_Log::error(sprintf('Payment %d: the close of its other pages could not be queued, so the next read-back does it: %s', $payment_id, $refused));
            self::check_again($payment_id);
        }
    }

    /** WP-Cron's: the close a webhook's request (or a busy one) kept. */
    public static function close_queued($payment_id)
    {
        try {
            self::close_kept((int) $payment_id);
        } catch (Throwable $e) {
            Orboni_PMS_Log::error(sprintf('Payment %d: the close of its other pages failed: %s', (int) $payment_id, $e->getMessage()));
        }
    }

    /**
     * The close kept on the payment, done now under its subscription's lock;
     * the mark taken off once done, unless another request kept a new one
     * meanwhile. When another request holds the lock, or a page could not be
     * read or closed (Orboni not reached), the mark stays, with those pages,
     * and the payment's next read-back tries again.
     */
    private static function close_kept($payment_id)
    {
        self::fresh($payment_id);
        if (self::meta($payment_id, self::META_CLOSE) === '') {
            return;
        }
        $lock = self::lock_name($payment_id);
        if (! Orboni_PMS_Lock::take($lock)) {
            self::check_again($payment_id);

            return;
        }
        $failed = false;
        try {
            self::fresh($payment_id);
            $kept = self::meta($payment_id, self::META_CLOSE);
            if ($kept !== '') {
                $left = self::close_what($payment_id, self::failed_before($kept), self::kept_pages($kept));
                if ($left === []) {
                    // Only the mark read above: one another request kept meanwhile stays.
                    delete_metadata('payment', (int) $payment_id, self::META_CLOSE, $kept);
                } else {
                    self::fresh($payment_id);
                    if (self::meta($payment_id, self::META_CLOSE) === $kept) {
                        self::keep_close($payment_id, $left);
                    }
                    $failed = true;
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            Orboni_PMS_Log::error(sprintf('Payment %d: its other pages kept to close were not closed, so they stay kept: %s', (int) $payment_id, $e->getMessage()));
        } finally {
            Orboni_PMS_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($payment_id);
        }
    }

    /** The pages an earlier try of a kept close could not read or close ({@see keep_close()}). @return list<string> */
    private static function failed_before($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[2]) && $parts[2] !== '' && $parts[2] !== '-' ? explode(',', $parts[2]) : [];
    }

    /** The step's time ({@see META_STEP_AT}) when a close was kept ({@see keep_close()}): '' when there was none. */
    private static function kept_round($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[4]) && $parts[4] !== '-' ? $parts[4] : '';
    }

    /** The pages a kept close is for, "<payment>:<page>" each, as they were when it was kept ({@see keep_close()}). @return list<string> */
    private static function kept_pages($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[3]) && $parts[3] !== '' && $parts[3] !== '-' ? explode(',', $parts[3]) : [];
    }

    /**
     * Each page nobody may be paying of a completed payment and of its
     * subscription's other crypto payments still waiting, as Orboni shows it
     * now, closed. A payment that is not Completed (it waits for crypto
     * again: its money left the chain, or it was set back), or with a step
     * not done, closes nothing. Asked once each, with a short wait. A page
     * that could not be read or closed gets a note, once (`$said`: those an
     * earlier try noted), and is named in the answer, so a later read-back
     * tries it again; one whose mode's key is no longer saved is not.
     *
     * @param  list<string>  $said
     * @param  list<string>|null  $only  a kept close's pages ("<payment>:<page>"): those alone
     * @return list<string> the pages to try again
     */
    private static function close_what($payment_id, array $said = [], $only = null)
    {
        $failed = [];
        if (! self::ours($payment_id) || self::status($payment_id) !== self::COMPLETED || self::unfinished($payment_id)) {
            return $failed;
        }
        foreach (self::closable($payment_id) as [$owner, $id]) {
            if (is_array($only) && ! in_array($owner.':'.$id, $only, true)) {
                continue;
            }
            $why = $owner === (int) $payment_id ? __('This payment is complete', 'orboni-for-paid-member-subscriptions') : sprintf(
                /* translators: %d: payment number */
                __('Another payment of its subscription (#%d) is complete', 'orboni-for-paid-member-subscriptions'),
                (int) $payment_id
            );
            $key = Orboni_PMS_Settings::key_for_session($id);
            $api = new Orboni_PMS_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                if ($key !== '' && ! Orboni_PMS_Checkout::not_found($session)) {
                    $failed[] = $id;
                }
                if (! Orboni_PMS_Checkout::not_found($session) && ! in_array($id, $said, true)) {
                    Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be read to close it: %s', $owner, $id, $session->get_error_message()));
                    self::note($owner, sprintf(
                        $key !== ''
                            /* translators: 1: what happened, e.g. "This payment is complete", 2: Orboni checkout session id */
                            ? __('%1$s, but its Orboni payment page %2$s could not be read, so it was not closed yet: the next check tries again. Check it in the Orboni dashboard if it stays so.', 'orboni-for-paid-member-subscriptions')
                            /* translators: 1: what happened, e.g. "This payment is complete", 2: Orboni checkout session id */
                            : __('%1$s, but its Orboni payment page %2$s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-paid-member-subscriptions'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            if (! self::is_untouched($owner, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_PMS_Checkout::not_found($closed)) {
                    $failed[] = $id;
                    Orboni_PMS_Log::error(sprintf('Payment %d: session %s could not be closed: %s', $owner, $id, $closed->get_error_message()));
                    if (! in_array($id, $said, true)) {
                        self::note($owner, sprintf(
                            /* translators: 1: what happened, e.g. "This payment is complete", 2: Orboni checkout session id */
                            __('%1$s, but its Orboni payment page %2$s could not be closed yet: the next check tries again. Close it in the Orboni dashboard if it stays so, unless a payment is on its way on it.', 'orboni-for-paid-member-subscriptions'),
                            $why,
                            $id
                        ));
                    }
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                Orboni_PMS_Log::info(sprintf('Payment %d: complete, so session %s was closed.', (int) $payment_id, $id));
                self::note($owner, sprintf(
                    /* translators: 1: what happened, e.g. "This payment is complete", 2: Orboni checkout session id */
                    __('%1$s, so its Orboni payment page %2$s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-paid-member-subscriptions'),
                    $why,
                    $id
                ));
            }
        }

        return $failed;
    }

    /**
     * A payment's status changed through Paid Member Subscriptions' own
     * `update()`, so its work runs as for any payment; this plugin's own
     * change closes no page. `$quiet`: its discount code's use not counted
     * again (a payment completed again after a reversal). `$record_only`:
     * money recorded on a payment that gives its subscription nothing, so
     * the member's earlier PayPal subscriptions of the plan's group are not
     * cancelled for it (Paid Member Subscriptions 3.1.x cancels them when a
     * checkout's payment completes).
     */
    private static function change_status($payment_id, $status, $quiet = false, $record_only = false)
    {
        $payment = self::payment($payment_id);
        if (! $payment) {
            throw new RuntimeException('The payment is gone.');
        }
        $hooks = [];
        if ($quiet) {
            $hooks[] = self::DISCOUNT_USE;
        }
        if ($record_only) {
            $hooks[] = self::PAYPAL_CANCEL;
        }
        self::$changing = true;
        try {
            self::without($hooks, static function () use ($payment, $status) {
                $payment->update(['status' => $status]);
            });
        } finally {
            self::$changing = false;
        }
    }

    /**
     * What is left of taking a paid payment back: the payment Failed, and
     * its subscription put back as it was before the payment gave it, while
     * nothing else changed it since ({@see restore()}).
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when it is still not done
     */
    private static function take_back($payment_id, array $session)
    {
        if (self::status($payment_id) === self::COMPLETED) {
            self::set_meta($payment_id, self::META_FAILED, '1');
            self::change_status($payment_id, self::FAILED);
        }
        if (self::status($payment_id) === self::COMPLETED) {
            throw new RuntimeException('Paid Member Subscriptions did not take the reversed payment back.');
        }
        self::restore($payment_id, 'before');
        $kept = self::json_meta($payment_id, self::META_SUBSCRIPTION);
        $round = (string) $session['id'].':'.self::meta($payment_id, self::META_STEP_AT);
        if (isset($kept['taken'])) {
            $text = sprintf(
                /* translators: %d: payment number */
                __('The money that paid payment #%d left the chain (a reorganisation or a double spend), so the payment was marked Failed and its subscription put back as it was before it. It is given again by itself if the payment is paid in full again; otherwise settle it with the member.', 'orboni-for-paid-member-subscriptions'),
                (int) $payment_id
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'reversed:'.$round, $text);
        } elseif (self::decision($payment_id) !== 'apply') {
            self::alert($payment_id, 'reversed:'.$round, sprintf(
                /* translators: %d: payment number */
                __('The money that paid payment #%d left the chain (a reorganisation or a double spend), so the payment was marked Failed. Its subscription had not been changed by it.', 'orboni-for-paid-member-subscriptions'),
                (int) $payment_id
            ));
        }

        self::settle($payment_id, self::REVERSED_STEP, $session);
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($payment_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        if (self::meta($payment_id, self::META_STEP) !== $value) {
            self::set_meta($payment_id, self::META_STEP_AT, (string) microtime(true));
        }
        self::set_meta($payment_id, self::META_STEP, $value);
        if (self::meta($payment_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The payment\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($payment_id, $step, array $session)
    {
        self::reach($payment_id, $step, (string) $session['id']);
        self::set_state($payment_id, $session);
        self::schedule_at((int) $payment_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * A payment a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the payment got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when a step was not done
     */
    private static function follow($payment_id, array $session, $event, $step, $paid_by)
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($payment_id)[$id] ?? '') !== $state;
        $status = self::status($payment_id);

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)));

            if (! in_array($status, [self::PENDING, self::COMPLETED, self::FAILED], true) || ($step === self::REVERSED_STEP && ! self::waiting($payment_id))) {
                // Refunded, or failed or completed by someone else since its money left the chain: left so. Money that
                // came back, or left, is said, before anyone sends back what never came.
                if ($grant && $new) {
                    self::left_alone($payment_id, $session);
                    self::set_state($payment_id, $session);
                } elseif ($left && $new) {
                    $text = sprintf(
                        /* translators: 1: the amount still counted as received, with its currency, 2: the payment's status, e.g. "Refunded" */
                        __('Orboni reports that money which paid this payment left the chain (a reorganisation or a double spend); %1$s still counts as received. The payment, %2$s, was left as it is: check what was sent back or given for it.', 'orboni-for-paid-member-subscriptions'),
                        self::money($session, 'amount_received'),
                        self::status_label($status)
                    );
                    self::note($payment_id, $text);
                    self::alert($payment_id, 'reversed:'.$id.':'.$status, $text);
                    self::set_state($payment_id, $session);
                    Orboni_PMS_Log::error(sprintf('Payment %d: reversed on session %s, left as it is.', $payment_id, $id));
                }
            } elseif ($grant && ! self::covers($payment_id, $session)) {
                // Paid again, or a step left to do, on a payment that costs more now: left to the site.
                self::set_state($payment_id, $session);
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    // It was marked Failed when the money left: completed again, without Paid Member Subscriptions' emails.
                    self::set_meta($payment_id, self::META_AGAIN, $id);
                    self::note($payment_id, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the payment is completed again, and its subscription given back as the payment left it (Paid Member Subscriptions\' emails are not sent again).', 'orboni-for-paid-member-subscriptions'),
                        $id
                    ));
                    self::reach($payment_id, self::PAYING, $id);
                }
                self::grant($payment_id, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    self::note($payment_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this payment left the chain (a reorganisation or a double spend); %s still counts as received. The payment is marked Failed, and its subscription put back as it was, until the Orboni dashboard shows it paid again. The emails sent when it was paid are not undone.', 'orboni-for-paid-member-subscriptions'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_PMS_Log::error(sprintf('Payment %d: reversed on session %s.', $payment_id, $id));
                    self::reach($payment_id, self::REVERSING, $id);
                }
                self::take_back($payment_id, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this payment was completed: %s received in all. Orboni does not complete a payment twice; send the difference back from your wallet if the member asks.', 'orboni-for-paid-member-subscriptions'),
                    self::money($session, 'amount_received')
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'extra:'.$id.':'.self::money($session, 'amount_received'), $text);
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && self::waiting($payment_id)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($payment_id, $session)) {
                    self::set_state($payment_id, $session);
                }

                return;
            }
            if ($step === self::REVERSED_STEP) {
                // Its first payment is gone, and it was completed another way or refunded since: not "paid as well".
                self::left_alone($payment_id, $session);
                self::set_state($payment_id, $session);

                return;
            }

            // Another of the payment's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This payment was already completed, and another payment page (%1$s) was paid as well: %2$s. Send it back to the member from your wallet.', 'orboni-for-paid-member-subscriptions'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'twice:'.$id, $text);
            self::set_state($payment_id, $session);
            Orboni_PMS_Log::error(sprintf('Payment %d: paid twice, again by session %s.', $payment_id, $id));
        } elseif ($new && $step === self::REVERSED_STEP && self::waiting($payment_id)) {
            // Taken back, and waiting for its money again: its other pages count as a waiting payment's (money on its
            // way, held or part paid said, money gone said).
            self::note_unpaid($payment_id, $session);
            self::set_state($payment_id, $session);
        } elseif ($new) {
            self::money_elsewhere($payment_id, $session);
        }
    }

    /**
     * Money on its way, held for review, or part of a payment, on another
     * page of a payment that no longer waits for it (a page paid it, or it
     * was completed another way or refunded since): a note, once a page and
     * kind, and one email when something is to be done (held money, part of
     * it to send back); money on its way gets a note only, and is emailed
     * once it lands ("paid as well") or leaves the chain ({@see vanished()}).
     * The page's state is kept, so money that later leaves the chain there is
     * seen.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_elsewhere($payment_id, array $session)
    {
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            if (self::vanished($payment_id, $session, __('This payment no longer waits for it: nothing is to be sent back for it.', 'orboni-for-paid-member-subscriptions'))) {
                self::set_state($payment_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        // Part paid on the page while open, then when it closed, is said once: it is money to send back either way.
        $kind = static function ($payment) {
            return $payment === 'partially_paid' ? 'back' : $payment;
        };
        $was = (string) (explode(':', (string) (self::states($payment_id)[$id] ?? ''), 2)[1] ?? '');
        $now = $kind($payment);
        if ($kind($was) !== $now) {
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('A payment is on its way to Orboni payment page %s of this payment, which no longer waits for it. It is not counted for this payment: once it is final, a note here says so.', 'orboni-for-paid-member-subscriptions'),
                    $id
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this payment, which no longer waits for it: %2$s, held for your review in the Orboni dashboard. Decide there, and send it back to the member from your wallet if they paid twice.', 'orboni-for-paid-member-subscriptions'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount the page asked, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this payment, which no longer waits for it: %2$s of %3$s. It is not counted for this payment: send it back to the member from your wallet.', 'orboni-for-paid-member-subscriptions'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($payment_id, $text);
            Orboni_PMS_Log::error(sprintf('Payment %d: money %s on session %s of a payment that no longer waits for it.', (int) $payment_id, $payment, $id));
            if ($now !== 'processing') {
                self::alert($payment_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($payment_id, $session);
    }

    /**
     * What the payment keeps of what was paid: the coin, its amount and
     * network, and whether it came late.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function payment_summary(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'orboni_session' => (string) $session['id'],
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'network' => isset($payment['chain']) ? self::chain($payment) : null,
            'received' => self::money($session, 'amount_received'),
            'paid_late' => ! empty($session['paid_late']) ? true : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    public static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-paid-member-subscriptions') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-paid-member-subscriptions') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-paid-member-subscriptions'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-paid-member-subscriptions'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    public static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    public static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_PMS_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
