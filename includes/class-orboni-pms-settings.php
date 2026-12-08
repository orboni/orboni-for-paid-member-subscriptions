<?php

defined('ABSPATH') || exit;

/**
 * The gateway's settings, saved by Paid Member Subscriptions' own settings
 * screen (Paid Member Subscriptions → Settings → Payments → Gateways) with
 * its form and nonce, and kept in the plugin's own option, which the screen's
 * settings group saves beside Paid Member Subscriptions' own. The switch
 * that offers crypto on the forms is Paid Member Subscriptions' own (Active
 * Payment Gateways → Crypto (Orboni)).
 *
 * A live key and a test key, as Paid Member Subscriptions' own gateways have
 * a sandbox: its Test Mode (Payments → General) decides which one a new
 * payment is made with, the payment keeps that mode, and a session's own id
 * decides which key reads it back. Each mode has its own webhook endpoint in
 * Orboni, so its own signing secret.
 */
class Orboni_PMS_Settings
{
    /** The gateway's id in Paid Member Subscriptions: a payment's `payment_gateway`. */
    public const ID = 'orboni';

    /** The plugin's own option: the keys, the signing secrets and the debug log. */
    public const OPTION = 'orboni_pms_settings';

    /** Paid Member Subscriptions' settings group of its Payments tab, which saves this option too. */
    public const GROUP = 'pms_payments_settings';

    public const SECRET_KEY = [
        'live' => '/^sk_live_[A-Za-z0-9]+$/',
        'test' => '/^sk_test_[A-Za-z0-9]+$/',
    ];

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    /** The keys and secrets, each a field of its own. */
    public const SECRETS = ['live_secret_key', 'live_webhook_secret', 'test_secret_key', 'test_webhook_secret'];

    public const DEBUG = 'debug';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here for a payment in dollars, by Orboni in any other currency. */
    public const MIN_CENTS = 100;

    /** What the settings screen is given in place of a saved key or secret: they never go back to the browser. */
    public const MASK = 'ORBONI_SAVED_KEY';

    /** @var array<string, string>|null the option, read once a request (written through {@see save()}) */
    private static $values = null;

    /** @return array<string, string> the option as saved */
    public static function all()
    {
        if (self::$values === null) {
            $saved = get_option(self::OPTION, []);
            self::$values = [];
            foreach (is_array($saved) ? $saved : [] as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    self::$values[$name] = (string) $value;
                }
            }
        }

        return self::$values;
    }

    /** One of the gateway's settings as saved, on one line. */
    public static function saved($name)
    {
        return trim((string) (self::all()[$name] ?? ''), " \t\n\r\0\x0B");
    }

    /** The option is read again on its next use (it was just saved). */
    public static function forget()
    {
        self::$values = null;
    }

    /** "test" while Paid Member Subscriptions' Test Mode is on, "live" otherwise. */
    public static function mode()
    {
        return pms_is_payment_test_mode() ? 'test' : 'live';
    }

    /** The secret key of a mode, the current one by default; '' while it is missing or not one. */
    public static function secret_key($mode = null)
    {
        $mode = $mode === 'test' || $mode === 'live' ? $mode : self::mode();
        $key = self::saved($mode.'_secret_key');

        return preg_match(self::SECRET_KEY[$mode], $key) === 1 ? $key : '';
    }

    /** The key that can read a session: a cs_test_ session needs the test key, a cs_live_ one the live key. */
    public static function key_for_session($session_id)
    {
        return self::secret_key(strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live');
    }

    /** The signing secret of a mode; '' while it is missing or not one. */
    public static function webhook_secret($mode)
    {
        $secret = self::saved($mode.'_webhook_secret');

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    /** @return list<string> the signing secrets saved, live first */
    public static function webhook_secrets()
    {
        return array_values(array_filter([self::webhook_secret('live'), self::webhook_secret('test')]));
    }

    /** The "Debug Log" box. */
    public static function debug()
    {
        return self::saved(self::DEBUG) === 'yes';
    }

    /** Paid Member Subscriptions' Currency (Settings → Payments → General): what its prices, and so its payments, are in. */
    public static function currency()
    {
        $currency = strtoupper(trim((string) pms_get_active_currency(), " \t\n\r\0\x0B"));

        return $currency !== '' ? $currency : 'USD';
    }

    /** Switched on under Settings → Payments → Gateways → Active Payment Gateways. */
    public static function enabled()
    {
        return in_array(self::ID, (array) pms_get_active_payment_gateways(), true);
    }

    /** A well-formed key for the current mode, and a currency Orboni takes: crypto can be offered. */
    public static function is_ready()
    {
        return self::secret_key() !== '' && self::supports_currency(self::currency());
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /** An amount (a decimal, as Paid Member Subscriptions keeps one) in the currency's smallest unit, as Orboni takes it: 4500 for 45.00 EUR, 1500 for 1500 JPY. */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' payment 42 never meet.
     * The address as saved, not as filtered (a translation plugin gives
     * each language its own home address).
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /** Paid Member Subscriptions → Settings → Payments → Gateways. */
    public static function settings_url()
    {
        return admin_url('admin.php?page=pms-settings-page&tab=payments&nav_sub_tab=payments_gateways');
    }

    /** The Orboni dashboard, for a link in the admin. */
    public static function dashboard_url()
    {
        return untrailingslashit((string) apply_filters('orboni_paid_member_subscriptions_api_url', 'https://orboni.com')).'/dashboard';
    }
}
