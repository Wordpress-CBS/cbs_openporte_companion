<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Log of failed OpenPorte verifications.
 *
 * Privacy by design (AVG/GDPR): the full IP address is never stored. Each row
 * keeps a masked IP (IPv4 /24, IPv6 /48) for reading and a short keyed hash of
 * the full IP for grouping repeat attempts from one exact source. Rows expire
 * after RETENTION_DAYS and the table is capped at MAX_ROWS.
 */
final class CB_OpenPorte_Companion_Failure_Log
{
    private const DB_VERSION = '1';
    private const DB_VERSION_OPTION = 'cb_openporte_companion_log_db_version';
    private const CRON_HOOK = 'cb_openporte_companion_log_cleanup';
    private const RETENTION_DAYS = 30;
    private const MAX_ROWS = 5000;
    private const MAX_PAYLOAD_BYTES = 8192;

    public const REASON_MISSING = 'missing';
    public const REASON_MALFORMED = 'malformed';
    public const REASON_EXPIRED = 'expired';
    public const REASON_REJECTED = 'rejected';
    public const REASON_REUSED = 'reused';
    public const REASON_RATE_LIMITED = 'rate_limited';

    /** Cloudflare edge ranges (https://www.cloudflare.com/ips/). */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** @var array{surface: string, form_id: int, reason: string}|null */
    private static ?array $context = null;

    private static bool $loggedThisRequest = false;

    public static function init(): void
    {
        self::maybeInstall();

        add_action('openporte_verify_result', [self::class, 'onVerifyResult'], 20, 1);
        add_action(self::CRON_HOOK, [self::class, 'prune']);
        add_action(self::CRON_HOOK, ['CB_OpenPorte_Companion_Guard', 'pruneTokens']);

        if (! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'cb_openporte_failures';
    }

    private static function maybeInstall(): void
    {
        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            surface varchar(64) NOT NULL DEFAULT '',
            form_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reason varchar(16) NOT NULL DEFAULT '',
            ip_masked varchar(45) NOT NULL DEFAULT '',
            ip_hash char(16) NOT NULL DEFAULT '',
            user_agent varchar(255) NOT NULL DEFAULT '',
            url varchar(191) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY ip_hash (ip_hash)
        ) {$charset};");

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
    }

    /**
     * Called by integrations right before they verify, so a failure can be
     * logged with the form and the reason. Cleared again with clearContext().
     */
    public static function setContext(string $surface, int $formId, string $payload): void
    {
        self::$context = [
            'surface' => $surface,
            'form_id' => $formId,
            'reason' => self::classify($payload),
        ];
    }

    public static function clearContext(): void
    {
        self::$context = null;
    }

    /**
     * Best-effort reason, decided from the token itself without OpenPorte
     * internals. "rejected" covers a wrong solution, a forged signature and a
     * token that was already used (replay).
     */
    public static function classify(string $payload): string
    {
        if ($payload === '') {
            return self::REASON_MISSING;
        }

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            return self::REASON_MALFORMED;
        }

        $json = base64_decode($payload, true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! isset($data['salt']) || ! is_string($data['salt'])) {
            return self::REASON_MALFORMED;
        }

        $query = (string) wp_parse_url($data['salt'], PHP_URL_QUERY);
        parse_str($query, $params);
        $expires = isset($params['expires']) && is_scalar($params['expires']) ? (int) $params['expires'] : 0;

        if ($expires > 0 && $expires < time()) {
            return self::REASON_EXPIRED;
        }

