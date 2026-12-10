<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Single point of contact with OpenPorte internals.
 *
 * Everything the companion needs from OpenPorte beyond its public hooks goes
 * through this class, so an upstream change only has to be fixed here. The
 * bootstrap calls isCompatible() first; when it fails, the Gravity Forms layer
 * is not loaded (forms keep working, unprotected) and an admin notice explains why.
 */
final class CB_OpenPorte_Companion_OpenPorte
{
    /** First version with the `openporte_*` hook names this plugin listens to. */
    public const MIN_VERSION = '1.27.0';

    /** Newest OpenPorte version this plugin was checked against. */
    public const TESTED_UP_TO = '1.30.3';

    private const REQUIRED_METHODS = ['verify', 'render_widget'];

    /** OpenPorte's option for the Gravity Forms integration (also set on our activation). */
    public const GF_INTEGRATION_OPTION = 'openporte_integration_gravityforms';

    /** @var list<string>|null */
    private static ?array $problems = null;

    public static function isActive(): bool
    {
        return class_exists('OpenPortePlugin');
    }

    public static function version(): ?string
    {
        return defined('OPENPORTE_VERSION') ? (string) OPENPORTE_VERSION : null;
    }

    public static function isCompatible(): bool
    {
        return self::problems() === [];
    }

    public static function isNewerThanTested(): bool
    {
        $version = self::version();

        return $version !== null && version_compare($version, self::TESTED_UP_TO, '>');
    }

    /**
     * Human-readable list of what is missing or too old. Empty when compatible.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        if (self::$problems !== null) {
            return self::$problems;
        }

        $problems = [];

        if (! self::isActive()) {
            return self::$problems = ['OpenPortePlugin'];
        }

        $version = self::version();

        if ($version === null) {
            $problems[] = 'OPENPORTE_VERSION';
        } elseif (version_compare($version, self::MIN_VERSION, '<')) {
            $problems[] = sprintf('OpenPorte >= %s (found %s)', self::MIN_VERSION, $version);
        }

        if (! property_exists('OpenPortePlugin', 'instance') || ! is_object(OpenPortePlugin::$instance)) {
            $problems[] = 'OpenPortePlugin::$instance';
        } else {
            foreach (self::REQUIRED_METHODS as $method) {
                if (! method_exists(OpenPortePlugin::$instance, $method)) {
                    $problems[] = 'OpenPortePlugin::' . $method . '()';
                }
            }
        }

        if (! property_exists('OpenPortePlugin', 'html_espace_allowed_tags') || ! is_array(OpenPortePlugin::$html_espace_allowed_tags)) {
            $problems[] = 'OpenPortePlugin::$html_espace_allowed_tags';
        }

        return self::$problems = $problems;
    }

    /**
     * Gravity Forms integration mode configured in OpenPorte (empty when off).
     * The getter is a thin get_option() wrapper upstream; read the option directly
     * if a future release drops it (upstream plans to remove the "mode" plumbing).
     */
    public static function gravityFormsMode(): string
    {
        if (method_exists(OpenPortePlugin::$instance, 'get_integration_gravityforms')) {
            return (string) OpenPortePlugin::$instance->get_integration_gravityforms();
        }

        return (string) get_option(self::GF_INTEGRATION_OPTION, '');
    }

    /**
     * Widget HTML for the given mode, passed through OpenPorte's own kses allowlist.
     *
     * WordPress 7.2's HTML-API based wp_kses() treats <noscript> as a "special atomic
     * element" and truncates the output from there on, which made the captcha widget
     * (and with it the whole Gravity Form) disappear. The <noscript> block is therefore
     * taken out before filtering and re-added afterwards as escaped plain text, so it
     * never goes through the parser.
     */
    public static function renderWidget(string $mode): string
    {
        $html = (string) OpenPortePlugin::$instance->render_widget($mode, true);
        $noscript = '';

        $html = (string) preg_replace_callback(
            '#<noscript\b[^>]*>(.*?)</noscript>#is',
            static function (array $match) use (&$noscript): string {
                $text = trim(wp_strip_all_tags($match[1]));

                if ($text !== '') {
                    $noscript .= '<noscript><div class="altcha-no-javascript">'
                        . esc_html(html_entity_decode($text, ENT_QUOTES, 'UTF-8'))
                        . '</div></noscript>';
                }

                return '';
            },
            $html
        );

        $allowed = OpenPortePlugin::$html_espace_allowed_tags;
        unset($allowed['noscript']);

        return wp_kses($html, $allowed) . $noscript;
    }

    /**
     * Load the widget script/styles up front. OpenPorte only enqueues them while
     * rendering a widget, which misses widgets that arrive later via AJAX (e.g.
     * the last page of a multi-page Gravity Form).
     */
    public static function enqueueWidgetAssets(): void
    {
        if (function_exists('openporte_enqueue_scripts')) {
            openporte_enqueue_scripts();
        }

        if (function_exists('openporte_enqueue_styles')) {
            openporte_enqueue_styles();
        }
    }

    /**
     * @param string $context Form surface, used by OpenPorte's per-surface replay
     *                        limit (`openporte_replay_limit`). Ignored before 1.30.0.
     */
    public static function verify(string $payload, string $context = ''): bool
    {
        return OpenPortePlugin::$instance->verify($payload, null, $context) !== false;
    }
}
