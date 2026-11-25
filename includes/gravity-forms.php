<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class CB_OpenPorte_Companion_Gravity_Forms
{
    /** @var array<int, true> Form IDs that should show the widget after a failed verify. */
    private static array $revealCaptchaWidgetFormIds = [];

    private static bool $injectingStealthWidget = false;

    public const FORMS_OPTION_KEY = 'cb_openporte_companion_gf_forms';

    /** @var array<int, string> Form ID => reason, for submissions to store as spam instead of rejecting. */
    private static array $spamFlags = [];

    /** @return array{mode: 'all'|'selected', ids: list<int>, spam_mode: bool} */
    public static function formSettings(): array
    {
        $stored = get_option(self::FORMS_OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'mode' => ($stored['mode'] ?? 'all') === 'selected' ? 'selected' : 'all',
            'ids' => array_values(array_map('intval', (array) ($stored['ids'] ?? []))),
            'spam_mode' => (bool) ($stored['spam_mode'] ?? false),
        ];
    }

    /**
     * Spam mode (opt-in, off by default): a submission that fails a check is saved in Gravity Forms' spam
     * folder (no notifications, no feeds) instead of being rejected, so blocked
     * entries can be reviewed. The visitor sees the normal confirmation.
     */
    public static function spamMode(): bool
    {
        return (bool) apply_filters('cb_openporte_companion_gf_spam_mode', self::formSettings()['spam_mode']);
    }

    /**
     * Flag the current submission as spam when spam mode is on.
     *
     * @return bool True when flagged (the caller should then not reject it).
     */
    public static function flagAsSpam(int $formId, string $reason): bool
    {
        if (! self::spamMode()) {
            return false;
        }

        self::$spamFlags[$formId] ??= $reason;

        return true;
    }

    /**
     * @param mixed                $isSpam
     * @param array<string, mixed> $form
     *
     * @return mixed
     */
    public static function markEntryAsSpam($isSpam, $form = [])
    {
        $formId = is_array($form) ? (int) ($form['id'] ?? 0) : 0;

        if (! isset(self::$spamFlags[$formId])) {
            return $isSpam;
        }

        if (class_exists('GFCommon') && method_exists('GFCommon', 'set_spam_filter')) {
            GFCommon::set_spam_filter($formId, 'OpenPorte Companion', self::$spamFlags[$formId]);
        }

        return true;
    }

    public static function isFormEnabled(int $formId): bool
    {
        $settings = self::formSettings();

        return $settings['mode'] === 'all' || in_array($formId, $settings['ids'], true);
    }

    public static function init(): void
    {
        add_filter('gform_form_tag', [self::class, 'appendStealthWidget'], 10, 2);
        // Form-level, so it runs for every submission — a per-field hook is
        // skipped when that field is hidden by conditional logic.
        add_filter('gform_validation', [self::class, 'validateSubmission'], 20, 2);
        add_filter('gform_entry_is_spam', [self::class, 'markEntryAsSpam'], 10, 2);
        add_filter('gform_validation_message', [self::class, 'validationMessage'], 10, 2);
        add_filter('openporte_widget_attrs', [self::class, 'stealthWidgetAttrs'], 10, 4);
        add_action('gform_enqueue_scripts', [self::class, 'enqueueFrontAssets'], 10, 2);
        add_filter('openporte_replay_limit', [self::class, 'replayLimit'], 10, 3);
    }

    /** OpenPorte surface name for submissions verified by this plugin. */
    public const SURFACE = 'gravityforms';

    /**
     * One use per solved token on Gravity Forms. GF re-renders the form (with a
     * fresh widget) after every failed submit, so legitimate visitors never need
     * a second use; OpenPorte's site-wide default (5) only helps replay bots.
     *
     * @param mixed $limit
     * @param mixed $context
     * @param mixed $surface
     *
     * @return mixed
     */
    public static function replayLimit($limit, $context = '', $surface = '')
    {
        if ($surface !== self::SURFACE) {
            return $limit;
        }

        return (int) apply_filters('cb_openporte_companion_gf_replay_limit', 1);
    }

    public static function verificationFailedMessage(): string
    {
        return __(
            'Could not verify you are not a robot. Please complete the check and try again.',
            'cb_openporte_companion'
        );
    }

    /**
     * @param array<string, mixed> $form
     */
    public static function enqueueFrontAssets(array $form, bool $is_ajax): void
    {
        if (! self::shouldAutoInject($form)) {
            return;
        }

        // Needed even when this page shows no widget yet (multi-page AJAX forms).
        CB_OpenPorte_Companion_OpenPorte::enqueueWidgetAssets();

        if (! self::usesStealthInject($form)) {
            return;
        }

        wp_enqueue_style(
            'cb-openporte-companion-gf-stealth',
            plugins_url('public/gf-stealth.css', CB_OPENPORTE_COMPANION_FILE),
            [],
            CB_OPENPORTE_COMPANION_VERSION
        );

        wp_enqueue_script(
            'cb-openporte-companion-gf-stealth',
            plugins_url('public/gf-stealth.js', CB_OPENPORTE_COMPANION_FILE),
            [],
            CB_OPENPORTE_COMPANION_VERSION,
            true
        );
    }

    /**
     * Appends the widget right after the opening <form> tag, so it is the first
     * element inside the form and its `altcha` input is submitted with it.
     *
     * @param array<string, mixed> $form
     */
    public static function appendStealthWidget(string $formTag, array $form): string
    {
        if (! self::shouldAutoInject($form) || ! self::isLastFormPage($form, self::currentPage($form))) {
            return $formTag;
        }

        return $formTag . self::getWidgetMarkup($form); // kses in getWidgetMarkup
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function getWidgetMarkup(array $form): string
    {
        $mode = CB_OpenPorte_Companion_OpenPorte::gravityFormsMode();

        self::$injectingStealthWidget = self::usesStealthInject($form);

        $widget = CB_OpenPorte_Companion_OpenPorte::renderWidget($mode);

        self::$injectingStealthWidget = false;

        $formId = (int) $form['id'];
        $reveal = self::shouldRevealWidget($formId);
        $classes = 'cb-openporte-companion-gf-widget';

        if ($reveal) {
            $classes .= ' cb-openporte-companion-gf-widget--visible';
        }

        $ariaHidden = $reveal ? 'false' : 'true';

        return '<div class="' . esc_attr($classes) . '" data-form-id="' . esc_attr((string) $formId) . '" aria-hidden="' . esc_attr($ariaHidden) . '">' . $widget . '</div>';
    }

    /**
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>
     */
    public static function stealthWidgetAttrs(array $attrs, $mode, $language, $name): array
    {
        if (! self::$injectingStealthWidget) {
            return $attrs;
        }

        if (empty($attrs['auto'])) {
            $attrs['auto'] = 'onload';
        }

        return $attrs;
    }

    /** @var array<int, string> Form ID => message for failures with no visible field to attach to. */
    private static array $formLevelErrors = [];

    /**
     * @param array{is_valid: bool, form: array<string, mixed>} $validation
     * @param mixed                                             $context
     *
     * @return array{is_valid: bool, form: array<string, mixed>}
     */
    public static function validateSubmission(array $validation, $context = ''): array
    {
        $form = $validation['form'];

        if (! self::shouldAutoInject($form)) {
            return $validation;
        }

        // Next/Previous on a multi-page form creates no entry; check the final submit only.
        if (! class_exists('GFFormDisplay') || ! GFFormDisplay::is_last_page($form)) {
            return $validation;
        }

        $formId = (int) $form['id'];
        $payload = isset($_POST['altcha']) && is_string($_POST['altcha']) // phpcs:ignore WordPress.Security.NonceVerification.Missing
            ? trim(sanitize_text_field(wp_unslash($_POST['altcha']))) // phpcs:ignore WordPress.Security.NonceVerification.Missing
            : '';

        if (CB_OpenPorte_Companion_Guard::isRateLimited()) {
            CB_OpenPorte_Companion_Failure_Log::record([
                'surface' => self::SURFACE,
                'form_id' => $formId,
                'reason' => CB_OpenPorte_Companion_Failure_Log::REASON_RATE_LIMITED,
            ]);

            return self::fail($validation, self::rateLimitedMessage());
        }

        $reason = CB_OpenPorte_Companion_Failure_Log::classify($payload);
        CB_OpenPorte_Companion_Failure_Log::setContext(self::SURFACE, $formId, $payload);
        $verified = CB_OpenPorte_Companion_OpenPorte::verify($payload, self::SURFACE);
        CB_OpenPorte_Companion_Failure_Log::clearContext();

        if ($verified && ! CB_OpenPorte_Companion_Guard::claimToken($payload)) {
            $verified = false;
            $reason = CB_OpenPorte_Companion_Failure_Log::REASON_REUSED;
            CB_OpenPorte_Companion_Failure_Log::record([
                'surface' => self::SURFACE,
                'form_id' => $formId,
                'reason' => CB_OpenPorte_Companion_Failure_Log::REASON_REUSED,
            ]);
        }

        if (! $verified) {
            CB_OpenPorte_Companion_Guard::recordFailure();

            // Volume protection above stays a hard stop; this one is stored for review.
            if (self::flagAsSpam($formId, sprintf(
                /* translators: %s: reason label */
                __('Anti-spam check failed (%s)', 'cb_openporte_companion'),
                CB_OpenPorte_Companion_Failure_Log::reasonLabel($reason)
            ))) {
                return $validation;
            }

            self::markRevealWidget($formId);

            return self::fail($validation, self::verificationFailedMessage());
        }

        if (! empty($validation['is_valid'])) {
            CB_OpenPorte_Companion_Guard::recordSubmission();
        }

        return $validation;
    }

    public static function rateLimitedMessage(): string
    {
        return __('Too many submissions from your connection. Please try again later.', 'cb_openporte_companion');
    }

    /**
     * Mark the submission invalid and show the message on a visible field of
     * the last page (email first); without one, show it above the form.
     *
     * @param array{is_valid: bool, form: array<string, mixed>} $validation
     *
     * @return array{is_valid: bool, form: array<string, mixed>}
     */
    private static function fail(array $validation, string $message): array
    {
        $validation['is_valid'] = false;
        $form = $validation['form'];
        $carrierId = self::validationCarrierFieldId($form);
        $attached = false;

        if ($carrierId !== null) {
            foreach ($form['fields'] as $field) {
                if (is_object($field) && (int) $field->id === $carrierId) {
                    $field->failed_validation = true;
                    $field->validation_message = $message;
                    $attached = true;
                    break;
                }
            }
        }

        if (! $attached) {
            self::$formLevelErrors[(int) $form['id']] = $message;
        }

        $validation['form'] = $form;

        return $validation;
    }

    /**
     * @param string               $message
     * @param array<string, mixed> $form
     */
    public static function validationMessage($message, $form): string
    {
        $formId = is_array($form) ? (int) ($form['id'] ?? 0) : 0;

        if (! isset(self::$formLevelErrors[$formId])) {
            return (string) $message;
        }

        return (string) $message . '<div class="gform_validation_errors cb-openporte-companion-gf-error" role="alert"><p>'
            . esc_html(self::$formLevelErrors[$formId]) . '</p></div>';
    }

    private static function validationCarrierFieldId(array $form): ?int
    {
        $filtered = apply_filters('cb_openporte_companion_gf_validation_field_id', null, $form);

        if (is_int($filtered) && $filtered > 0) {
            return $filtered;
        }

        if (empty($form['fields']) || ! is_array($form['fields'])) {
            return null;
        }

        $lastPage = self::maxPage($form);
        $fallbackId = null;

        foreach ($form['fields'] as $formField) {
            if (! is_object($formField) || ! isset($formField->id, $formField->type)) {
                continue;
            }

            if (isset($formField->pageNumber) && (int) $formField->pageNumber !== $lastPage) {
                continue;
            }

            if (in_array($formField->type, ['hidden', 'html', 'section', 'page', 'captcha', 'altcha'], true)) {
                continue;
            }

            // Only used to place the error message: skip fields the visitor can't see.
            if (! empty($formField->visibility) && $formField->visibility !== 'visible') {
                continue;
            }

            if (class_exists('GFFormsModel') && GFFormsModel::is_field_hidden($form, $formField, [])) {
                continue;
            }

            if ($formField->type === 'email') {
                return (int) $formField->id;
            }

            if ($fallbackId === null) {
                $fallbackId = (int) $formField->id;
            }
        }

        return $fallbackId;
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function isLastFormPage(array $form, int $current_page): bool
    {
        return $current_page >= self::maxPage($form);
    }

    /**
     * GF returns 0 for single-page forms; normalise to 1.
     *
     * @param array<string, mixed> $form
     */
    private static function maxPage(array $form): int
    {
        if (! class_exists('GFFormDisplay') || ! method_exists('GFFormDisplay', 'get_max_page_number')) {
            return 1;
        }

        return max(1, (int) GFFormDisplay::get_max_page_number($form));
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function currentPage(array $form): int
    {
        if (! class_exists('GFFormDisplay') || ! method_exists('GFFormDisplay', 'get_current_page')) {
            return 1;
        }

        return max(1, (int) GFFormDisplay::get_current_page((int) $form['id']));
    }

    private static function shouldRevealWidget(int $formId): bool
    {
        return isset(self::$revealCaptchaWidgetFormIds[$formId]);
    }

    private static function markRevealWidget(int $formId): void
    {
        self::$revealCaptchaWidgetFormIds[$formId] = true;
    }

    private static function shouldAutoInject(array $form): bool
    {
        if (! class_exists('GFForms') || ! CB_OpenPorte_Companion_OpenPorte::isCompatible()) {
            return false;
        }

        if (empty(CB_OpenPorte_Companion_OpenPorte::gravityFormsMode())) {
            return false;
        }

        if (self::formHasOpenPorteField($form)) {
            return false;
        }

        return (bool) apply_filters('cb_openporte_companion_gf_auto_inject', self::isFormEnabled((int) $form['id']), $form);
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function usesStealthInject(array $form): bool
    {
        if (! self::shouldAutoInject($form)) {
            return false;
        }

        return (bool) apply_filters('cb_openporte_companion_gf_stealth', true, $form);
    }

    private static function formHasOpenPorteField(array $form): bool
    {
        if (empty($form['fields']) || ! is_array($form['fields'])) {
            return false;
        }

        foreach ($form['fields'] as $field) {
            if (is_object($field) && isset($field->type) && $field->type === 'altcha') {
                return true;
            }
        }

        return false;
    }
}
