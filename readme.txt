=== Code Blauw OpenPorte Companion ===
Contributors: codeblauw
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.5.0
License: GPLv2 or later

Companion for OpenPorte: enables Gravity Forms + Contact Form 7 integrations on activate, auto-injects the OpenPorte widget before the Gravity Forms submit button when no OpenPorte field is on the form, and records verification stats on the Dashboard home widget and under Settings → OpenPorte Stats.

== Installation ==

1. Install and activate OpenPorte from wordpress.org.
2. Upload this folder to wp-content/plugins/cb_openporte_companion and activate.
3. For multi-page Gravity Forms, the widget appears on the final step only (with the submit button).

== Notes ==

* Contact Form 7 uses OpenPorte's built-in injection; this plugin only sets the integration option to ON.
* If a form already has an OpenPorte field in the form editor, auto-inject is skipped for that form.
* Injected widgets are output as the first line inside the form (zero height while hidden) so submit buttons stay on the last line. They appear if verification fails or the widget reports an error. Disable stealth with filter `cb_openporte_companion_gf_stealth`. Choose which forms are protected under Settings → OpenPorte Stats (all forms by default); the filter `cb_openporte_companion_gf_auto_inject` can override this per form.
* Dutch (nl_NL) and English (en_US) translations ship in `languages/`; WPML language codes `nl` and `en` are mapped automatically. Gravity Forms validation uses native field errors (same pattern as the OpenPorte field).
* Multiple Gravity Forms on one page are supported: each form gets its own stealth widget and verify scope; only the form that failed validation reveals its widget.
* OpenPorte validation errors attach to the email field (or first visible field on the last page) using Gravity Forms’ native messages — no extra hidden fields are injected into the form.
