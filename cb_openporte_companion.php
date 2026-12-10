<?php
/**
 * Plugin Name:       OpenPorte Companion
 * Plugin URI:        https://github.com/Wordpress-CBS/cbs_openporte_companion
 * Update URI:        https://github.com/Wordpress-CBS/cbs_openporte_companion
 * Description:       Auto-injects OpenPorte on Gravity Forms, enables GF/CF7 integrations by default, and logs verification stats in WP admin.
 * Version:           1.6.1
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Requires Plugins:  openporte
 * Author:            Wordpress-CBS
 * License:           GPL-2.0-or-later
 * Text Domain:       cb_openporte_companion
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// Another copy of this plugin (e.g. installed under a different folder name) is already loaded:
// stay out of its way instead of redeclaring everything and crashing the site.
if (defined('CB_OPENPORTE_COMPANION_VERSION')) {
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>OpenPorte Companion is installed twice. Deactivate and delete the duplicate copy.</p></div>';
        }
    });

    return;
}

define('CB_OPENPORTE_COMPANION_VERSION', '1.6.1');
define('CB_OPENPORTE_COMPANION_FILE', __FILE__);
define('CB_OPENPORTE_COMPANION_PATH', plugin_dir_path(__FILE__));

register_activation_hook(__FILE__, 'cb_openporte_companion_activate');
register_deactivation_hook(__FILE__, 'cb_openporte_companion_deactivate');

function cb_openporte_companion_activate(): void
{
    update_option('openporte_integration_gravityforms', '1');
    update_option('openporte_integration_contact_form_7', '1');
}

function cb_openporte_companion_deactivate(): void
{
    wp_clear_scheduled_hook('cb_openporte_companion_log_cleanup');
}

require_once CB_OPENPORTE_COMPANION_PATH . 'includes/i18n.php';
require_once CB_OPENPORTE_COMPANION_PATH . 'includes/class-cb-plugin-updater.php';

// Updates come from the GitHub Releases of this (public) repository.
CB_Plugin_Updater::register(__FILE__, 'Wordpress-CBS/cbs_openporte_companion');

add_action('init', 'cb_openporte_companion_load_textdomain');
add_filter('plugin_locale', 'cb_openporte_companion_plugin_locale', 10, 2);
add_filter('openporte_translations', 'cb_openporte_companion_widget_translations', 10, 1);

add_action('plugins_loaded', 'cb_openporte_companion_bootstrap', 15);

function cb_openporte_companion_bootstrap(): void
{
    foreach (['openporte', 'stats', 'failure-log', 'guard', 'hardening', 'email-check', 'content-filter', 'gravity-forms'] as $file) {
        require_once CB_OPENPORTE_COMPANION_PATH . 'includes/' . $file . '.php';
    }

    // These don't depend on OpenPorte, so they keep working if it is missing or incompatible.
    CB_OpenPorte_Companion_Failure_Log::init();
    CB_OpenPorte_Companion_Guard::init();
    CB_OpenPorte_Companion_Hardening::init();

    if (class_exists('GFForms')) {
        CB_OpenPorte_Companion_Email_Check::init();
        CB_OpenPorte_Companion_Content_Filter::init();
    }

    if (is_admin()) {
        require_once CB_OPENPORTE_COMPANION_PATH . 'includes/admin-stats.php';
        CB_OpenPorte_Companion_Admin_Stats::init();
        add_action('admin_enqueue_scripts', 'cb_openporte_companion_admin_assets');
    }

    if (! CB_OpenPorte_Companion_OpenPorte::isActive()) {
        add_action('admin_notices', 'cb_openporte_companion_missing_openporte_notice');

        return;
    }

    CB_OpenPorte_Companion_Stats::init();

    // Only hook the widget into Gravity Forms when every OpenPorte internal we rely on is present.
    // Otherwise forms keep working (without the proof-of-work check) and admins get a notice.
    if (CB_OpenPorte_Companion_OpenPorte::isCompatible()) {
        CB_OpenPorte_Companion_Gravity_Forms::init();
    } else {
        add_action('admin_notices', 'cb_openporte_companion_incompatible_notice');
    }

    if (CB_OpenPorte_Companion_OpenPorte::isNewerThanTested()) {
        add_action('admin_notices', 'cb_openporte_companion_untested_notice');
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
            'OpenPorte Companion requires the OpenPorte plugin to be installed and active.',
            'cb_openporte_companion'
        )
    );
}

function cb_openporte_companion_incompatible_notice(): void
{
    if (! current_user_can('activate_plugins')) {
        return;
    }

    printf(
        '<div class="notice notice-error"><p>%s</p><p><code>%s</code></p></div>',
        esc_html(sprintf(
            /* translators: %s: installed OpenPorte version */
            __(
                'OpenPorte Companion is not compatible with the installed OpenPorte version (%s). Gravity Forms auto-protection is disabled until the companion is updated. Missing:',
                'cb_openporte_companion'
            ),
            CB_OpenPorte_Companion_OpenPorte::version() ?? '?'
        )),
        esc_html(implode(', ', CB_OpenPorte_Companion_OpenPorte::problems()))
    );
}

/**
 * Soft warning, shown only on the Plugins screen and our stats page so it doesn't nag site-wide.
 */
function cb_openporte_companion_untested_notice(): void
{
    if (! current_user_can('activate_plugins')) {
        return;
    }

    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    if (! $screen || ! in_array($screen->id, ['plugins', 'settings_page_cb_openporte_companion_stats'], true)) {
        return;
    }

    printf(
        '<div class="notice notice-info"><p>%s</p></div>',
        esc_html(sprintf(
            /* translators: 1: installed OpenPorte version, 2: last tested OpenPorte version */
            __(
                'OpenPorte %1$s is newer than the version OpenPorte Companion was tested with (%2$s). Please check that Gravity Forms protection still works.',
                'cb_openporte_companion'
            ),
            (string) CB_OpenPorte_Companion_OpenPorte::version(),
            CB_OpenPorte_Companion_OpenPorte::TESTED_UP_TO
        ))
    );
}
