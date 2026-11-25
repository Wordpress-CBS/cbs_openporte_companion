<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Extra protection on top of OpenPorte's proof-of-work:
 *
 * 1. Strict single use: a solved token is claimed with an INSERT on a unique
 *    key, so even concurrent requests can't spend it twice. (OpenPorte's own
 *    replay counter fails open when two requests race to create it.)
 * 2. Per-IP rate limits: a script that honestly solves a fresh challenge per
 *    submission is still capped per IP, and an IP that keeps failing is
 *    blocked for a while.
 */
final class CB_OpenPorte_Companion_Guard
{
    private const DB_VERSION = '1';
    private const DB_VERSION_OPTION = 'cb_openporte_companion_guard_db_version';

    public const WINDOW = 10 * MINUTE_IN_SECONDS;
    public const MAX_SUBMISSIONS = 5;
    public const MAX_FAILURES = 20;
    public const BLOCK_DURATION = HOUR_IN_SECONDS;

    public static function init(): void
    {
        self::maybeInstall();
    }

    public static function tokenTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'cb_openporte_used_tokens';
    }

    private static function maybeInstall(): void
    {
        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::tokenTable();
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$table} (
            token_hash char(64) NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (token_hash),
            KEY expires_at (expires_at)
        ) {$charset};");

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
    }

    /**
     * Atomically claim a verified token. Returns false when it was used before.
     * Call only AFTER OpenPorte accepted the token (so the signature is genuine).
     */
    public static function claimToken(string $payload): bool
    {
        $json = base64_decode($payload, true);
        $data = is_string($json) ? json_decode($json, true) : null;

        // The HMAC signature identifies the challenge regardless of how the JSON
        // envelope is re-encoded; fall back to the raw payload if it's missing.
        $identity = is_array($data) && isset($data['signature']) && is_string($data['signature']) && $data['signature'] !== ''
            ? 'sig:' . $data['signature']
            : 'raw:' . $payload;

        $expires = 0;

        if (is_array($data) && isset($data['salt']) && is_string($data['salt'])) {
            parse_str((string) wp_parse_url($data['salt'], PHP_URL_QUERY), $params);
            $expires = isset($params['expires']) && is_scalar($params['expires']) ? (int) $params['expires'] : 0;
        }

        // Keep the claim at least as long as the token could still be accepted.
        $expires = max($expires, time()) + HOUR_IN_SECONDS;

        global $wpdb;
        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . self::tokenTable() . ' (token_hash, expires_at) VALUES (%s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            hash('sha256', $identity),
            gmdate('Y-m-d H:i:s', $expires)
        ));

        if ($inserted === false) {
            // Table missing / DB error: don't lock real visitors out; OpenPorte's
            // own replay counter still applies.
            return true;
        }

        return (int) $inserted === 1;
    }

    public static function pruneTokens(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::tokenTable() . ' WHERE expires_at < %s', gmdate('Y-m-d H:i:s'))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Rate limiting needs a real per-visitor IP. Private/reserved addresses
     * (127.0.0.1, 10.x, 192.168.x, ::1 …) mean the site sits behind a proxy
     * that hasn't been configured, and every visitor would share one bucket —
     * so limiting is skipped rather than locking everyone out.
     */
    public static function rateLimitIp(): ?string
    {
        if (! (bool) apply_filters('cb_openporte_companion_rate_limit', true)) {
            return null;
        }

        $ip = CB_OpenPorte_Companion_Failure_Log::clientIp();

        if ($ip === null) {
            return null;
        }

        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        if (! $public && ! (bool) apply_filters('cb_openporte_companion_rate_limit_private_ips', false)) {
            return null;
        }

        return $ip;
    }

    /** True when this IP may not submit right now. */
    public static function isRateLimited(): bool
    {
        $ip = self::rateLimitIp();

        if ($ip === null) {
            return false;
        }

        $key = self::key($ip);

        if (get_transient('cbop_block_' . $key)) {
            return true;
        }

        $max = (int) apply_filters('cb_openporte_companion_max_submissions', self::MAX_SUBMISSIONS);

        return $max > 0 && self::count('cbop_ok_' . $key) >= $max;
    }

    public static function recordSubmission(): void
    {
        $ip = self::rateLimitIp();

        if ($ip !== null) {
            self::increment('cbop_ok_' . self::key($ip));
        }
    }

    public static function recordFailure(): void
    {
        $ip = self::rateLimitIp();

        if ($ip === null) {
            return;
        }

        $key = self::key($ip);
        $failures = self::increment('cbop_fail_' . $key);
        $max = (int) apply_filters('cb_openporte_companion_max_failures', self::MAX_FAILURES);

        if ($max > 0 && $failures >= $max) {
            set_transient(
                'cbop_block_' . $key,
                1,
                (int) apply_filters('cb_openporte_companion_block_duration', self::BLOCK_DURATION)
            );
        }
    }

    private static function key(string $ip): string
    {
        return CB_OpenPorte_Companion_Failure_Log::hashIp($ip);
    }

    private static function count(string $name): int
    {
        $bucket = get_transient($name);

        return is_array($bucket) ? (int) $bucket['n'] : 0;
    }

    /** Fixed window counter; the window starts at the first hit. */
    private static function increment(string $name): int
    {
        $bucket = get_transient($name);

        if (! is_array($bucket) || (int) $bucket['until'] <= time()) {
            $bucket = ['n' => 0, 'until' => time() + self::WINDOW];
        }

        ++$bucket['n'];
        set_transient($name, $bucket, max(1, (int) $bucket['until'] - time()));

        return (int) $bucket['n'];
    }
}
