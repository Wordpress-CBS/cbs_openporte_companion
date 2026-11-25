<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Rejects email addresses that real visitors rarely use but spammers do:
 * disposable/throwaway providers, domains that can't receive mail, heavily
 * abused TLDs, common typo domains and an admin-managed blocklist.
 *
 * Runs on Gravity Forms email fields of the forms protected by this plugin.
 */
final class CB_OpenPorte_Companion_Email_Check
{
    public const OPTION_KEY = 'cb_openporte_companion_email_check';

    /** Source: https://github.com/disposable-email-domains/disposable-email-domains (CC0). */
    private const DISPOSABLE_FILE = 'data/disposable-domains.txt';

    /** TLDs dominated by spam/abuse (Spamhaus / Interisle reports). Editable in admin. */
    public const DEFAULT_BLOCKED_TLDS = [
        'top', 'click', 'icu', 'buzz', 'monster', 'rest', 'cfd', 'sbs', 'bond', 'cyou',
        'quest', 'lol', 'tk', 'ml', 'ga', 'cf', 'gq', 'zip', 'mov', 'country', 'kim',
        'date', 'loan', 'men', 'party', 'review', 'stream', 'trade', 'win', 'download',
        'racing', 'science', 'accountant', 'faith', 'cricket', 'bid', 'webcam',
    ];

    /** Typo domain => intended domain (global + NL, ZA and UK providers). */
    private const TYPOS = [
        'gmial.com' => 'gmail.com', 'gmal.com' => 'gmail.com', 'gmai.com' => 'gmail.com',
        'gamil.com' => 'gmail.com', 'gnail.com' => 'gmail.com', 'gmaill.com' => 'gmail.com',
        'gmail.co' => 'gmail.com', 'gmail.con' => 'gmail.com', 'gmail.cm' => 'gmail.com',
        'gmail.om' => 'gmail.com', 'gmail.nl' => 'gmail.com', 'gmail.co.za' => 'gmail.com',
        'gmail.co.uk' => 'gmail.com', 'googlemail.con' => 'googlemail.com',
        'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 'hotmai.com' => 'hotmail.com',
        'hotmail.con' => 'hotmail.com', 'hotmail.co' => 'hotmail.com', 'hotmil.com' => 'hotmail.com',
        'hotmial.nl' => 'hotmail.nl', 'hotmal.nl' => 'hotmail.nl', 'hotmai.nl' => 'hotmail.nl',
        'hotmial.co.uk' => 'hotmail.co.uk',
        'outlok.com' => 'outlook.com', 'outllok.com' => 'outlook.com', 'outlook.con' => 'outlook.com',
        'outloo.com' => 'outlook.com', 'outlookk.com' => 'outlook.com', 'outlok.nl' => 'outlook.nl',
        'yahooo.com' => 'yahoo.com', 'yaho.com' => 'yahoo.com', 'yahoo.con' => 'yahoo.com',
        'yhoo.com' => 'yahoo.com', 'yahoo.co' => 'yahoo.com',
        'iclod.com' => 'icloud.com', 'icoud.com' => 'icloud.com', 'icloud.con' => 'icloud.com',
        'icould.com' => 'icloud.com', 'iclound.com' => 'icloud.com',
        'live.con' => 'live.com', 'live.nll' => 'live.nl',
        'zigo.nl' => 'ziggo.nl', 'ziggo.com' => 'ziggo.nl', 'zigg.nl' => 'ziggo.nl',
        'kpnmial.nl' => 'kpnmail.nl', 'kpnmal.nl' => 'kpnmail.nl', 'kpnmail.com' => 'kpnmail.nl',
        'hetnet.com' => 'hetnet.nl', 'xs4al.nl' => 'xs4all.nl', 'xsall.nl' => 'xs4all.nl',
        'planet.com' => 'planet.nl', 'telfort.com' => 'telfort.nl',
        'mweb.co.zz' => 'mweb.co.za', 'mweb.com' => 'mweb.co.za', 'mweb.za' => 'mweb.co.za',
        'telkomsa.com' => 'telkomsa.net', 'telkomsa.ne' => 'telkomsa.net',
        'vodamail.com' => 'vodamail.co.za', 'webmail.co.zz' => 'webmail.co.za',
        'btinternet.co.uk' => 'btinternet.com', 'btinternt.com' => 'btinternet.com',
        'sky.con' => 'sky.com', 'virginmedia.co.uk' => 'virginmedia.com',
    ];

