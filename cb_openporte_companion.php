<?php
/**
 * Plugin Name:       Code Blauw OpenPorte Companion
 * Plugin URI:        https://code-blauw.nl
 * Description:       Auto-injects OpenPorte on Gravity Forms, enables GF/CF7 integrations by default, and logs verification stats in WP admin.
 * Version:           1.5.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Code Blauw
 * License:           GPL-2.0-or-later
 * Text Domain:       cb_openporte_companion
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('CB_OPENPORTE_COMPANION_VERSION', '1.5.0');
define('CB_OPENPORTE_COMPANION_FILE', __FILE__);
define('CB_OPENPORTE_COMPANION_PATH', plugin_dir_path(__FILE__));

register_activation_hook(__FILE__, 'cb_openporte_companion_activate');

function cb_openporte_companion_activate(): void
{
    update_option('openporte_integration_gravityforms', '1');
    update_option('openporte_integration_contact_form_7', '1');
}

require_once CB_OPENPORTE_COMPANION_PATH . 'includes/i18n.php';

add_action('init', 'cb_openporte_companion_load_textdomain');
add_filter('plugin_locale', 'cb_openporte_companion_plugin_locale', 10, 2);

add_action('plugins_loaded', 'cb_openporte_companion_bootstrap', 15);

function cb_openporte_companion_bootstrap(): void
{
    if (! class_exists('OpenPortePlugin')) {
        add_action('admin_notices', 'cb_openporte_companion_missing_openporte_notice');

        return;
    }

    require_once CB_OPENPORTE_COMPANION_PATH . 'includes/stats.php';
    require_once CB_OPENPORTE_COMPANION_PATH . 'includes/gravity-forms.php';

    CB_OpenPorte_Companion_Stats::init();
    CB_OpenPorte_Companion_Gravity_Forms::init();

    if (is_admin()) {
        require_once CB_OPENPORTE_COMPANION_PATH . 'includes/admin-stats.php';
        CB_OpenPorte_Companion_Admin_Stats::init();
        add_action('admin_enqueue_scripts', 'cb_openporte_companion_admin_assets');
    }
}

function cb_openporte_companion_admin_assets(string $hook): void
{
    if ($hook !== 'settings_page_cb_openporte_companion_stats' && $hook !== 'index.php') {
        return;
    }

    wp_enqueue_style(
        'cb-openporte-companion-stats',
        plugins_url('admin/stats.css', __FILE__),
        [],
        CB_OPENPORTE_COMPANION_VERSION
    );
}

function cb_openporte_companion_missing_openporte_notice(): void
{
    if (! current_user_can('activate_plugins')) {
        return;
    }

    printf(
        '<div class="notice notice-warning"><p>%s</p></div>',
        esc_html__(
            'Code Blauw OpenPorte Companion requires the OpenPorte plugin to be installed and active.',
            'cb_openporte_companion'
        )
    );
}
