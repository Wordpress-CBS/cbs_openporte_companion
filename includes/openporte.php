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
    public const TESTED_UP_TO = '1.30.1';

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

    /** Widget HTML for the given mode, passed through OpenPorte's own kses allowlist. */
    public static function renderWidget(string $mode): string
    {
        return wp_kses(
            (string) OpenPortePlugin::$instance->render_widget($mode, true),
            OpenPortePlugin::$html_espace_allowed_tags
        );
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