    /** @var array<string, true>|null */
    private static ?array $disposable = null;

    public static function init(): void
    {
        add_filter('gform_field_validation', [self::class, 'validateEmailField'], 15, 4);
    }

    /**
     * @return array{disposable: bool, mx: bool, typos: bool, tlds: list<string>, blocked: list<string>, allowed: list<string>}
     */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'disposable' => (bool) ($stored['disposable'] ?? true),
            'mx' => (bool) ($stored['mx'] ?? true),
            'typos' => (bool) ($stored['typos'] ?? true),
            'tlds' => self::cleanList($stored['tlds'] ?? self::DEFAULT_BLOCKED_TLDS),
            'blocked' => self::cleanList($stored['blocked'] ?? []),
            'allowed' => self::cleanList($stored['allowed'] ?? []),
        ];
    }

    /**
     * @param mixed $list Array or newline/comma separated string.
     *
     * @return list<string>
     */
    public static function cleanList($list): array
    {
        if (is_string($list)) {
            $list = preg_split('/[\s,;]+/', $list) ?: [];
        }

        $clean = [];

        foreach ((array) $list as $item) {
            $item = strtolower(trim((string) $item));
            $item = ltrim($item, '.@*');

            if ($item !== '' && preg_match('/^[a-z0-9.@_+-]+$/', $item)) {
                $clean[$item] = true;
            }
        }

        return array_keys($clean);
    }

    /**
     * @param array{is_valid?: bool, message?: string} $result
     * @param mixed                                      $value
     * @param array<string, mixed>                       $form
     * @param GF_Field                                   $field
     *
     * @return array{is_valid?: bool, message?: string}
     */
    public static function validateEmailField(array $result, $value, array $form, $field): array
    {
        if (empty($result['is_valid']) || ! is_object($field) || ($field->type ?? '') !== 'email') {
            return $result;
        }

        if (! CB_OpenPorte_Companion_Gravity_Forms::isFormEnabled((int) $form['id'])
            || ! (bool) apply_filters('cb_openporte_companion_email_check', true, $form, $field)) {
            return $result;
        }

        // With "confirm email" enabled GF passes [email, confirmation].
        $email = is_array($value) ? (string) reset($value) : (string) $value;
        $email = trim($email);

        if ($email === '') {
            return $result;
        }

        $verdict = self::check($email);

        if ($verdict === null) {
            return $result;
        }

        CB_OpenPorte_Companion_Failure_Log::record([
            'surface' => CB_OpenPorte_Companion_Gravity_Forms::SURFACE,
            'form_id' => (int) $form['id'],
            'reason' => $verdict['reason'],
        ]);

        // Typos are honest mistakes; everything else counts towards the IP's failure limit.
        if ($verdict['reason'] !== 'email_typo') {
            CB_OpenPorte_Companion_Guard::recordFailure();
        }

        // Spam mode (last page only): store the entry as spam instead of showing an error.
        // Typos stay visible errors: those are honest visitors.
        if ($verdict['reason'] !== 'email_typo'
            && class_exists('GFFormDisplay') && GFFormDisplay::is_last_page($form)
            && CB_OpenPorte_Companion_Gravity_Forms::flagAsSpam((int) $form['id'], sprintf(
                /* translators: %s: reason label */
                __('Email check failed (%s)', 'cb_openporte_companion'),
                CB_OpenPorte_Companion_Failure_Log::reasonLabel($verdict['reason'])
            ))) {
            return $result;
        }

        $result['is_valid'] = false;
        $result['message'] = $verdict['message'];

        return $result;
    }

    /**
     * @return array{reason: string, message: string}|null Null when the address is fine.
     */
    public static function check(string $email): ?array
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false) {
            return null; // Format errors are GF's job.
        }

        $domain = rtrim(substr($email, $at + 1), '.');

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $domain = is_string($ascii) && $ascii !== '' ? strtolower($ascii) : $domain;
        }

        $settings = self::settings();

        if (self::matchesList($email, $domain, $settings['allowed'])) {
            return null;
        }

        $invalid = self::invalidMessage();

        if (self::matchesList($email, $domain, $settings['blocked'])) {
            return ['reason' => 'email_blocked', 'message' => $invalid];
        }

        if ($settings['typos'] && isset(self::TYPOS[$domain])) {
            return [
                'reason' => 'email_typo',
                'message' => sprintf(
                    /* translators: %s: suggested email address */
                    __('Did you mean %s?', 'cb_openporte_companion'),
                    substr($email, 0, $at + 1) . self::TYPOS[$domain]
                ),
            ];
        }

        $tld = (string) substr((string) strrchr('.' . $domain, '.'), 1);

        if (in_array($tld, $settings['tlds'], true)) {
            return ['reason' => 'email_tld', 'message' => $invalid];
        }

        if ($settings['disposable'] && self::isDisposable($domain)) {
            return ['reason' => 'email_disposable', 'message' => $invalid];
        }

        if ($settings['mx'] && ! self::canReceiveMail($domain)) {
            return ['reason' => 'email_no_mx', 'message' => $invalid];
        }

        return null;
    }

    public static function invalidMessage(): string
    {
        return __('Please use a valid, permanent email address.', 'cb_openporte_companion');
    }

    /**
     * Entries may be a full address or a domain; a domain also matches its subdomains.
     *
     * @param list<string> $list
     */
    private static function matchesList(string $email, string $domain, array $list): bool
    {
        foreach ($list as $entry) {
            if (str_contains($entry, '@')) {
                if ($entry === $email) {
                    return true;
                }
            } elseif ($domain === $entry || str_ends_with($domain, '.' . $entry)) {
                return true;
            }
        }

        return false;
    }

    public static function isDisposable(string $domain): bool
    {
        if (self::$disposable === null) {
            $file = CB_OPENPORTE_COMPANION_PATH . self::DISPOSABLE_FILE;
            $lines = is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
            $extra = (array) apply_filters('cb_openporte_companion_disposable_domains', []);
            self::$disposable = array_fill_keys(array_map('strtolower', array_merge($lines ?: [], $extra)), true);
        }

        // Check the domain and each parent (mail.foo.mailinator.com → mailinator.com).
        $parts = explode('.', $domain);

        while (count($parts) >= 2) {
            if (isset(self::$disposable[implode('.', $parts)])) {
                return true;
            }

            array_shift($parts);
        }

        return false;
    }

    /**
     * True when the domain has a mail server (MX), or an A/AAAA record as the
     * RFC 5321 fallback. A "null MX" (RFC 7505) means the domain refuses mail.
     * Lookup failures fail open; results are cached.
     */
    public static function canReceiveMail(string $domain): bool
    {
        if (! function_exists('dns_get_record')) {
            return true;
        }

        $cacheKey = 'cbop_mx_' . md5($domain);
        $cached = get_transient($cacheKey);

        if ($cached === 'yes' || $cached === 'no') {
            return $cached === 'yes';
        }

        $mx = @dns_get_record($domain, DNS_MX); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ($mx === false) {
            return true; // Resolver error: don't punish the visitor, don't cache.
        }

        if ($mx !== []) {
            $targets = array_map(static fn (array $r): string => rtrim((string) ($r['target'] ?? ''), '.'), $mx);
            $ok = array_filter($targets, static fn (string $t): bool => $t !== '') !== [];
        } else {
            $a = @dns_get_record($domain, DNS_A | DNS_AAAA); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

            if ($a === false) {
                return true;
            }

            $ok = $a !== [];
        }

        set_transient($cacheKey, $ok ? 'yes' : 'no', $ok ? DAY_IN_SECONDS : HOUR_IN_SECONDS);

        return $ok;
    }
}
