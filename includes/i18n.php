<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

function cb_openporte_companion_load_textdomain(): void
{
    load_plugin_textdomain(
        'cb_openporte_companion',
        false,
        dirname(plugin_basename(CB_OPENPORTE_COMPANION_FILE)) . '/languages'
    );
}

/**
 * Align plugin MO files with WPML language codes on multilingual sites.
 */
function cb_openporte_companion_plugin_locale(string $locale, string $domain): string
{
    if ($domain !== 'cb_openporte_companion') {
        return $locale;
    }

    $lang = apply_filters('wpml_current_language', null);

    if (! is_string($lang) || $lang === '') {
        return $locale;
    }

    return match ($lang) {
        'en' => 'en_US',
        'nl' => 'nl_NL',
        default => $locale,
    };
}

/**
 * OpenPorte translates only part of the widget's strings; the rest would show
 * the widget's built-in English (e.g. "Verification expired. Try again." when a
 * stealth widget is revealed after expiry). Fill only the keys OpenPorte leaves
 * empty, so its own translations stay in charge.
 *
 * @param mixed $translations
 *
 * @return mixed
 */
function cb_openporte_companion_widget_translations($translations)
{
    if (! is_array($translations)) {
        return $translations;
    }

    $extra = [
        'ariaLinkLabel' => __('Visit Altcha.org', 'cb_openporte_companion'),
        'expired' => __('Verification expired. Try again.', 'cb_openporte_companion'),
        'loading' => __('Loading...', 'cb_openporte_companion'),
        'reload' => __('Reload', 'cb_openporte_companion'),
        'verificationRequired' => __('Verification required!', 'cb_openporte_companion'),
        'verify' => __('Verify', 'cb_openporte_companion'),
    ];

    foreach ($extra as $key => $value) {
        if (empty($translations[$key])) {
            $translations[$key] = $value;
        }
    }

    return $translations;
}
