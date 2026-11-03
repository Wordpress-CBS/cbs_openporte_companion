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
