<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WordPress-level hardening against the usual spam/abuse routes that bypass
 * forms: XML-RPC, username enumeration, password guessing and comment spam.
 * Each item can be switched off under Settings → OpenPorte Stats.
 * Independent of OpenPorte, so it also runs when OpenPorte is missing.
 */
final class CB_OpenPorte_Companion_Hardening
{
    public const OPTION_KEY = 'cb_openporte_companion_hardening';

    public const LOGIN_MAX_FAILURES = 5;
    public const LOGIN_WINDOW = 15 * MINUTE_IN_SECONDS;
    public const LOGIN_LOCKOUT = 15 * MINUTE_IN_SECONDS;

    /** @return array{xmlrpc: bool, users: bool, login: bool, comments: bool} */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'xmlrpc' => (bool) ($stored['xmlrpc'] ?? true),
            'users' => (bool) ($stored['users'] ?? true),
            'login' => (bool) ($stored['login'] ?? true),
            'comments' => (bool) ($stored['comments'] ?? false),
        ];
    }

    public static function init(): void
    {
        $s = self::settings();

        if ($s['xmlrpc']) {
            self::blockXmlRpc();
        }

        if ($s['users']) {
            add_filter('rest_endpoints', [self::class, 'hideUserEndpoints']);
            add_action('init', [self::class, 'blockAuthorScan'], 1);
            add_filter('wp_sitemaps_add_provider', [self::class, 'removeUserSitemap'], 10, 2);
            add_filter('login_errors', [self::class, 'genericLoginError']);
        }

        if ($s['login']) {
            add_filter('authenticate', [self::class, 'refuseLockedOut'], 30, 1);
            add_action('wp_login_failed', [self::class, 'recordLoginFailure']);
        }

        if ($s['comments']) {
            add_filter('comments_open', '__return_false', 20);
            add_filter('pings_open', '__return_false', 20);
            add_action('pre_comment_on_post', [self::class, 'refuseComment'], 1);
            add_filter('rest_allow_anonymous_comments', '__return_false');
        }
    }

    /** XML-RPC is a password-guessing amplifier (system.multicall) and the pingback spam route. */
    private static function blockXmlRpc(): void
    {
        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
            status_header(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'XML-RPC is disabled on this site.';
            exit;
        }

        add_filter('xmlrpc_enabled', '__return_false');
        add_filter('xmlrpc_methods', '__return_empty_array');
        add_filter('pings_open', '__return_false', 20);
        add_filter('wp_headers', static function (array $headers): array {
            unset($headers['X-Pingback']);

            return $headers;
        });
        remove_action('wp_head', 'rsd_link');
    }

    /**
     * @param array<string, mixed> $endpoints
     *
     * @return array<string, mixed>
     */
    public static function hideUserEndpoints(array $endpoints): array
    {
        if (is_user_logged_in()) {
            return $endpoints; // The block editor needs these.
        }

        foreach (array_keys($endpoints) as $route) {
            if (preg_match('~^/wp/v2/users(?:/|$)~', (string) $route)) {
                unset($endpoints[$route]);
            }
        }

        return $endpoints;
    }

    /** ?author=1 redirects to /author/<username>/ and leaks login names. */
    public static function blockAuthorScan(): void
    {
        if (is_admin() || is_user_logged_in() || ! isset($_GET['author'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }

        wp_safe_redirect(home_url('/'), 301);
        exit;
    }

    /** @param mixed $provider */
    public static function removeUserSitemap($provider, string $name)
    {
        return $name === 'users' ? false : $provider;
    }

    /** Don't confirm whether a username exists. */
    public static function genericLoginError($error): string
    {
        if (! is_string($error) || $error === '') {
            return (string) $error;
        }

        if (str_contains($error, 'lockout') || str_contains($error, 'cbop-lockout')) {
            return $error;
        }

        return '<strong>' . esc_html__('Error:', 'cb_openporte_companion') . '</strong> '
            . esc_html__('The username or password is incorrect.', 'cb_openporte_companion');
    }

    private static function loginKey(): ?string
    {
        $ip = CB_OpenPorte_Companion_Guard::rateLimitIp();

        return $ip === null ? null : 'cbop_login_' . CB_OpenPorte_Companion_Failure_Log::hashIp($ip);
    }

    /**
     * @param mixed $user
     *
     * @return mixed
     */
    public static function refuseLockedOut($user)
    {
        $key = self::loginKey();

        if ($key === null || ! get_transient($key . '_lock')) {
            return $user;
        }

        return new WP_Error(
            'cbop_lockout',
            '<span class="cbop-lockout"><strong>' . esc_html__('Error:', 'cb_openporte_companion') . '</strong> '
            . esc_html__('Too many failed login attempts. Please try again in 15 minutes.', 'cb_openporte_companion') . '</span>'
        );
    }

    public static function recordLoginFailure(): void
    {
        $key = self::loginKey();

        if ($key === null) {
            return;
        }

        $bucket = get_transient($key);

        if (! is_array($bucket) || (int) $bucket['until'] <= time()) {
            $bucket = ['n' => 0, 'until' => time() + self::LOGIN_WINDOW];
        }

        ++$bucket['n'];
        set_transient($key, $bucket, max(1, (int) $bucket['until'] - time()));

        $max = (int) apply_filters('cb_openporte_companion_login_max_failures', self::LOGIN_MAX_FAILURES);

        if ($max > 0 && $bucket['n'] >= $max) {
            set_transient($key . '_lock', 1, (int) apply_filters('cb_openporte_companion_login_lockout', self::LOGIN_LOCKOUT));
            CB_OpenPorte_Companion_Failure_Log::record([
                'surface' => 'wp_login',
                'form_id' => 0,
                'reason' => CB_OpenPorte_Companion_Failure_Log::REASON_RATE_LIMITED,
            ]);
        }
    }

    public static function refuseComment(): void
    {
        wp_die(
            esc_html__('Comments are closed.', 'cb_openporte_companion'),
            esc_html__('Comments are closed.', 'cb_openporte_companion'),
            ['response' => 403]
        );
    }
}
