<?php

/**
 * Plugin Name:       Orboni for Paid Member Subscriptions
 * Plugin URI:        https://orboni.com/docs/paid-member-subscriptions
 * Description:       Take membership payments in crypto — USDT, USDC, BTC, ETH and more — paid straight to your own wallets. A payment gateway for Paid Member Subscriptions' sign-up, renewal and plan change forms; Orboni never holds your money.
 * Version:           1.0.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  paid-member-subscriptions
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-paid-member-subscriptions
 */
defined('ABSPATH') || exit;

define('ORBONI_PMS_VERSION', '1.0.1');
define('ORBONI_PMS_FILE', __FILE__);
define('ORBONI_PMS_DIR', plugin_dir_path(__FILE__));

/** The Paid Member Subscriptions this is written against (plugins/paid-member-subscriptions/README.md, "Why 3.1.0"). */
define('ORBONI_PMS_MIN_HOST', '3.1.0');

/** The plugin's classes, loaded when first named. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_PMS_') !== 0) {
        return;
    }
    $file = ORBONI_PMS_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

/** Paid Member Subscriptions, recent enough, with what the plugin calls. */
function orboni_pms_supported()
{
    static $supported = null;
    if ($supported === null) {
        $supported = defined('PMS_VERSION') && version_compare(PMS_VERSION, ORBONI_PMS_MIN_HOST, '>=')
            && class_exists('PMS_Payment_Gateway') && class_exists('PMS_Form_Handler') && class_exists('PMS_Payment') && class_exists('PMS_Member_Subscription')
            && function_exists('pms_get_payment') && function_exists('pms_get_member_subscription') && function_exists('pms_get_subscription_plan')
            && function_exists('pms_get_active_payment_gateways') && function_exists('pms_is_payment_test_mode') && function_exists('pms_get_active_currency')
            && function_exists('pms_add_member_subscription_log') && function_exists('pms_get_renew_subscription_expiration_date') && function_exists('pms_errors');
    }

    return $supported;
}

// Among Paid Member Subscriptions' gateways as soon as it lists them: it does so on `init`, and its
// settings screen, its forms and its webhook catcher each ask again.
add_filter('pms_payment_gateways', static function ($gateways) {
    return orboni_pms_supported() ? Orboni_PMS_Plugin::gateways($gateways) : $gateways;
});

// Paid Member Subscriptions is loaded by now (it starts when its file is read).
add_action('plugins_loaded', 'orboni_pms_init', 20);

/** Hooks in once Paid Member Subscriptions, recent enough, is there. */
function orboni_pms_init()
{
    if (! orboni_pms_supported()) {
        add_action('admin_notices', 'orboni_pms_missing_notice');

        return;
    }

    Orboni_PMS_Plugin::register();
}

/** Whether the Plugins screen is open, to whoever can activate plugins: the only place this plugin's notices show. */
function orboni_pms_on_plugins_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen && $screen->id === 'plugins' && current_user_can('activate_plugins');
}

/** Shown on the Plugins screen only, while Paid Member Subscriptions is missing or older than it needs. */
function orboni_pms_missing_notice()
{
    if (! orboni_pms_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least Paid Member Subscriptions version, e.g. 3.1.0 */
        __('Orboni for Paid Member Subscriptions needs Paid Member Subscriptions %s or later, active.', 'orboni-for-paid-member-subscriptions'),
        ORBONI_PMS_MIN_HOST
    )).'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('admin.php?page=pms-settings-page&tab=payments&nav_sub_tab=payments_gateways')).'">'.esc_html__('Settings', 'orboni-for-paid-member-subscriptions').'</a>');

    return $links;
});

register_activation_hook(__FILE__, static function () {
    // The keys and signing secrets live in an option of their own, read only when needed.
    if (get_option('orboni_pms_settings', null) === null) {
        add_option('orboni_pms_settings', [], '', false);
    }
});
