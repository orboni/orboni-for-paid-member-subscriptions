<?php

defined('ABSPATH') || exit;

/**
 * The gateway in Paid Member Subscriptions' admin: its settings on the
 * Payments tab (Paid Member Subscriptions → Settings → Payments → Gateways),
 * drawn under Paid Member Subscriptions' own gateways and saved by its own
 * form and nonce, the plugin's notes in a payment's logs, and the crypto
 * payment on a payment's screen. What keeps crypto off the forms is said in
 * the settings themselves (WordPress.org's directory allows a plugin's
 * notices on the Plugins screen only).
 */
class Orboni_PMS_Admin
{
    public static function register()
    {
        add_action('admin_init', [self::class, 'register_setting']);
        add_action('pms-settings-page_payment_gateways_content', [self::class, 'settings'], 30, 1);
        add_action('pms_payment_edit_form_field', [self::class, 'payment_details'], 30, 2);
        add_filter('pms_payment_logs_system_error_messages', [self::class, 'log_message'], 20, 2);
    }

    /** The plugin's option in the settings group of Paid Member Subscriptions' Payments tab: its form and nonce save it. */
    public static function register_setting()
    {
        register_setting(Orboni_PMS_Settings::GROUP, Orboni_PMS_Settings::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'show_in_rest' => false,
            'default' => [],
        ]);
    }

    /**
     * The gateway's settings, under Paid Member Subscriptions' own gateways:
     * what keeps crypto off the forms, a live and a test key and signing
     * secret, the webhook address, the debug log. Keys and secrets are never
     * sent back to the browser: a saved one is shown as a mask.
     *
     * @param  mixed  $options
     */
    public static function settings($options = [])
    {
        $secret = static function ($field, $title, $placeholder, $help) {
            $saved = Orboni_PMS_Settings::saved($field) !== '';
            $id = 'orboni-pms-'.str_replace('_', '-', $field);
            echo '<div class="cozmoslabs-form-field-wrapper">';
            echo '<label class="cozmoslabs-form-field-label" for="'.esc_attr($id).'">'.esc_html($title).'</label>';
            printf(
                '<input type="password" id="%1$s" name="%2$s" value="%3$s" class="widefat" placeholder="%4$s" autocomplete="off" spellcheck="false" />',
                esc_attr($id),
                esc_attr(Orboni_PMS_Settings::OPTION.'['.$field.']'),
                esc_attr($saved ? Orboni_PMS_Settings::MASK : ''),
                esc_attr($placeholder)
            );
            echo '<p class="cozmoslabs-description cozmoslabs-description-align-right">'.esc_html($help);
            if ($saved) {
                echo ' <span class="orboni-pms-saved">'.esc_html__('Saved. Paste a new one to replace it, or empty the field to remove it.', 'orboni-for-paid-member-subscriptions').'</span>';
            }
            echo '</p></div>';
        };

        echo '<div class="cozmoslabs-form-subsection-wrapper orboni-pms-settings" id="cozmoslabs-subsection-orboni-configs">';
        echo '<h4 class="cozmoslabs-subsection-title">'.esc_html__('Crypto (Orboni)', 'orboni-for-paid-member-subscriptions').'</h4>';
        echo '<p class="cozmoslabs-description">'.esc_html__('Members choose USDT, USDC, BTC, ETH or another coin on Orboni\'s payment page and pay straight to the wallets set in your Orboni dashboard. One-time payments: a subscription paid with crypto does not renew by itself, and the member renews it from their account.', 'orboni-for-paid-member-subscriptions').'</p>';
        echo self::status_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
        $secret('live_secret_key', __('Live Secret Key', 'orboni-for-paid-member-subscriptions'), 'sk_live_…', __('In the Orboni dashboard, Developers → API keys (sk_live_…). Used while Test Mode is off.', 'orboni-for-paid-member-subscriptions'));
        $secret('live_webhook_secret', __('Live Webhook Signing Secret', 'orboni-for-paid-member-subscriptions'), 'whsec_…', __('In the Orboni dashboard, Developers → Webhooks: add an endpoint at the webhook URL below, then paste its signing secret (whsec_…) here.', 'orboni-for-paid-member-subscriptions'));
        $secret('test_secret_key', __('Test Secret Key', 'orboni-for-paid-member-subscriptions'), 'sk_test_…', __('A test key (sk_test_…), used while Test Mode is on: no real money is taken, and the payment page can simulate a payment.', 'orboni-for-paid-member-subscriptions'));
        $secret('test_webhook_secret', __('Test Webhook Signing Secret', 'orboni-for-paid-member-subscriptions'), 'whsec_…', __('The signing secret of a test-mode endpoint at the same address.', 'orboni-for-paid-member-subscriptions'));
        echo '<div class="cozmoslabs-form-field-wrapper"><label class="cozmoslabs-form-field-label" for="orboni-pms-webhook-url">'.esc_html__('Webhook URL', 'orboni-for-paid-member-subscriptions').'</label>';
        echo '<input id="orboni-pms-webhook-url" type="text" class="widefat orboni-pms-webhook-url" value="'.esc_attr(Orboni_PMS_Webhook::url()).'" readonly />';
        echo '<p class="cozmoslabs-description cozmoslabs-description-align-right">'.esc_html__('Payments are completed without a webhook too, when the member comes back from the payment page or at the next scheduled check, which can be hours later; with it, at once.', 'orboni-for-paid-member-subscriptions').'</p></div>';
        $debug = Orboni_PMS_Settings::OPTION.'['.Orboni_PMS_Settings::DEBUG.']';
        echo '<div class="cozmoslabs-form-field-wrapper cozmoslabs-toggle-switch"><label class="cozmoslabs-form-field-label" for="orboni-pms-debug">'.esc_html__('Debug Log', 'orboni-for-paid-member-subscriptions').'</label>';
        echo '<div class="cozmoslabs-toggle-container"><input type="checkbox" value="yes" id="orboni-pms-debug" name="'.esc_attr($debug).'"'.checked(Orboni_PMS_Settings::debug(), true, false).' /><label class="cozmoslabs-toggle-track" for="orboni-pms-debug"></label></div>';
        echo '<div class="cozmoslabs-toggle-description"><label for="orboni-pms-debug" class="cozmoslabs-description">'.esc_html__('Write requests and webhooks to the site\'s PHP error log. Errors are written either way; keys never.', 'orboni-for-paid-member-subscriptions').'</label></div></div>';
        echo '</div>';
    }

    /**
     * What is saved for the gateway's settings when Paid Member
     * Subscriptions' Payments tab is saved (options.php checked its nonce
     * first): for a key or a secret, the one saved when the form posts back
     * its mask, nothing when the field is emptied, the new one when it has
     * the right shape. One of the wrong shape is not saved (the saved one
     * stays), and the settings screen says why. Any other save of the option
     * is left as it is.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public static function sanitize($value)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php checked the settings form's nonce before saving.
        $form = isset($_POST['option_page']) && is_string($_POST['option_page']) && sanitize_key(wp_unslash($_POST['option_page'])) === Orboni_PMS_Settings::GROUP;
        if (! $form) {
            return $value;
        }
        $old = get_option(Orboni_PMS_Settings::OPTION, []);
        $old = is_array($old) ? $old : [];
        if (! is_array($value)) {
            // The form did not carry the gateway's fields: what was saved stays.
            return $old;
        }
        $clean = [];
        $messages = [
            'live_secret_key' => __('The live secret key was not saved: it starts with sk_live_ (a test key, or a publishable key, pk_…, will not work here). The key saved before was kept.', 'orboni-for-paid-member-subscriptions'),
            'test_secret_key' => __('The test secret key was not saved: it starts with sk_test_ (a live key, or a publishable key, pk_…, will not work here). The key saved before was kept.', 'orboni-for-paid-member-subscriptions'),
            'live_webhook_secret' => __('The live webhook signing secret was not saved: it starts with whsec_. The one saved before was kept.', 'orboni-for-paid-member-subscriptions'),
            'test_webhook_secret' => __('The test webhook signing secret was not saved: it starts with whsec_. The one saved before was kept.', 'orboni-for-paid-member-subscriptions'),
        ];
        foreach (Orboni_PMS_Settings::SECRETS as $field) {
            $previous = isset($old[$field]) && is_scalar($old[$field]) ? (string) $old[$field] : '';
            $posted = isset($value[$field]) && is_scalar($value[$field]) ? trim(sanitize_text_field((string) $value[$field]), " \t\n\r\0\x0B") : '';
            $mode = strpos($field, 'test_') === 0 ? 'test' : 'live';
            $key = substr($field, -11) === '_secret_key';
            if ($posted === Orboni_PMS_Settings::MASK) {
                $posted = $previous;
            } elseif ($posted !== '' && preg_match($key ? Orboni_PMS_Settings::SECRET_KEY[$mode] : Orboni_PMS_Settings::WEBHOOK_SECRET, $posted) !== 1) {
                add_settings_error(Orboni_PMS_Settings::OPTION, 'orboni_pms_'.$field, $messages[$field]);
                $posted = $previous;
            }
            if ($posted !== '') {
                $clean[$field] = $posted;
            }
        }
        if (isset($value[Orboni_PMS_Settings::DEBUG]) && $value[Orboni_PMS_Settings::DEBUG] === 'yes') {
            $clean[Orboni_PMS_Settings::DEBUG] = 'yes';
        }
        Orboni_PMS_Settings::forget();

        return $clean;
    }

    /** What keeps crypto off the forms, and Test Mode: lines at the top of the gateway's settings. */
    public static function status_html()
    {
        $lines = [];
        $mode = Orboni_PMS_Settings::mode();
        if (! Orboni_PMS_Settings::enabled()) {
            $lines[] = ['warning', __('Crypto (Orboni) is not switched on under Active Payment Gateways above: it is not offered on your forms until it is.', 'orboni-for-paid-member-subscriptions')];
        }
        $currency = Orboni_PMS_Settings::currency();
        if (! Orboni_PMS_Settings::supports_currency($currency)) {
            $lines[] = ['warning', sprintf(
                /* translators: 1: the site's currency code, e.g. NGN, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take payments in %1$s, this site\'s currency (Payments → General → Currency): crypto is not offered on your forms while it is. It takes %2$s.', 'orboni-for-paid-member-subscriptions'),
                $currency,
                implode(', ', array_keys(Orboni_PMS_Settings::CURRENCIES))
            )];
        }
        if (Orboni_PMS_Settings::secret_key($mode) === '') {
            $lines[] = ['warning', $mode === 'test'
                ? __('Test Mode is on and no test secret key is saved: crypto is not offered on your forms until one is.', 'orboni-for-paid-member-subscriptions')
                : __('No live secret key is saved: crypto is not offered on your forms until one is.', 'orboni-for-paid-member-subscriptions')];
        }
        $settings = get_option('pms_payments_settings', []);
        if (is_array($settings) && (string) ($settings['recurring'] ?? '') === '2') {
            $lines[] = ['warning', __('Renewal is set to "Always renew automatically" (Payments → General): a crypto payment cannot renew a subscription by itself, so crypto is hidden for every plan that renews. Plans set to never renew can still be paid with crypto.', 'orboni-for-paid-member-subscriptions')];
        }
        if (Orboni_PMS_Settings::webhook_secrets() === []) {
            $lines[] = ['info', __('No webhook signing secret is saved: payments are completed when the member comes back from the payment page, or at the next scheduled check, which can be hours later.', 'orboni-for-paid-member-subscriptions')];
        }
        if ($mode === 'test') {
            $lines[] = ['info', __('Test Mode is on: payments use the test key and take no real money. Open the payment page while signed in to your Orboni dashboard to simulate a payment.', 'orboni-for-paid-member-subscriptions')];
        }

        $html = '';
        foreach ($lines as [$type, $text]) {
            $html .= '<p class="cozmoslabs-description orboni-pms-line orboni-pms-line-'.esc_attr($type).'"><strong>'.esc_html($text).'</strong></p>';
        }

        return $html;
    }

    /**
     * On a payment's screen (Paid Member Subscriptions → Payments → the
     * payment): what the crypto payment was, its pages, its mode, and the
     * Orboni dashboard. What happened to it is in its Payment Logs below.
     *
     * @param  mixed  $payment
     */
    public static function payment_details($payment, $member = null)
    {
        $payment_id = is_object($payment) ? (int) ($payment->id ?? 0) : 0;
        if ($payment_id <= 0 || Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_TOKEN) === '') {
            return;
        }
        $summary = json_decode(Orboni_PMS_Payments::meta($payment_id, Orboni_PMS_Payments::META_PAID), true);
        $paid = is_array($summary) && isset($summary['amount'], $summary['coin'])
            ? sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency */
                __('%1$s %2$s on %3$s (%4$s)', 'orboni-for-paid-member-subscriptions'),
                (string) $summary['amount'],
                (string) $summary['coin'],
                (string) ($summary['network'] ?? ''),
                (string) ($summary['received'] ?? '')
            )
            : __('Not paid yet', 'orboni-for-paid-member-subscriptions');
        $states = Orboni_PMS_Payments::states($payment_id);
        $pages = [];
        foreach (Orboni_PMS_Payments::sessions($payment_id) as $id) {
            $pages[] = $id.' ('.(isset($states[$id]) ? str_replace(':', ', ', (string) $states[$id]) : __('not read yet', 'orboni-for-paid-member-subscriptions')).')';
        }
        echo '<div class="cozmoslabs-form-field-wrapper orboni-pms-details"><label class="cozmoslabs-form-field-label">'.esc_html__('Crypto Payment (Orboni)', 'orboni-for-paid-member-subscriptions').'</label>';
        echo '<p class="cozmoslabs-description">'.esc_html($paid)
            .' · '.esc_html(Orboni_PMS_Payments::mode($payment_id) === 'test' ? __('test mode', 'orboni-for-paid-member-subscriptions') : __('live mode', 'orboni-for-paid-member-subscriptions'))
            .' · <a href="'.esc_url(Orboni_PMS_Settings::dashboard_url()).'" target="_blank" rel="noopener noreferrer">'.esc_html__('View in Orboni', 'orboni-for-paid-member-subscriptions').'</a></p>';
        if ($pages !== []) {
            echo '<p class="cozmoslabs-description">'.esc_html(sprintf(
                /* translators: %s: the payment's Orboni pages and their states, comma-separated */
                __('Payment pages: %s', 'orboni-for-paid-member-subscriptions'),
                implode('; ', $pages)
            )).'</p>';
        }
        echo '<p class="cozmoslabs-description">'.esc_html__('What happened to it is in its Payment Logs below.', 'orboni-for-paid-member-subscriptions').'</p>';
        // The payment's step as this screen shows it, and when it was reached ("<payment>|<step>|<when>"): a save of a
        // screen opened before the payment was recorded, or before its latest reversal, is told apart.
        echo '<input type="hidden" name="'.esc_attr(Orboni_PMS_Payments::SHOWN_FIELD).'" value="'.esc_attr(Orboni_PMS_Payments::shown_value($payment_id)).'" /></div>';
    }

    /**
     * The plugin's notes in a payment's logs, as Paid Member Subscriptions'
     * Payment Logs show its own.
     *
     * @param  mixed  $message
     * @param  mixed  $log
     * @return mixed
     */
    public static function log_message($message, $log)
    {
        if (! is_array($log) || ($log['type'] ?? '') !== Orboni_PMS_Payments::LOG_TYPE) {
            return $message;
        }
        $note = is_array($log['data'] ?? null) ? (string) ($log['data']['note'] ?? '') : '';

        return esc_html__('Crypto (Orboni):', 'orboni-for-paid-member-subscriptions').' '.esc_html($note);
    }
}
