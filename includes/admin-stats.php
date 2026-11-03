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
            <?php self::renderFormsSettings(); ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 2rem;">
                <?php wp_nonce_field('cb_openporte_companion_reset_stats'); ?>
                <input type="hidden" name="action" value="cb_openporte_companion_reset_stats">
                <?php submit_button(__('Reset all stats', 'cb_openporte_companion'), 'delete', 'submit', false, ['onclick' => "return confirm('" . esc_js(__('Reset all verification stats?', 'cb_openporte_companion')) . "');"]); ?>
            </form>
        </div>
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
                    <div class="cb-openporte-companion-stats__bar-group" title="<?php echo esc_attr(sprintf('%s — %d pass, %d fail', $row['date'], $row['pass'], $row['fail'])); ?>">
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
