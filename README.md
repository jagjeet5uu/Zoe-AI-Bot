# Zoe AI Bot — AI Chatbot for WordPress with RAG, Lead Capture & Google Gemini

> **An open-source, self-hosted AI chatbot plugin for WordPress.** Zoe AI Bot reads your own website content, answers visitor questions accurately using Retrieval-Augmented Generation (RAG), and captures leads — all from a fast, modern chat widget you fully control.

[![PHP](https://img.shields.io/badge/PHP-7.4%20–%208.3-777bb4.svg)](https://www.php.net/)
[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-21759b.svg)](https://wordpress.org/)
[![License](https://img.shields.io/badge/License-GPLv2-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Version](https://img.shields.io/badge/version-0.6.1-success.svg)](#changelog)

---

## Table of Contents

- [What is Zoe AI Bot?](#what-is-zoe-ai-bot)
- [Why use an AI chatbot on WordPress?](#why-use-an-ai-chatbot-on-wordpress)
- [Key Features](#key-features)
- [How It Works (RAG Architecture)](#how-it-works-rag-architecture)
- [Screenshots](#screenshots)
- [Requirements](#requirements)
- [Installation Guide](#installation-guide)
- [Getting a Free Google Gemini API Key](#getting-a-free-google-gemini-api-key)
- [Configuration & Settings](#configuration--settings)
- [Indexing Your Website Content](#indexing-your-website-content)
- [Lead Capture & CRM Export](#lead-capture--crm-export)
- [Shortcode & Placement](#shortcode--placement)
- [Performance & Caching](#performance--caching)
- [Privacy & Data Handling](#privacy--data-handling)
- [Security](#security)
- [Developer Reference](#developer-reference)
- [Troubleshooting](#troubleshooting)
- [Frequently Asked Questions (FAQ)](#frequently-asked-questions-faq)
- [Roadmap](#roadmap)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

---

## What is Zoe AI Bot?

**Zoe AI Bot is a free, open-source AI chatbot plugin for WordPress** that turns your website's existing content into an intelligent assistant. Instead of giving generic answers like most chatbots, Zoe reads *your* pages, posts, and content, then answers visitor questions grounded in that material — so replies are accurate, on-brand, and never made up.

It uses **Retrieval-Augmented Generation (RAG)** with **Google Gemini** for the language model and semantic embeddings. When a visitor asks a question, Zoe finds the most relevant chunks of your site content and feeds them to the AI as context, dramatically reducing hallucinations.

On top of Q&A, Zoe doubles as a **lead generation tool**: when a visitor shows buying intent, it offers an inline form to capture their name, email, phone, and requirement — and emails you instantly.

**Best for:** small businesses, agencies, SaaS companies, service providers, consultants, and any WordPress site that wants 24/7 automated support and lead capture without monthly SaaS fees.

---

## Why use an AI chatbot on WordPress?

A well-built AI chatbot does three things for a website at once:

1. **Answers questions instantly, 24/7** — visitors get accurate answers about your services, pricing, and process without waiting for email replies.
2. **Captures leads automatically** — turns curious visitors into contacts while their intent is hot.
3. **Reduces support load** — deflects repetitive questions so your team focuses on real conversations.

Unlike hosted chatbot SaaS products that charge per message or per seat, **Zoe AI Bot is self-hosted**: you own the data, you control the costs, and you only pay for the AI API usage (which has a generous free tier). There are no per-conversation fees and no vendor lock-in.

---

## Key Features

| Feature | Description |
|---------|-------------|
| 🤖 **RAG-powered answers** | Semantic search over your own content using vector embeddings — answers are grounded in your site, not invented. |
| 🧠 **Google Gemini integration** | Uses `gemini-2.5-flash` for answers and `gemini-embedding-001` for search. Generous free tier. |
| 📚 **Automatic content indexing** | Select which pages to index; supports Gutenberg, page builders, and ACF via rendered-HTML fallback. |
| 🎯 **Smart lead capture** | Detects buying intent (pricing, demo, quote) and shows an inline lead form at the right moment. |
| 📧 **Instant lead notifications** | Emails you each new lead with the full chat transcript for context. |
| 📥 **CSV lead export** | Export all leads or the last 7 days, with email and date filters, ready for your CRM. |
| ⚡ **Fast & cached** | Query-embedding and full-answer caching make repeat questions near-instant and cut API costs. |
| 🎨 **Soft-modern UI** | Rounded, friendly chat widget with light/dark themes, typing indicators, and suggestion chips. |
| 📱 **Mobile-first** | Slide-up bottom sheet on mobile, safe-area aware, no iOS zoom-on-focus. |
| ♿ **Accessible** | Respects `prefers-reduced-motion`, full ARIA labels, keyboard navigation, visible focus rings. |
| 🕒 **Scheduled re-indexing** | WP-Cron auto-reindex (daily/weekly) keeps the bot's knowledge fresh. |
| 🔒 **Privacy-friendly** | Self-hosted; API key stored in `wp-config.php`; no third-party tracking. |
| 🧩 **Shortcode support** | Place the widget site-wide or on specific pages with `[zoe_ai_bot]`. |
| 🐘 **PHP 7.4–8.3 compatible** | Runs on virtually any modern WordPress host. |

---

## How It Works (RAG Architecture)

Zoe AI Bot uses **Retrieval-Augmented Generation**, the same technique behind production-grade enterprise AI assistants. Here's the flow:

```
                    ┌─────────────────────────────────────────────┐
                    │            INDEXING (one-time / scheduled)     │
                    └─────────────────────────────────────────────┘
   WordPress pages ──▶ Clean & chunk text ──▶ Gemini embeddings ──▶ Store vectors in DB
                                                                    (wp_zoeaibot_chunks)

                    ┌─────────────────────────────────────────────┐
                    │            CHAT (every visitor question)       │
                    └─────────────────────────────────────────────┘
   Visitor question ──▶ Embed query ──▶ Cosine similarity search ──▶ Top-K relevant chunks
                                                                          │
                                                                          ▼
                          Answer ◀── Gemini generation ◀── Question + retrieved context
                             │
                             ▼
                    Show in widget + (if buying intent) show lead form
```

**Step by step:**

1. **Indexing** — You select which published pages to index. Zoe extracts clean text (rendering page-builder content when needed), splits it into ~2,200-character chunks, generates a vector embedding for each chunk via Gemini, and stores them in a custom database table.
2. **Retrieval** — When a visitor asks a question, Zoe embeds the question and runs a cosine-similarity search against the stored chunk vectors to find the most relevant content.
3. **Generation** — The top matching chunks are passed to Gemini as authoritative context, with strict instructions to answer only from that context and never invent facts.
4. **Lead capture** — If the message shows buying intent (e.g. "pricing", "quote", "demo"), Zoe shows an inline lead form after answering.

This grounding is what makes the answers trustworthy: **the model is told to say "I don't know" rather than guess** when the answer isn't in your content.

---

## Screenshots

> _Add your screenshots to a `/screenshots` folder and reference them here._

| Chat widget (light) | Chat widget (dark) | Admin settings | Leads dashboard |
|---|---|---|---|
| `screenshots/widget-light.png` | `screenshots/widget-dark.png` | `screenshots/settings.png` | `screenshots/leads.png` |

---

## Requirements

| Requirement | Minimum | Recommended |
|-------------|---------|-------------|
| WordPress | 5.8 | 6.x latest |
| PHP | 7.4 | 8.1+ |
| MySQL / MariaDB | 5.6 / 10.1 | latest |
| Google Gemini API key | Required | — |
| HTTPS | Strongly recommended | Required for production |

> **Note:** A shared WordPress host is fine. No GPU, no Node.js, and no special server software is required — Zoe runs entirely on standard PHP + MySQL and the Gemini API.

---

## Installation Guide

### Method 1 — Upload via WordPress admin (easiest)

1. Download the latest `zoe-ai-bot.zip` from the [Releases](https://github.com/zionclouds/zoe-ai-bot/releases) page.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**.
3. Choose the zip, click **Install Now**, then **Activate**.
4. Add your Gemini API key (see below), then index your content.

### Method 2 — Manual install via FTP/SFTP

1. Unzip `zoe-ai-bot.zip`.
2. Upload the `zoe-ai-bot` folder to `/wp-content/plugins/`.
3. Activate **Zoe AI Bot** from **Plugins → Installed Plugins**.

### Method 3 — Git clone (developers)

```bash
cd wp-content/plugins
git clone https://github.com/zionclouds/zoe-ai-bot.git
# then activate from the WordPress admin
```

### Add your API key (required)

For security, add your key to `wp-config.php` (above the `/* That's all, stop editing! */` line):

```php
define( 'ZOE_GEMINI_API_KEY', 'your-gemini-api-key-here' );
```

This keeps the key out of the database and out of front-end JavaScript.

---

## Getting a Free Google Gemini API Key

1. Visit [Google AI Studio](https://aistudio.google.com/).
2. Sign in with a Google account.
3. Click **Get API key → Create API key**.
4. Copy the key and paste it into `wp-config.php` as shown above.

Google's free tier for `gemini-2.5-flash` is generous and sufficient for most small-to-medium websites. You only pay if you exceed the free quota.

---

## Configuration & Settings

Go to **WordPress Admin → Zoe AI Bot** to configure:

| Setting | What it does |
|---------|--------------|
| **Auto embed widget** | Show the chat widget site-wide. Turn off to place it manually with the shortcode. |
| **Brand name** | Name shown in the widget header and used by the AI when referring to your business. |
| **Brand logo URL** | Logo shown in the header and avatar. |
| **Chat button icon URL** | Custom icon for the floating launch button. |
| **Theme** | Light or dark. |
| **Answer model** | Gemini model for generating answers (default `gemini-2.5-flash`). |
| **Embedding model** | Gemini model for semantic search (default `gemini-embedding-001`). |
| **Retrieval top-K** | How many content chunks to retrieve per question (default 8–10). |
| **Similarity threshold** | How strict the relevance filter is. Higher = fewer, more precise matches. |
| **Max output tokens** | Maximum answer length. |
| **Rate limit (per IP/hour)** | Abuse protection. |
| **Response cache** | Cache answers and query embeddings for speed and lower cost. |
| **Auto re-index schedule** | Off / daily / weekly automatic re-indexing via WP-Cron. |
| **Lead CTA text** | The message shown above the lead form. |
| **Lead notification email** | Where new lead alerts are sent. |
| **Lead magnet URL** | Optional resource link emailed to the visitor after they submit the form. |

---

## Indexing Your Website Content

1. Go to **Zoe AI Bot → Settings**.
2. Scroll to **Index website pages**.
3. Check the published pages you want the bot to learn from.
4. Click **Save selected pages**, then **Index now (create/update embeddings)**.

The settings page shows how many content chunks are currently indexed. Whenever you publish or substantially edit a page, re-index it (or rely on the scheduled auto-reindex) to keep answers current. Re-indexing automatically clears the answer cache so visitors never get stale replies.

> **Tip:** Index your most important pages first — Services, Pricing, FAQ, About, and Contact. These cover the majority of real visitor questions.

---

## Lead Capture & CRM Export

When a visitor's message shows buying intent (keywords like *pricing, quote, proposal, demo, contact, hire*), Zoe shows an inline lead form requesting:

- Name
- Email
- Phone (optional)
- Company (optional)
- Requirement / message (optional)

Every submitted lead is:

- **Stored** in the `wp_zoeaibot_leads` table with the full chat transcript and source page URL.
- **Emailed** to your notification address with the transcript for instant follow-up context.
- **Optionally** sent a "lead magnet" resource link by email if you configured one.

### Exporting leads

Go to **Zoe AI Bot → Leads** to view, filter, and export:

- Filter by email or date range.
- **Export CSV (filtered)** — exports your current filter.
- **Export last 7 days** — quick weekly export for your CRM.

The CSV includes name, email, phone, company, requirement, page URL, transcript, and timestamp — ready to import into HubSpot, Salesforce, Pipedrive, or a spreadsheet.

---

## Shortcode & Placement

By default the widget appears site-wide. To place it manually instead:

1. Turn **off** "Auto embed widget" in settings.
2. Add the shortcode where you want it:

```
[zoe_ai_bot]
```

The legacy `[zcs_ai_chatbot]` shortcode still works as a backward-compatible alias.

---

## Performance & Caching

Zoe is built to feel instant:

- **Query-embedding cache (12h)** — repeated or rephrased questions skip the embedding API call entirely.
- **Full-answer cache (6h)** — standalone questions that have been asked before return in a single round-trip and render instantly.
- **Auto-invalidation** — the answer cache is keyed to an index "generation" counter that bumps on every re-index, so updated content never serves stale answers.
- **Front-end optimizations** — debounced `localStorage` writes, `requestAnimationFrame`-batched autoscroll, and a fast word-chunked reveal animation (skipped entirely for cached answers and when the visitor prefers reduced motion).

You can toggle caching from the settings page.

---

## Privacy & Data Handling

- **Self-hosted:** all leads and indexed content live in your own WordPress database.
- **API key safety:** the Gemini key is read from `wp-config.php` and never exposed to the browser.
- **What leaves your server:** visitor questions and retrieved content chunks are sent to Google's Gemini API to generate answers. Review [Google's API terms](https://ai.google.dev/gemini-api/terms) for how request data is handled, especially on the free tier.
- **No third-party trackers** are injected by the plugin.

If you operate under GDPR or similar regulations, disclose the use of an AI assistant and the Gemini API in your privacy policy, and obtain consent for lead data as appropriate.

---

## Security

- All REST inputs are sanitized with WordPress sanitization functions.
- Database writes use `$wpdb->prepare()` / `$wpdb->insert()` with format specifiers.
- All admin output is escaped (`esc_html`, `esc_attr`, `esc_url`).
- Admin actions are protected with capability checks (`manage_options`) and nonces (`check_admin_referer`).
- A same-origin check plus a per-IP hourly rate limit guard the public chat and lead endpoints.
- Storing the API key in `wp-config.php` keeps it out of the database and UI.

Found a security issue? Please open a private advisory rather than a public issue (see [Contributing](#contributing)).

---

## Developer Reference

### File structure

```
zoe-ai-bot/
├── zoe-ai-bot.php          # Bootstrap: constants, hooks, enqueue, cron, shortcode
├── readme.txt              # WordPress-style readme
├── README.md               # This file
└── includes/
│   ├── db.php              # Table names + install (dbDelta) + default options
│   ├── openai.php          # Gemini API wrapper (embeddings + generation)
│   ├── ingest.php          # Clean, chunk, embed, store; cosine retrieval
│   ├── rest.php            # REST endpoints (/chat, /lead) + caching + intent detection
│   └── admin.php           # Settings page, leads page, CSV export, index trigger
└── assets/
    ├── widget.js           # Front-end chat widget (vanilla JS, no dependencies)
    └── widget.css          # Soft-modern styles, light/dark, responsive
```

### REST API endpoints

| Endpoint | Method | Auth | Purpose |
|----------|--------|------|---------|
| `/wp-json/zoeaibot/v1/chat` | POST | Public (origin + rate-limited) | Send a message, receive an AI answer + sources |
| `/wp-json/zoeaibot/v1/lead` | POST | Public (origin + rate-limited) | Submit a lead |

**Example chat request:**

```bash
curl -X POST https://yoursite.com/wp-json/zoeaibot/v1/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"Do you offer cloud migration?","history":[],"page_url":"https://yoursite.com/"}'
```

### Database tables

| Table | Purpose |
|-------|---------|
| `wp_zoeaibot_chunks` | Indexed content chunks with embedding vectors and norms |
| `wp_zoeaibot_leads` | Captured leads with transcript and source page |

### Key constants

```php
define( 'ZOE_GEMINI_API_KEY', '...' );   // your Gemini key (recommended)
ZOEAIBOT_VERSION                          // current plugin version
ZOEAIBOT_PLUGIN_DIR / ZOEAIBOT_PLUGIN_URL // paths
```

### Function prefix

All functions and options use the `zoeaibot_` prefix to avoid collisions.

---

## Troubleshooting

**The bot replies "not configured yet" / "trouble connecting".**
Your Gemini API key is missing or invalid. Confirm `define( 'ZOE_GEMINI_API_KEY', '...' );` is in `wp-config.php` and the key is active in Google AI Studio.

**The bot answers "I don't know" to everything.**
You probably haven't indexed any content, or the indexed pages are empty/behind a builder. Go to **Zoe AI Bot → Settings**, select pages, and click **Index now**. Check the chunk count is greater than zero.

**"Too many indexed chunks" error.**
The built-in PHP similarity search is tuned for small/medium sites (up to ~2,000 chunks). Index fewer pages, or upgrade to a dedicated vector database for very large sites.

**Auto re-index isn't running.**
WP-Cron only fires on site traffic. On low-traffic sites, set up a real server cron to hit `wp-cron.php`, or trigger indexing manually.

**The widget doesn't appear.**
Ensure "Auto embed widget" is on, or that the `[zoe_ai_bot]` shortcode is placed on the page. Check for JavaScript errors from other plugins/themes in the browser console.

**Answers feel stale after editing a page.**
Re-index the page. Re-indexing bumps the cache generation and clears old cached answers automatically.

---

## Frequently Asked Questions (FAQ)

### Is Zoe AI Bot free?

The plugin is free and open-source under GPLv2. It uses the Google Gemini API, which has a generous free tier; you only pay if you exceed Google's free quota.

### Do I need coding skills to use it?

No. Install, paste an API key into `wp-config.php`, select pages to index, and you're live. Developers can extend it via standard WordPress hooks.

### Does it work with page builders like Elementor, Divi, or WPBakery?

Yes. When a page's stored content is empty (common with builders), Zoe fetches the rendered HTML of the page and extracts text from it as a fallback, so builder content gets indexed.

### Will the chatbot make up answers (hallucinate)?

It's specifically designed not to. The AI is instructed to answer only from your retrieved content and to say it doesn't know when the answer isn't present. Grounding answers in your own content is the core benefit of RAG.

### Can I use OpenAI or a different AI provider instead of Google Gemini?

The current version targets Gemini. The code is structured to make a provider swap straightforward, and provider-agnostic support (OpenAI, Groq, Ollama, and other OpenAI-compatible endpoints) is on the roadmap.

### Does it slow down my website?

No. The widget is lightweight vanilla JavaScript with no external dependencies, and the heavy AI work happens on-demand through the API, not on page load. Caching keeps repeat answers fast.

### Where is my data stored?

Everything — indexed content and captured leads — stays in your own WordPress database. Visitor questions and relevant content are sent to the Gemini API to generate answers.

### How do I capture leads from the chatbot?

Lead capture is automatic. When a visitor expresses buying intent, Zoe shows an inline form. Submissions are stored, emailed to you, and exportable as CSV.

### Which PHP versions are supported?

PHP 7.4 through 8.3. It runs on virtually any modern WordPress host.

### How often should I re-index?

Whenever you add or significantly change content. You can also enable daily or weekly automatic re-indexing in settings.

### Is it GDPR compliant?

The plugin is self-hosted and privacy-conscious, but compliance depends on your usage. Disclose the AI assistant and Gemini API in your privacy policy and handle lead data per your local regulations.

---

## Roadmap

- [ ] Provider-agnostic backend (OpenAI, Groq, Ollama, Azure OpenAI)
- [ ] Streaming responses (token-by-token) for even faster perceived speed
- [ ] Conversation analytics dashboard
- [ ] Multilingual answers
- [ ] Webhook / Zapier / CRM push for leads
- [ ] Optional pgvector / Qdrant backend for large sites
- [ ] WordPress.org plugin directory submission

---

## Contributing

Contributions are welcome!

1. Fork the repository.
2. Create a feature branch: `git checkout -b feature/your-feature`.
3. Commit your changes with clear messages.
4. Push and open a Pull Request.

Please keep PHP code compatible with **7.4 through 8.3**, follow WordPress coding standards, and escape/sanitize all I/O. For security issues, open a private advisory instead of a public issue.

---

## Changelog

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

### 0.7.0
- **Answer feedback** — visitors can rate each answer with 👍 / 👎 directly in the chat widget.
- New **Feedback** admin page with satisfaction rate, helpful/not-helpful counts, and a "Needs attention" filter to surface answers people marked unhelpful.
- New `wp_zoeaibot_feedback` table and `/wp-json/zoeaibot/v1/feedback` REST endpoint.
- Stable per-conversation session ID added (used to group feedback; regenerated on "New chat").
- Auto-upgrade routine creates new tables for existing installs without reactivation.

### 0.6.1
- Rebranded to **Zoe AI Bot** (slug, functions, options, tables, REST namespace, CSS/JS, UI strings).
- Backward-compatible `[zcs_ai_chatbot]` shortcode alias retained.
- Added full plugin header metadata (URI, text domain, license URI).

### 0.6.0 — Performance + UX overhaul
- Query-embedding cache (12h) and full-answer cache (6h) with auto-invalidation on re-index.
- New "Response cache" toggle.
- Word-chunked, frame-batched reveal animation (~3× faster); skipped for cached answers and reduced-motion users.
- Soft-modern UI rebuild: rounded design, gradient accent, animated status, suggestion chips, inline SVG icons.
- Mobile bottom-sheet layout with safe-area insets; 16px inputs to prevent iOS zoom.
- Accessibility: `prefers-reduced-motion`, ARIA dialog/labels, visible focus.
- Debounced `localStorage`, `requestAnimationFrame` autoscroll, no per-character DOM writes.

### 0.5.0
- PHP 7.4–8.x compatibility pass.
- Bug fixes: brand name in system prompt, hiring-intent context check, merged option migrations, named hook callbacks.

### 0.4.2
- Auto re-index cron with timezone support.
- Widget localStorage persistence, typing indicator, suggested questions.
- Lead transcript saved with each lead.

---

## License

Zoe AI Bot is licensed under the **GNU General Public License v2.0 or later**. See [LICENSE](LICENSE) for the full text.

```
Copyright (C) 2026 Zionai

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.
```

---

<p align="center">
  <strong>Zoe AI Bot</strong> — AI chatbot for WordPress with RAG, lead capture, and Google Gemini.<br>
  Built and maintained by <a href="https://zionclouds.com">Zionai</a>.
</p>
