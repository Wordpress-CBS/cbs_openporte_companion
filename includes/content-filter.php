<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Opt-in, deliberately simple content filter for the text fields of protected
 * Gravity Forms: too many links, blocked words and scripts the site's
 * visitors don't write in. Off until enabled under Settings → OpenPorte Stats.
 */
final class CB_OpenPorte_Companion_Content_Filter
{
    public const OPTION_KEY = 'cb_openporte_companion_content_filter';

    /** Unicode script => regex. */
    private const SCRIPTS = [
        'cyrillic' => '/\p{Cyrillic}/u',
        'cjk' => '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u',
        'arabic' => '/\p{Arabic}/u',
    ];

    /** Field types that hold free text worth checking. */
    private const TEXT_TYPES = ['text', 'textarea', 'name', 'post_title', 'post_content', 'post_excerpt'];

    public static function init(): void
    {
        add_filter('gform_validation', [self::class, 'validate'], 25, 2);
    }

    /**
     * @return array{enabled: bool, max_links: int, words: list<string>, scripts: list<string>}
     */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];
        $scripts = array_values(array_intersect((array) ($stored['scripts'] ?? ['cyrillic', 'cjk']), array_keys(self::SCRIPTS)));

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'max_links' => max(0, (int) ($stored['max_links'] ?? 2)),
            'words' => self::cleanWords($stored['words'] ?? []),
            'scripts' => $scripts,
        ];
    }

    /** @return list<string> */
    public static function scriptKeys(): array
    {
        return array_keys(self::SCRIPTS);
    }

    /**
     * @param mixed $words Array or one word/phrase per line.
     *
     * @return list<string>
     */
    public static function cleanWords($words): array
    {
        if (is_string($words)) {
            $words = preg_split('/\R/u', $words) ?: [];
        }

        $clean = [];

        foreach ((array) $words as $word) {
            $word = mb_strtolower(trim(wp_strip_all_tags((string) $word)));

            if ($word !== '') {
                $clean[$word] = true;
            }
        }

        return array_keys($clean);
    }

    /**
     * @param array{is_valid: bool, form: array<string, mixed>} $validation
     * @param mixed                                             $context
     *
     * @return array{is_valid: bool, form: array<string, mixed>}
     */
    public static function validate(array $validation, $context = ''): array
    {
        $settings = self::settings();
        $form = $validation['form'];

        if (! $settings['enabled']
            || ! CB_OpenPorte_Companion_Gravity_Forms::isFormEnabled((int) $form['id'])
            || ! (bool) apply_filters('cb_openporte_companion_content_filter', true, $form)) {
            return $validation;
        }

        if (! class_exists('GFFormDisplay') || ! GFFormDisplay::is_last_page($form) || empty($form['fields'])) {
            return $validation;
        }

        $failedReason = null;

        foreach ($form['fields'] as $field) {
            if (! is_object($field) || ! in_array($field->type ?? '', self::TEXT_TYPES, true) || ! empty($field->failed_validation)) {
                continue;
            }

            if (class_exists('GFFormsModel') && GFFormsModel::is_field_hidden($form, $field, [])) {
                continue;
            }

            $verdict = self::check(self::fieldText($field), $settings);

            if ($verdict === null) {
                continue;
            }

            $failedReason ??= $verdict['reason'];

            // Spam mode: leave the field valid; the entry is stored as spam below.
            if (CB_OpenPorte_Companion_Gravity_Forms::spamMode()) {
                continue;
            }

            $field->failed_validation = true;
            $field->validation_message = $verdict['message'];
            $validation['is_valid'] = false;
        }

        if ($failedReason !== null) {
            CB_OpenPorte_Companion_Failure_Log::record([
                'surface' => CB_OpenPorte_Companion_Gravity_Forms::SURFACE,
                'form_id' => (int) $form['id'],
                'reason' => $failedReason,
            ]);
            CB_OpenPorte_Companion_Guard::recordFailure();
            CB_OpenPorte_Companion_Gravity_Forms::flagAsSpam((int) $form['id'], sprintf(
                /* translators: %s: reason label */
                __('Content filter (%s)', 'cb_openporte_companion'),
                CB_OpenPorte_Companion_Failure_Log::reasonLabel($failedReason)
            ));
        }

        $validation['form'] = $form;

        return $validation;
    }

    /** All submitted text of a field, including multi-input fields like Name. */
    private static function fieldText($field): string
    {
        $parts = [];
        $inputs = is_array($field->inputs ?? null) ? $field->inputs : [];

        if ($inputs === []) {
            $parts[] = rgpost('input_' . $field->id);
        } else {
            foreach ($inputs as $input) {
                $parts[] = rgpost('input_' . str_replace('.', '_', (string) $input['id']));
            }
        }

        $parts = array_map(static fn ($p): string => is_scalar($p) ? (string) $p : '', $parts);

        return trim(implode(' ', $parts));
    }

    /**
     * @param array{enabled: bool, max_links: int, words: list<string>, scripts: list<string>} $settings
     *
     * @return array{reason: string, message: string}|null
     */
    public static function check(string $text, array $settings): ?array
    {
        if ($text === '') {
            return null;
        }

        $generic = __('Your message contains content that is not allowed.', 'cb_openporte_companion');

        foreach ($settings['scripts'] as $script) {
            if (isset(self::SCRIPTS[$script]) && preg_match(self::SCRIPTS[$script], $text)) {
                return ['reason' => 'content_script', 'message' => $generic];
            }
        }

        if (self::countLinks($text) > $settings['max_links']) {
            return [
                'reason' => 'content_links',
                'message' => $settings['max_links'] === 0
                    ? __('Please remove the links from your message.', 'cb_openporte_companion')
                    : sprintf(
                        /* translators: %d: maximum number of links */
                        _n('Please use at most %d link in your message.', 'Please use at most %d links in your message.', $settings['max_links'], 'cb_openporte_companion'),
                        $settings['max_links']
                    ),
            ];
        }

        $lower = mb_strtolower($text);

        foreach ($settings['words'] as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $lower)) {
                return ['reason' => 'content_words', 'message' => $generic];
            }
        }

        return null;
    }

    /**
     * Each http(s):// or www. address counts once — including the ones inside
     * HTML <a href="…"> and BBCode [url=…], so those aren't double counted.
     */
    public static function countLinks(string $text): int
    {
        return (int) preg_match_all('~(?:https?://|\bwww\.)[^\s<>"\'\[\]]+~iu', $text);
    }

    public static function reasonLabel(string $reason): ?string
    {
        switch ($reason) {
            case 'content_links':
                return __('Content: too many links', 'cb_openporte_companion');
            case 'content_words':
                return __('Content: blocked word', 'cb_openporte_companion');
            case 'content_script':
                return __('Content: blocked script/alphabet', 'cb_openporte_companion');
            default:
                return null;
        }
    }
}
