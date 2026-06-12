=== Zoe AI Bot ===
Version: 0.8.1
Requires PHP: 7.4
Tested up to PHP: 8.3

== Changelog ==

= 0.8.1 =
* Added Select All / Deselect All checkbox with live selected-count display on the Index website pages section.

= 0.8.0 =
* Security: API key now stored AES-256-CBC encrypted in the database (encrypted with AUTH_KEY + AUTH_SALT). No more plain text in wp_options.
* Security: Masked key display in settings — shows only first 8 and last 4 characters.
* Security: Hard message length cap (1,000 chars) prevents token-stuffing abuse.
* Security: History array capped at 20 turns on input; each turn capped at 2,000 chars.
* Security: Server path removed from API error messages (no info leakage).
* Security: Feedback admin query now uses wpdb->prepare() throughout.
* wp-config.php is now optional — API key can be managed entirely through the plugin.
* Default answer model updated to gemini-3.1-flash-lite (latest, cheapest 3-series).
* Legacy plain-text keys auto-migrated to encrypted storage on next settings save.

= 0.7.0 =
* Answer feedback: 👍 / 👎 rating buttons under each bot answer.
* New Feedback admin page (satisfaction rate, counts, needs-attention filter).
* New feedback table + /feedback REST endpoint; per-session id for grouping.
* Auto-upgrade creates new tables on existing installs without reactivation.

= 0.6.1 =
* Rebranded to Zoe AI Bot (slug, functions, options, tables, REST namespace, CSS/JS, UI strings).
* Backward-compatible [zcs_ai_chatbot] shortcode alias retained.
* Full plugin header metadata added (URI, text domain, license URI).

= 0.6.0 — Performance + UX overhaul =
SPEED
* Query-embedding cache (transient, 12h): repeated/similar questions skip the
  Gemini embedding round-trip entirely.
* Full-answer cache (transient, 6h) for standalone questions. Cached answers
  return in one round-trip and render instantly (no reveal animation).
* Cache auto-invalidates on every re-index via an index-generation counter
  (zoeaibot_index_gen) baked into the cache key — no stale answers after content
  changes.
* New "Response cache" toggle in settings (on by default).
* Reveal animation is now word-chunked + frame-batched (~3x faster than the old
  12ms/char typewriter) and fully skipped for cached answers.

UI / UX (soft-modern rebuild)
* New rounded, friendly design with gradient accent, animated online status,
  and spring-eased open/close.
* Auto-growing multiline input; send button disables when empty; Enter to send,
  Shift+Enter for newline.
* Suggestion chips, inline lead form with success state, crisp inline SVG icons.
* Mobile: bottom sheet that slides up full-width with safe-area insets;
  16px inputs to prevent iOS zoom.
* Accessibility: prefers-reduced-motion respected (animations + reveal disabled),
  ARIA dialog/labels, visible focus rings.

PERF HYGIENE
* localStorage writes debounced (250ms) instead of on every message.
* Autoscroll batched with requestAnimationFrame (no layout thrash).
* No per-character DOM writes.

= 0.5.0 =
* PHP 7.4–8.x compatibility pass; bug fixes (brand_name in prompt, hiring-intent
  context check, merged option migrations, named hook callbacks).
