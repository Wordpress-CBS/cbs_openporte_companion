<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class CB_OpenPorte_Companion_Admin_Stats
{
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'registerMenu'], 99);
        add_action('wp_dashboard_setup', [self::class, 'registerDashboardWidget']);
        add_action('admin_post_cb_openporte_companion_reset_stats', [self::class, 'handleReset']);
        add_action('admin_post_cb_openporte_companion_save_forms', [self::class, 'handleSaveForms']);
        add_action('admin_post_cb_openporte_companion_clear_log', [self::class, 'handleClearLog']);
        add_action('admin_post_cb_openporte_companion_save_email', [self::class, 'handleSaveEmail']);
        add_action('admin_post_cb_openporte_companion_save_content', [self::class, 'handleSaveContent']);
        add_action('admin_post_cb_openporte_companion_save_hardening', [self::class, 'handleSaveHardening']);
        add_action('admin_init', [self::class, 'addPrivacyPolicyContent']);
        add_filter(
            'plugin_action_links_' . plugin_basename(CB_OPENPORTE_COMPANION_PATH . 'cb_openporte_companion.php'),
            [self::class, 'pluginActionLinks']
        );
    }

    public static function registerMenu(): void
    {
        add_submenu_page(
            'options-general.php',
            __('OpenPorte verification stats', 'cb_openporte_companion'),
            __('OpenPorte Stats', 'cb_openporte_companion'),
            'manage_options',
            'cb_openporte_companion_stats',
            [self::class, 'renderPage']
        );
    }

    public static function registerDashboardWidget(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        wp_add_dashboard_widget(
            'cb_openporte_companion_stats',
            __('OpenPorte verifications', 'cb_openporte_companion'),
            [self::class, 'renderDashboardWidget']
        );
    }

    /** @param list<string> $links */
    public static function pluginActionLinks(array $links): array
    {
        $url = admin_url('options-general.php?page=cb_openporte_companion_stats');
        array_unshift(
            $links,
            '<a href="' . esc_url($url) . '">' . esc_html__('Stats', 'cb_openporte_companion') . '</a>'
        );

        return $links;
    }

    public static function handleReset(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to reset stats.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_reset_stats');
        CB_OpenPorte_Companion_Stats::reset();

        wp_safe_redirect(add_query_arg('cb_openporte_stats_reset', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    public static function handleSaveEmail(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_save_email');

        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by cleanList()
        $text = static fn (string $key): string => isset($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';

        update_option(CB_OpenPorte_Companion_Email_Check::OPTION_KEY, [
            'disposable' => ! empty($_POST['cbop_email_disposable']),
            'mx' => ! empty($_POST['cbop_email_mx']),
            'typos' => ! empty($_POST['cbop_email_typos']),
            'tlds' => CB_OpenPorte_Companion_Email_Check::cleanList($text('cbop_email_tlds')),
            'blocked' => CB_OpenPorte_Companion_Email_Check::cleanList($text('cbop_email_blocked')),
            'allowed' => CB_OpenPorte_Companion_Email_Check::cleanList($text('cbop_email_allowed')),
        ], false);
        // phpcs:enable

        wp_safe_redirect(add_query_arg('cb_openporte_email_saved', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    public static function handleSaveContent(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_save_content');

        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned below
        $scripts = isset($_POST['cbop_content_scripts']) ? array_map('sanitize_key', (array) wp_unslash($_POST['cbop_content_scripts'])) : [];

        update_option(CB_OpenPorte_Companion_Content_Filter::OPTION_KEY, [
            'enabled' => ! empty($_POST['cbop_content_enabled']),
            'max_links' => isset($_POST['cbop_content_max_links']) ? max(0, absint($_POST['cbop_content_max_links'])) : 2,
            'words' => CB_OpenPorte_Companion_Content_Filter::cleanWords(isset($_POST['cbop_content_words']) ? (string) wp_unslash($_POST['cbop_content_words']) : ''),
            'scripts' => array_values(array_intersect($scripts, CB_OpenPorte_Companion_Content_Filter::scriptKeys())),
        ], false);
        // phpcs:enable

        wp_safe_redirect(add_query_arg('cb_openporte_content_saved', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    public static function handleSaveHardening(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_save_hardening');

        update_option(CB_OpenPorte_Companion_Hardening::OPTION_KEY, [
            'xmlrpc' => ! empty($_POST['cbop_hard_xmlrpc']),
            'users' => ! empty($_POST['cbop_hard_users']),
            'login' => ! empty($_POST['cbop_hard_login']),
            'comments' => ! empty($_POST['cbop_hard_comments']),
        ], false);

        wp_safe_redirect(add_query_arg('cb_openporte_hardening_saved', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    private static function renderHardeningSettings(): void
    {
        $s = CB_OpenPorte_Companion_Hardening::settings();
        $items = [
            'xmlrpc' => [__('Block XML-RPC', 'cb_openporte_companion'), __('Stops password guessing via xmlrpc.php and pingback spam. Turn off only if you use the WordPress mobile app or Jetpack.', 'cb_openporte_companion')],
            'users' => [__('Hide usernames', 'cb_openporte_companion'), __('Blocks ?author=N scans, the public REST user list and the user sitemap, and makes login errors not reveal whether a username exists.', 'cb_openporte_companion')],
            'login' => [__('Limit failed logins', 'cb_openporte_companion'), __('5 failed logins from one IP within 15 minutes locks that IP out of the login for 15 minutes.', 'cb_openporte_companion')],
            'comments' => [__('Close comments site-wide', 'cb_openporte_companion'), __('Closes comments and pingbacks everywhere and refuses direct posts to wp-comments-post.php. Only if the site does not use comments.', 'cb_openporte_companion')],
        ];
        ?>
        <h2><?php esc_html_e('Site hardening', 'cb_openporte_companion'); ?></h2>
        <p class="description"><?php esc_html_e('Closes the usual spam and abuse routes outside your forms.', 'cb_openporte_companion'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('cb_openporte_companion_save_hardening'); ?>
            <input type="hidden" name="action" value="cb_openporte_companion_save_hardening">
            <?php foreach ($items as $key => [$label, $help]) : ?>
                <p>
                    <label><input type="checkbox" name="cbop_hard_<?php echo esc_attr($key); ?>" value="1" <?php checked($s[$key]); ?>> <strong><?php echo esc_html($label); ?></strong></label><br>
                    <span class="description"><?php echo esc_html($help); ?></span>
                </p>
            <?php endforeach; ?>
            <?php submit_button(__('Save site hardening', 'cb_openporte_companion'), 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    private static function renderContentSettings(): void
    {
        if (! class_exists('CB_OpenPorte_Companion_Content_Filter')) {
            return;
        }

        $s = CB_OpenPorte_Companion_Content_Filter::settings();
        $scriptLabels = [
            'cyrillic' => __('Cyrillic (Russian, Ukrainian, …)', 'cb_openporte_companion'),
            'cjk' => __('Chinese, Japanese, Korean', 'cb_openporte_companion'),
            'arabic' => __('Arabic', 'cb_openporte_companion'),
        ];
        ?>
        <h2><?php esc_html_e('Content filter', 'cb_openporte_companion'); ?></h2>
        <p class="description"><?php esc_html_e('Optional, simple checks on the text fields of the protected Gravity Forms. Off by default.', 'cb_openporte_companion'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('cb_openporte_companion_save_content'); ?>
            <input type="hidden" name="action" value="cb_openporte_companion_save_content">
            <p><label><input type="checkbox" name="cbop_content_enabled" value="1" <?php checked($s['enabled']); ?>> <strong><?php esc_html_e('Enable content filter', 'cb_openporte_companion'); ?></strong></label></p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="cbop_content_max_links"><?php esc_html_e('Maximum links per field', 'cb_openporte_companion'); ?></label></th>
                    <td><input type="number" min="0" max="50" id="cbop_content_max_links" name="cbop_content_max_links" value="<?php echo esc_attr((string) $s['max_links']); ?>" class="small-text">
                    <p class="description"><?php esc_html_e('0 = no links allowed. Website fields are not checked.', 'cb_openporte_companion'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Block text in these scripts', 'cb_openporte_companion'); ?></th>
                    <td>
                        <?php foreach ($scriptLabels as $key => $label) : ?>
                            <label style="display:block;"><input type="checkbox" name="cbop_content_scripts[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $s['scripts'], true)); ?>> <?php echo esc_html($label); ?></label>
                        <?php endforeach; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="cbop_content_words"><?php esc_html_e('Blocked words / phrases', 'cb_openporte_companion'); ?></label></th>
                    <td><textarea id="cbop_content_words" name="cbop_content_words" rows="5" class="large-text code"><?php echo esc_textarea(implode("\n", $s['words'])); ?></textarea>
                    <p class="description"><?php esc_html_e('One per line, not case-sensitive, whole words only (e.g. "casino" does not block "casinos").', 'cb_openporte_companion'); ?></p></td>
                </tr>
            </table>
            <?php submit_button(__('Save content filter', 'cb_openporte_companion'), 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    private static function renderEmailSettings(): void
    {
        if (! class_exists('CB_OpenPorte_Companion_Email_Check')) {
            return;
        }

        $s = CB_OpenPorte_Companion_Email_Check::settings();
        ?>
        <h2><?php esc_html_e('Email check', 'cb_openporte_companion'); ?></h2>
        <p class="description"><?php esc_html_e('Checks the email fields of the protected Gravity Forms. Rejected addresses show up in the failure log.', 'cb_openporte_companion'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('cb_openporte_companion_save_email'); ?>
            <input type="hidden" name="action" value="cb_openporte_companion_save_email">
            <p><label><input type="checkbox" name="cbop_email_disposable" value="1" <?php checked($s['disposable']); ?>> <?php esc_html_e('Block disposable / throwaway email providers', 'cb_openporte_companion'); ?></label></p>
            <p><label><input type="checkbox" name="cbop_email_mx" value="1" <?php checked($s['mx']); ?>> <?php esc_html_e('Block domains that cannot receive email (DNS check)', 'cb_openporte_companion'); ?></label></p>
            <p><label><input type="checkbox" name="cbop_email_typos" value="1" <?php checked($s['typos']); ?>> <?php esc_html_e('Suggest corrections for common typos (gmial.com, hotmial.com, zigo.nl …)', 'cb_openporte_companion'); ?></label></p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="cbop_email_tlds"><?php esc_html_e('Blocked domain extensions', 'cb_openporte_companion'); ?></label></th>
                    <td><textarea id="cbop_email_tlds" name="cbop_email_tlds" rows="4" class="large-text code"><?php echo esc_textarea(implode(' ', $s['tlds'])); ?></textarea>
                    <p class="description"><?php esc_html_e('Without the dot, separated by spaces or new lines. Defaults are extensions that are mostly used for spam.', 'cb_openporte_companion'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="cbop_email_blocked"><?php esc_html_e('Blocked domains / addresses', 'cb_openporte_companion'); ?></label></th>
                    <td><textarea id="cbop_email_blocked" name="cbop_email_blocked" rows="4" class="large-text code"><?php echo esc_textarea(implode("\n", $s['blocked'])); ?></textarea>
                    <p class="description"><?php esc_html_e('One per line. A domain also blocks its subdomains.', 'cb_openporte_companion'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="cbop_email_allowed"><?php esc_html_e('Always allowed domains / addresses', 'cb_openporte_companion'); ?></label></th>
                    <td><textarea id="cbop_email_allowed" name="cbop_email_allowed" rows="3" class="large-text code"><?php echo esc_textarea(implode("\n", $s['allowed'])); ?></textarea>
                    <p class="description"><?php esc_html_e('Skips all email checks, e.g. for a customer whose domain is wrongly flagged.', 'cb_openporte_companion'); ?></p></td>
                </tr>
            </table>
            <?php submit_button(__('Save email check', 'cb_openporte_companion'), 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    public static function handleClearLog(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to clear the log.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_clear_log');
        CB_OpenPorte_Companion_Failure_Log::clear();

        wp_safe_redirect(add_query_arg('cb_openporte_log_cleared', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    public static function addPrivacyPolicyContent(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            'Code Blauw OpenPorte Companion',
            '<p>' . esc_html__(
                'When a form submission fails the anti-spam check, we store the time, the form, a shortened version of your IP address (the last part removed), a one-way pseudonymous code derived from your IP address, your browser\'s user agent and the page address. We use this only to detect and block abuse, and delete it automatically after 30 days.',
                'cb_openporte_companion'
            ) . '</p>'
        );
    }

    public static function handleSaveForms(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'cb_openporte_companion'));
        }

        check_admin_referer('cb_openporte_companion_save_forms');

        $mode = isset($_POST['cb_openporte_mode']) && $_POST['cb_openporte_mode'] === 'selected' ? 'selected' : 'all';
        $ids = isset($_POST['cb_openporte_form_ids']) ? array_map('absint', (array) wp_unslash($_POST['cb_openporte_form_ids'])) : [];

        update_option(CB_OpenPorte_Companion_Gravity_Forms::FORMS_OPTION_KEY, [
            'mode' => $mode,
            'ids' => array_values(array_filter($ids)),
            'spam_mode' => ! empty($_POST['cb_openporte_spam_mode']),
        ], false);

        wp_safe_redirect(add_query_arg('cb_openporte_forms_saved', '1', admin_url('options-general.php?page=cb_openporte_companion_stats')));
        exit;
    }

    private static function renderFormsSettings(): void
    {
        if (! class_exists('GFAPI')) {
            return;
        }

        $settings = CB_OpenPorte_Companion_Gravity_Forms::formSettings();
        $forms = GFAPI::get_forms();
        ?>
        <h2><?php esc_html_e('Protected Gravity Forms', 'cb_openporte_companion'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('cb_openporte_companion_save_forms'); ?>
            <input type="hidden" name="action" value="cb_openporte_companion_save_forms">
            <fieldset>
                <p>
                    <label>
                        <input type="radio" name="cb_openporte_mode" value="all" <?php checked($settings['mode'], 'all'); ?>>
                        <?php esc_html_e('All forms', 'cb_openporte_companion'); ?>
                    </label>
                </p>
                <p>
                    <label>
                        <input type="radio" name="cb_openporte_mode" value="selected" <?php checked($settings['mode'], 'selected'); ?>>
                        <?php esc_html_e('Only the forms selected below', 'cb_openporte_companion'); ?>
                    </label>
                </p>
                <ul style="margin-left: 1.5rem;">
                    <?php foreach ($forms as $form) : ?>
                        <li>
                            <label>
                                <input type="checkbox" name="cb_openporte_form_ids[]" value="<?php echo esc_attr((string) $form['id']); ?>" <?php checked(in_array((int) $form['id'], $settings['ids'], true)); ?>>
                                <?php echo esc_html(sprintf('#%d %s', $form['id'], $form['title'])); ?>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </fieldset>
            <p>
                <label>
                    <input type="checkbox" name="cb_openporte_spam_mode" value="1" <?php checked($settings['spam_mode']); ?>>
                    <?php esc_html_e('Store blocked submissions in the Gravity Forms spam folder instead of showing an error', 'cb_openporte_companion'); ?>
                </label><br>
                <span class="description"><?php esc_html_e('Lets you review what was blocked. Visitors see the normal confirmation, no notifications or feeds are sent. Typos in email addresses and the per-IP limits still show an error.', 'cb_openporte_companion'); ?></span>
            </p>
            <?php submit_button(__('Save forms', 'cb_openporte_companion'), 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    public static function renderDashboardWidget(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        self::renderStatsMarkup('widget');
    }

    public static function renderPage(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['cb_openporte_stats_reset'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Stats were reset.', 'cb_openporte_companion')
                . '</p></div>';
        }

        if (isset($_GET['cb_openporte_log_cleared'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Failure log cleared.', 'cb_openporte_companion')
                . '</p></div>';
        }

        if (isset($_GET['cb_openporte_hardening_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Site hardening saved.', 'cb_openporte_companion')
                . '</p></div>';
        }

        if (isset($_GET['cb_openporte_content_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Content filter saved.', 'cb_openporte_companion')
                . '</p></div>';
        }

        if (isset($_GET['cb_openporte_email_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Email check saved.', 'cb_openporte_companion')
                . '</p></div>';
        }

        if (isset($_GET['cb_openporte_forms_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Form settings saved.', 'cb_openporte_companion')
                . '</p></div>';
        }
        ?>
        <div class="wrap cb-openporte-companion-stats">
            <h1><?php esc_html_e('OpenPorte verification stats', 'cb_openporte_companion'); ?></h1>
            <p class="description">
                <?php esc_html_e('Counts every local OpenPorte verify() on this site (forms, login, comments, etc.). OpenPorte itself has no built-in analytics dashboard.', 'cb_openporte_companion'); ?>
            </p>
            <?php self::renderStatsMarkup('page'); ?>
            <?php self::renderFailureLog(); ?>
            <?php self::renderFormsSettings(); ?>
            <?php self::renderEmailSettings(); ?>
            <?php self::renderContentSettings(); ?>
            <?php self::renderHardeningSettings(); ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 2rem;">
                <?php wp_nonce_field('cb_openporte_companion_reset_stats'); ?>
                <input type="hidden" name="action" value="cb_openporte_companion_reset_stats">
                <?php submit_button(__('Reset all stats', 'cb_openporte_companion'), 'delete', 'submit', false, ['onclick' => "return confirm('" . esc_js(__('Reset all verification stats?', 'cb_openporte_companion')) . "');"]); ?>
            </form>
        </div>
        <?php
    }

    private static function formatTime(string $gmt): string
    {
        $timestamp = strtotime($gmt . ' UTC');

        return $timestamp ? wp_date('j M Y H:i', $timestamp) : '';
    }

    private static function renderFailureLog(): void
    {
        $sources = CB_OpenPorte_Companion_Failure_Log::topSources(7, 10);
        $agents = CB_OpenPorte_Companion_Failure_Log::topUserAgents(7, 10);
        $recent = CB_OpenPorte_Companion_Failure_Log::recent(50);
        $none = '<p>' . esc_html__('No failed attempts logged.', 'cb_openporte_companion') . '</p>';
        ?>
        <h2><?php esc_html_e('Failed attempts', 'cb_openporte_companion'); ?></h2>
        <p class="description">
            <?php esc_html_e('IP addresses are stored shortened (last part removed). "Source" is a pseudonymous code of the full IP, so repeat attempts from one address can be grouped without storing it. Entries are deleted after 30 days.', 'cb_openporte_companion'); ?>
        </p>

        <h3><?php esc_html_e('Top sources (last 7 days)', 'cb_openporte_companion'); ?></h3>
        <?php if ($sources === []) : ?>
            <?php echo $none; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
        <?php else : ?>
            <table class="widefat striped cb-openporte-companion-log">
                <thead><tr>
                    <th><?php esc_html_e('IP (shortened)', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Source', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Attempts', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Last seen', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Last user agent', 'cb_openporte_companion'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($sources as $row) : ?>
                    <tr>
                        <td><code><?php echo esc_html((string) $row['ip_masked']); ?></code></td>
                        <td><code><?php echo esc_html(substr((string) $row['ip_hash'], 0, 8)); ?></code></td>
                        <td><?php echo esc_html((string) $row['attempts']); ?></td>
                        <td><?php echo esc_html(self::formatTime((string) $row['last_seen'])); ?></td>
                        <td class="cb-openporte-companion-log__ua"><?php echo esc_html((string) $row['last_user_agent']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h3><?php esc_html_e('Top user agents (last 7 days)', 'cb_openporte_companion'); ?></h3>
        <?php if ($agents === []) : ?>
            <?php echo $none; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
        <?php else : ?>
            <table class="widefat striped cb-openporte-companion-log">
                <thead><tr>
                    <th><?php esc_html_e('User agent', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Attempts', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Sources', 'cb_openporte_companion'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($agents as $row) : ?>
                    <tr>
                        <td class="cb-openporte-companion-log__ua"><?php echo esc_html((string) $row['user_agent'] !== '' ? (string) $row['user_agent'] : '—'); ?></td>
                        <td><?php echo esc_html((string) $row['attempts']); ?></td>
                        <td><?php echo esc_html((string) $row['sources']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h3><?php esc_html_e('Recent failures', 'cb_openporte_companion'); ?></h3>
        <?php if ($recent === []) : ?>
            <?php echo $none; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
        <?php else : ?>
            <table class="widefat striped cb-openporte-companion-log">
                <thead><tr>
                    <th><?php esc_html_e('Time', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Form', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Reason', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('IP (shortened)', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Source', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('User agent', 'cb_openporte_companion'); ?></th>
                    <th><?php esc_html_e('Page', 'cb_openporte_companion'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($recent as $row) : ?>
                    <?php
                    $form = CB_OpenPorte_Companion_Failure_Log::surfaceLabel((string) $row['surface']);
                    if ((int) $row['form_id'] > 0) {
                        $form .= ' #' . (int) $row['form_id'];
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html(self::formatTime((string) $row['created_at'])); ?></td>
                        <td><?php echo esc_html($form); ?></td>
                        <td><?php echo esc_html(CB_OpenPorte_Companion_Failure_Log::reasonLabel((string) $row['reason'])); ?></td>
                        <td><code><?php echo esc_html((string) $row['ip_masked']); ?></code></td>
                        <td><code><?php echo esc_html(substr((string) $row['ip_hash'], 0, 8)); ?></code></td>
                        <td class="cb-openporte-companion-log__ua"><?php echo esc_html((string) $row['user_agent']); ?></td>
                        <td><?php echo esc_html((string) $row['url']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 1rem;">
            <?php wp_nonce_field('cb_openporte_companion_clear_log'); ?>
            <input type="hidden" name="action" value="cb_openporte_companion_clear_log">
            <?php submit_button(__('Clear failure log', 'cb_openporte_companion'), 'secondary', 'submit', false, ['onclick' => "return confirm('" . esc_js(__('Delete all logged failed attempts?', 'cb_openporte_companion')) . "');"]); ?>
        </form>
        <?php
    }

    private static function renderStatsMarkup(string $context): void
    {
        $isWidget = $context === 'widget';
        $chartDays = $isWidget ? 7 : 14;
        $stats = CB_OpenPorte_Companion_Stats::get();
        $series = CB_OpenPorte_Companion_Stats::chartSeries($chartDays);
        $maxTotal = max(1, ...array_map(static fn (array $row): int => $row['total'], $series));
        $total = $stats['pass'] + $stats['fail'];
        $passRate = $total > 0 ? round(100 * $stats['pass'] / $total, 1) : 0.0;
        $rootClass = 'cb-openporte-companion-stats' . ($isWidget ? ' cb-openporte-companion-stats--widget' : '');
        $fullStatsUrl = admin_url('options-general.php?page=cb_openporte_companion_stats');
        ?>
        <div class="<?php echo esc_attr($rootClass); ?>">
            <div class="cb-openporte-companion-stats__cards">
                <div class="cb-openporte-companion-stats__card">
                    <span class="cb-openporte-companion-stats__card-label"><?php esc_html_e('Passed', 'cb_openporte_companion'); ?></span>
                    <strong><?php echo esc_html((string) $stats['pass']); ?></strong>
                </div>
                <div class="cb-openporte-companion-stats__card">
                    <span class="cb-openporte-companion-stats__card-label"><?php esc_html_e('Failed', 'cb_openporte_companion'); ?></span>
                    <strong><?php echo esc_html((string) $stats['fail']); ?></strong>
                </div>
                <div class="cb-openporte-companion-stats__card">
                    <span class="cb-openporte-companion-stats__card-label"><?php esc_html_e('Pass rate', 'cb_openporte_companion'); ?></span>
                    <strong><?php echo esc_html((string) $passRate); ?>%</strong>
                </div>
            </div>

            <?php if (! $isWidget) : ?>
                <h2><?php esc_html_e('Last 14 days', 'cb_openporte_companion'); ?></h2>
            <?php else : ?>
                <p class="cb-openporte-companion-stats__widget-heading"><?php esc_html_e('Last 7 days', 'cb_openporte_companion'); ?></p>
            <?php endif; ?>

            <div class="cb-openporte-companion-stats__chart" role="img" aria-label="<?php esc_attr_e('Bar chart of daily verifications', 'cb_openporte_companion'); ?>">
                <?php foreach ($series as $row) : ?>
                    <?php
                    $passHeight = $row['pass'] > 0 ? max(4, (int) round(100 * $row['pass'] / $maxTotal)) : 0;
                    $failHeight = $row['fail'] > 0 ? max(4, (int) round(100 * $row['fail'] / $maxTotal)) : 0;
                    ?>
                    <div class="cb-openporte-companion-stats__bar-group" title="<?php echo esc_attr(sprintf(
                        /* translators: 1: date, 2: passed count, 3: failed count */
                        __('%1$s — %2$d passed, %3$d failed', 'cb_openporte_companion'),
                        $row['date'],
                        $row['pass'],
                        $row['fail']
                    )); ?>">
                        <div class="cb-openporte-companion-stats__bars">
                            <span class="cb-openporte-companion-stats__bar cb-openporte-companion-stats__bar--pass" style="height: <?php echo esc_attr((string) $passHeight); ?>%;"></span>
                            <span class="cb-openporte-companion-stats__bar cb-openporte-companion-stats__bar--fail" style="height: <?php echo esc_attr((string) $failHeight); ?>%;"></span>
                        </div>
                        <span class="cb-openporte-companion-stats__bar-label"><?php echo esc_html($row['label']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="cb-openporte-companion-stats__legend">
                <span class="cb-openporte-companion-stats__swatch cb-openporte-companion-stats__swatch--pass"></span> <?php esc_html_e('Passed', 'cb_openporte_companion'); ?>
                <span class="cb-openporte-companion-stats__swatch cb-openporte-companion-stats__swatch--fail"></span> <?php esc_html_e('Failed', 'cb_openporte_companion'); ?>
            </p>

            <?php if ($isWidget) : ?>
                <p class="cb-openporte-companion-stats__widget-footer">
                    <a href="<?php echo esc_url($fullStatsUrl); ?>"><?php esc_html_e('View full stats', 'cb_openporte_companion'); ?></a>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }
}
