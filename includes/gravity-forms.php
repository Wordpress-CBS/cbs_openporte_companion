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

    /** @return array{mode: 'all'|'selected', ids: list<int>} */
    public static function formSettings(): array
    {
        $stored = get_option(self::FORMS_OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'mode' => ($stored['mode'] ?? 'all') === 'selected' ? 'selected' : 'all',
            'ids' => array_values(array_map('intval', (array) ($stored['ids'] ?? []))),
        ];
    }

    private static function isFormEnabled(int $formId): bool
    {
        $settings = self::formSettings();

        return $settings['mode'] === 'all' || in_array($formId, $settings['ids'], true);
    }

    public static function init(): void
    {
        add_action('gform_before_fields', [self::class, 'renderStealthWidget'], 5, 3);
        add_filter('gform_field_validation', [self::class, 'validateOpenPorteField'], 10, 4);
        add_filter('openporte_widget_attrs', [self::class, 'stealthWidgetAttrs'], 10, 4);
        add_action('gform_enqueue_scripts', [self::class, 'enqueueFrontAssets'], 10, 2);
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
     * @param array<string, mixed> $form
     * @param mixed                $field_values
     */
    public static function renderStealthWidget(array $form, int $current_page, $field_values): void
    {
        if (! self::shouldAutoInject($form) || ! self::isLastFormPage($form, $current_page)) {
            return;
        }

        echo self::getWidgetMarkup($form); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses in getWidgetMarkup
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function getWidgetMarkup(array $form): string
    {
        $plugin = OpenPortePlugin::$instance;
        $mode = $plugin->get_integration_gravityforms();

        self::$injectingStealthWidget = self::usesStealthInject($form);

        $widget = wp_kses(
            $plugin->render_widget($mode, true),
            OpenPortePlugin::$html_espace_allowed_tags
        );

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

    /**
     * @param array{is_valid?: bool, message?: string} $result
     * @param mixed                                      $value
     * @param array<string, mixed>                       $form
     * @param GF_Field                                   $field
     *
     * @return array{is_valid?: bool, message?: string}
     */
    public static function validateOpenPorteField(array $result, $value, array $form, $field): array
    {
        if (! self::shouldAutoInject($form) || ! self::isOpenPorteValidationField($form, $field)) {
            return $result;
        }

        if (! class_exists('GFFormDisplay') || ! GFFormDisplay::is_last_page($form)) {
            return $result;
        }

        $submittedFormId = function_exists('rgpost') ? absint(rgpost('gform_submit')) : 0;

        if ($submittedFormId > 0 && $submittedFormId !== (int) $form['id']) {
            return $result;
        }

        $payload = isset($_POST['altcha'])
            ? trim(sanitize_text_field(wp_unslash((string) $_POST['altcha'])))
            : '';

        if (OpenPortePlugin::$instance->verify($payload) !== false) {
            return $result;
        }

        self::markRevealWidget((int) $form['id']);
        $result['is_valid'] = false;
        $result['message'] = self::verificationFailedMessage();

        return $result;
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function isOpenPorteValidationField(array $form, $field): bool
    {
        if (! is_object($field) || ! isset($field->id)) {
            return false;
        }

        $carrierFieldId = self::validationCarrierFieldId($form);

        return $carrierFieldId !== null && (int) $field->id === $carrierFieldId;
    }

    /**
     * Existing form field that carries OpenPorte validation errors (no synthetic fields).
     *
     * @param array<string, mixed> $form
     */
    private static function validationCarrierFieldId(array $form): ?int
    {
        $filtered = apply_filters('cb_openporte_companion_gf_validation_field_id', null, $form);

        if (is_int($filtered) && $filtered > 0) {
            return $filtered;
        }

        if (empty($form['fields']) || ! is_array($form['fields'])) {
            return null;
        }

        $lastPage = class_exists('GFCommon') ? (int) GFCommon::get_max_page_number($form) : 1;
        $fallbackId = null;

        foreach ($form['fields'] as $formField) {
            if (! is_object($formField) || ! isset($formField->id, $formField->type)) {
                continue;
            }

            if (isset($formField->pageNumber) && (int) $formField->pageNumber !== $lastPage) {
                continue;
            }

            if (in_array($formField->type, ['hidden', 'html', 'section', 'page'], true)) {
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
        if (! class_exists('GFCommon')) {
            return true;
        }

        return $current_page === (int) GFCommon::get_max_page_number($form);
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
        if (! class_exists('GFForms') || ! class_exists('OpenPortePlugin')) {
            return false;
        }

        $plugin = OpenPortePlugin::$instance;
        $integration = $plugin->get_integration_gravityforms();

        if (empty($integration)) {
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