        return self::REASON_REJECTED;
    }

    /** @param mixed $passed */
    public static function onVerifyResult($passed): void
    {
        // OpenPorte can emit the result more than once per request (memo hits).
        if ($passed) {
            return;
        }

        // Without context (CF7, login, ...): name the integration hook that called verify().
        self::record(self::$context ?? [
            'surface' => self::outerHook(),
            'form_id' => 0,
            'reason' => self::REASON_REJECTED,
        ]);
    }

    /**
     * Log one failed attempt (at most one per request).
     *
     * @param array{surface: string, form_id: int, reason: string} $context
     */
    public static function record(array $context): void
    {
        if (self::$loggedThisRequest || ! (bool) apply_filters('cb_openporte_companion_log_failures', true)) {
            return;
        }

        self::$loggedThisRequest = true;

        $ip = self::clientIp();

        global $wpdb;
        $wpdb->insert(self::table(), [
            'created_at' => current_time('mysql', true),
            'surface' => substr($context['surface'], 0, 64),
            'form_id' => $context['form_id'],
            'reason' => $context['reason'],
            'ip_masked' => $ip !== null ? self::maskIp($ip) : '',
            'ip_hash' => $ip !== null ? self::hashIp($ip) : '',
            'user_agent' => self::userAgent(),
            'url' => self::requestPath(),
        ], ['%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s']);

        // Cheap opportunistic pruning on top of the daily cron.
        if (wp_rand(1, 50) === 1) {
            self::prune();
        }
    }

    private static function outerHook(): string
    {
        global $wp_current_filter;

        $stack = is_array($wp_current_filter) ? $wp_current_filter : [];
        $stack = array_values(array_filter($stack, static fn ($hook): bool => $hook !== 'openporte_verify_result'));

        return $stack !== [] ? (string) end($stack) : 'other';
    }

    public static function prune(): void
    {
        global $wpdb;
        $table = self::table();

        $days = max(1, (int) apply_filters('cb_openporte_companion_log_retention_days', self::RETENTION_DAYS));
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s", $cutoff)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $maxRows = max(100, (int) apply_filters('cb_openporte_companion_log_max_rows', self::MAX_ROWS));
        $threshold = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", $maxRows)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if ($threshold !== null) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id <= %d", (int) $threshold)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    public static function clear(): void
    {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * REMOTE_ADDR by default. Behind a proxy/CDN, return the real client IP via
     * the `cb_openporte_companion_client_ip` filter — only from a header your
     * proxy sets, never a bare X-Forwarded-For (clients can spoof it).
     */
    public static function clientIp(): ?string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) wp_unslash($_SERVER['REMOTE_ADDR'])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below

        // Behind Cloudflare, trust CF-Connecting-IP only when the request really
        // comes from a Cloudflare edge address (otherwise anyone could spoof it).
        if (isset($_SERVER['HTTP_CF_CONNECTING_IP']) && self::isCloudflare($ip)) {
            $cf = trim((string) wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below

            if (filter_var($cf, FILTER_VALIDATE_IP) !== false) {
                $ip = $cf;
            }
        }

        $ip = (string) apply_filters('cb_openporte_companion_client_ip', $ip);
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    public static function isCloudflare(string $ip): bool
    {
        foreach ((array) apply_filters('cb_openporte_companion_cloudflare_ranges', self::CLOUDFLARE_RANGES) as $range) {
            if (self::ipInRange($ip, (string) $range)) {
                return true;
            }
        }

        return false;
    }

    public static function ipInRange(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton((string) $subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = chr((0xFF << (8 - $rest)) & 0xFF);

        return (substr($ipBin, $bytes, 1) & $mask) === (substr($subnetBin, $bytes, 1) & $mask);
    }

    public static function maskIp(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return '';
        }

        if (strlen($packed) === 4) {
            $packed = substr($packed, 0, 3) . "\0";
        } else {
            $packed = substr($packed, 0, 6) . str_repeat("\0", 10);
        }

        return (string) inet_ntop($packed);
    }

    /** Keyed with a site secret so the hash can't be reversed with a rainbow table of all IPv4s. */
    public static function hashIp(string $ip): string
    {
        return substr(hash_hmac('sha256', $ip, wp_salt('auth') . 'cb_openporte_companion'), 0, 16);
    }

    private static function userAgent(): string
    {
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])) : '';

        return mb_substr($ua, 0, 255);
    }

    private static function requestPath(): string
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path only, sanitized below
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);

        return mb_substr(sanitize_text_field($path), 0, 191);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        $table = self::table();

        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit), ARRAY_A) ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Sources with the most failures in the last $days days.
     *
     * @return list<array<string, mixed>>
     */
    public static function topSources(int $days = 7, int $limit = 10): array
    {
        global $wpdb;
        $table = self::table();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        return $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            "SELECT ip_hash, MAX(ip_masked) AS ip_masked, COUNT(*) AS attempts, MAX(created_at) AS last_seen,
                    SUBSTRING_INDEX(GROUP_CONCAT(user_agent ORDER BY id DESC SEPARATOR '\n'), '\n', 1) AS last_user_agent
             FROM {$table}
             WHERE created_at >= %s AND ip_hash <> ''
             GROUP BY ip_hash
             ORDER BY attempts DESC, last_seen DESC
             LIMIT %d",
            $cutoff,
            $limit
        ), ARRAY_A) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function topUserAgents(int $days = 7, int $limit = 10): array
    {
        global $wpdb;
        $table = self::table();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        return $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            "SELECT user_agent, COUNT(*) AS attempts, COUNT(DISTINCT ip_hash) AS sources
             FROM {$table}
             WHERE created_at >= %s
             GROUP BY user_agent
             ORDER BY attempts DESC
             LIMIT %d",
            $cutoff,
            $limit
        ), ARRAY_A) ?: [];
    }

    /** Readable name for a surface; integration hook names are shown as-is. */
    public static function surfaceLabel(string $surface): string
    {
        switch ($surface) {
            case 'gravityforms':
                return 'Gravity Forms';
            case 'other':
            case '':
                return __('Other', 'cb_openporte_companion');
            default:
                return $surface;
        }
    }

    public static function reasonLabel(string $reason): string
    {
        switch ($reason) {
            case self::REASON_MISSING:
                return __('No token', 'cb_openporte_companion');
            case self::REASON_MALFORMED:
                return __('Malformed token', 'cb_openporte_companion');
            case self::REASON_EXPIRED:
                return __('Expired token', 'cb_openporte_companion');
            case self::REASON_REUSED:
                return __('Token already used', 'cb_openporte_companion');
            case self::REASON_RATE_LIMITED:
                return __('Too many attempts from this IP', 'cb_openporte_companion');
            case 'email_disposable':
                return __('Email: disposable address', 'cb_openporte_companion');
            case 'email_no_mx':
                return __('Email: domain cannot receive mail', 'cb_openporte_companion');
            case 'email_tld':
                return __('Email: blocked domain extension', 'cb_openporte_companion');
            case 'email_blocked':
                return __('Email: on blocklist', 'cb_openporte_companion');
            case 'email_typo':
                return __('Email: typo in domain', 'cb_openporte_companion');
            default:
                if (class_exists('CB_OpenPorte_Companion_Content_Filter')) {
                    $label = CB_OpenPorte_Companion_Content_Filter::reasonLabel($reason);

                    if ($label !== null) {
                        return $label;
                    }
                }

                return __('Rejected (invalid or reused)', 'cb_openporte_companion');
        }
    }
}
