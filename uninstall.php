<?php

// Deleted from the Plugins screen: the settings go (the keys with them).
// Donations keep their notes and Orboni's session ids, which are the charity's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

$orboni_givewp_settings = get_option('give_settings');
if (is_array($orboni_givewp_settings)) {
    foreach (['orboni_live_secret_key', 'orboni_live_webhook_secret', 'orboni_test_secret_key', 'orboni_test_webhook_secret', 'orboni_debug'] as $orboni_givewp_key) {
        unset($orboni_givewp_settings[$orboni_givewp_key]);
    }
    // The option-based forms' list and the visual builder's.
    foreach (['gateways', 'gateways_v3', 'gateways_label', 'gateways_label_v3'] as $orboni_givewp_list) {
        if (isset($orboni_givewp_settings[$orboni_givewp_list]) && is_array($orboni_givewp_settings[$orboni_givewp_list])) {
            unset($orboni_givewp_settings[$orboni_givewp_list]['orboni']);
        }
    }
    // The forms' default gateway, if it was this one.
    foreach (['default_gateway', 'default_gateway_v3'] as $orboni_givewp_default) {
        if (($orboni_givewp_settings[$orboni_givewp_default] ?? '') === 'orboni') {
            unset($orboni_givewp_settings[$orboni_givewp_default]);
        }
    }
    update_option('give_settings', $orboni_givewp_settings);
}

if (function_exists('as_unschedule_all_actions')) {
    // By the hook alone: with a group, empty arguments would match only checks that have none.
    as_unschedule_all_actions('orboni_givewp_check_donation');
}
wp_unschedule_hook('orboni_givewp_check_donation');

// The locks an interrupted request left. The donations keep their meta. This site's only: on a multisite network, each site has its own.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_givewp_lock_').'%'));
