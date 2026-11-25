=== Code Blauw OpenPorte Companion ===
Contributors: codeblauw
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.6.0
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
* OpenPorte compatibility: requires OpenPorte 1.27.0+ (tested up to 1.30.1). All calls into OpenPorte internals go through `includes/openporte.php`. If a future OpenPorte release removes something the companion relies on, Gravity Forms auto-protection switches itself off (forms keep working) and an admin notice lists what is missing. A softer notice on the Plugins screen flags OpenPorte versions newer than the tested one.
* Submissions are verified with the OpenPorte surface `gravityforms`, and each solved token is accepted once on those forms (OpenPorte's site-wide default is 5). Gravity Forms re-renders a fresh widget after every failed submit, so visitors never need a second use. Override with filter `cb_openporte_companion_gf_replay_limit`.

* Failed verifications are logged (table `{prefix}cb_openporte_failures`): time, surface/form, reason (no token, malformed, expired, rejected = invalid or reused), masked IP (IPv4 /24, IPv6 /48), a keyed pseudonymous hash of the full IP for grouping, user agent and page path. The full IP is never stored. Rows are deleted after 30 days and capped at 5000. Shown under Settings → OpenPorte Stats (top sources, top user agents, recent failures). A suggested privacy-policy paragraph is added under Settings → Privacy. Filters: `cb_openporte_companion_log_failures` (bool), `cb_openporte_companion_log_retention_days`, `cb_openporte_companion_log_max_rows`.
* Behind Cloudflare or another proxy, REMOTE_ADDR is the proxy. Return the real visitor IP via `cb_openporte_companion_client_ip`, reading only a header your proxy sets and only when the request really comes from that proxy, e.g. `add_filter('cb_openporte_companion_client_ip', fn ($ip) => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip);` (only safe if the origin accepts traffic from Cloudflare alone).

* Verification runs once per submission in `gform_validation` (form level), so it also covers forms where the error field is hidden by conditional logic or the last page has no input (e.g. a review page). The error is shown on the first visible field of the last page (email preferred), otherwise above the form.
* Strict single use: after OpenPorte accepts a token, the companion claims it in `{prefix}cb_openporte_used_tokens` (unique key on the token signature). Concurrent replays of one token can't both succeed, even where OpenPorte's own replay counter fails open.
* Rate limits per visitor IP (all protected forms together): 5 accepted submissions per 10 minutes; 20 failed attempts in 10 minutes blocks the IP for 1 hour. Filters: `cb_openporte_companion_rate_limit` (bool), `cb_openporte_companion_max_submissions`, `cb_openporte_companion_max_failures`, `cb_openporte_companion_block_duration`. Private/reserved IPs (localhost, 10.x, 192.168.x …) are never limited, because that means an unconfigured proxy and every visitor would share one bucket; allow with `cb_openporte_companion_rate_limit_private_ips`.
* Visitor IP: REMOTE_ADDR, or CF-Connecting-IP when the request comes from a Cloudflare edge address (ranges built in, filter `cb_openporte_companion_cloudflare_ranges`). For other proxies use `cb_openporte_companion_client_ip`.

* Email check (Gravity Forms email fields on protected forms, Settings → OpenPorte Stats → Email check): blocks disposable providers (`data/disposable-domains.txt`, from github.com/disposable-email-domains, CC0: refresh it with each release), domains without a mail server (MX / A record, null MX; cached, fails open on DNS errors), abuse-heavy TLDs (editable list), and an admin blocklist; suggests corrections for common typo domains (global, NL, ZA, UK providers). An allowlist skips all checks. Rejections are logged; all but typos count towards the IP's failure limit. Filters: `cb_openporte_companion_email_check` (per form/field), `cb_openporte_companion_disposable_domains`.

* Content filter (opt-in, off by default; Settings → OpenPorte Stats → Content filter): checks text, textarea and name fields of protected forms for too many links (default max 2 per field; http(s):// and www. addresses, also inside HTML/BBCode), blocked words/phrases (whole words, not case-sensitive) and scripts the visitors don't write in (Cyrillic and CJK pre-ticked, Arabic optional). Website and email fields are not checked. Rejections are logged and count towards the IP's failure limit. Filter: `cb_openporte_companion_content_filter` (per form).

* Site hardening (Settings → OpenPorte Stats → Site hardening; runs even without OpenPorte): block XML-RPC incl. pingbacks (on), hide usernames: ?author=N, public REST user list, user sitemap, username-revealing login errors (on), limit failed logins: 5 per IP per 15 min → 15 min lockout (on; filters `cb_openporte_companion_login_max_failures`, `cb_openporte_companion_login_lockout`), close comments site-wide (off, opt-in). Turn XML-RPC blocking off if the site uses the WordPress app or Jetpack.

== Changelog ==

= 1.6.0 =
* Fix: widget was never injected (the `gform_before_fields` hook does not exist); now appended inside the form via `gform_form_tag`.
* Fix: fatal error on every protected Gravity Forms submission (`GFCommon::get_max_page_number()` does not exist; now `GFFormDisplay`).
* New: OpenPorte compatibility check + adapter (`includes/openporte.php`); GF protection disables itself with an admin notice instead of breaking.
* New: one use per solved token on Gravity Forms; verification passes the `gravityforms` surface.
* Fix: multi-page AJAX forms (e.g. donation flows) got no working widget on the last page, because OpenPorte's widget script only loads when a widget is rendered; the companion now loads it for every protected form.
* Security: verification moved to form level (`gform_validation`); conditional logic or a last page without inputs no longer skips the check.
* Security: strict single-use tokens (atomic claim), closing concurrent-replay acceptance.
* Security: per-IP rate limits for submissions and failures, Cloudflare-aware IP detection.
* New: site hardening (XML-RPC, username enumeration, login throttling, optional comment closing).
* New: opt-in content filter (links, blocked words, scripts).
* New: email check (disposable providers, no mail server, abuse TLDs, typo suggestions, block/allow lists).
* New: failure log with masked IP, pseudonymous source hash, user agent and reason; admin overview and privacy-policy text.
* New: `Requires Plugins: openporte` header.
