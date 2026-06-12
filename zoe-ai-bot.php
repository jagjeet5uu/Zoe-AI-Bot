<?php
/**
 * Plugin Name: Zoe AI Bot
 * Plugin URI:  https://github.com/zionclouds/zoe-ai-bot
 * Description: AI-powered Q&A chatbot for WordPress. Indexes your site content with RAG (semantic search), answers visitor questions using Google Gemini, and captures leads — with a fast, soft-modern chat widget.
 * Version:     1.0.0
 * Author:      Zionai
 * Author URI:  https://zionclouds.com
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zoe-ai-bot
 *
 * PHP compatibility: 7.4 – 8.x
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ZOEAIBOT_VERSION',    '1.0.0' );
define( 'ZOEAIBOT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZOEAIBOT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once ZOEAIBOT_PLUGIN_DIR . 'includes/db.php';
require_once ZOEAIBOT_PLUGIN_DIR . 'includes/openai.php';
require_once ZOEAIBOT_PLUGIN_DIR . 'includes/ingest.php';
require_once ZOEAIBOT_PLUGIN_DIR . 'includes/rest.php';
require_once ZOEAIBOT_PLUGIN_DIR . 'includes/admin.php';

register_activation_hook( __FILE__, 'zoeaibot_install' );

// ─── Options migration (runs once per version) ───────────────────────────────

add_action( 'plugins_loaded', 'zoeaibot_maybe_upgrade_db', 4 );
add_action( 'plugins_loaded', 'zoeaibot_maybe_migrate_options', 5 );

/**
 * Run table creation/upgrade when the stored DB version is behind.
 * Lets existing installs gain new tables (e.g. feedback) without
 * deactivating and reactivating the plugin.
 */
function zoeaibot_maybe_upgrade_db() {
    $installed = get_option( 'zoeaibot_db_version', '' );
    if ( $installed !== ZOEAIBOT_VERSION ) {
        if ( function_exists( 'zoeaibot_install' ) ) {
            zoeaibot_install();
        }
        update_option( 'zoeaibot_db_version', ZOEAIBOT_VERSION );
    }
}

function zoeaibot_maybe_migrate_options() {
    $opts = get_option( 'zoeaibot_options', array() );
    if ( ! is_array( $opts ) ) $opts = array();

    $changed = false;

    // Brand defaults
    if ( empty( $opts['brand_logo_url'] ) ) {
        $opts['brand_logo_url'] = 'https://zionai.com/wp-content/themes/zion/img/logo.svg';
        $changed = true;
    }
    if ( empty( $opts['brand_name'] ) ) {
        $opts['brand_name'] = 'Zionai';
        $changed = true;
    }

    // Chat icon URL — ensure HTTPS
    $current  = isset( $opts['chat_icon_url'] ) ? (string) $opts['chat_icon_url'] : '';
    $http_old = 'http://zionclouds.com/wp-content/uploads/2026/02/chatbot.png';
    $https    = 'https://zionclouds.com/wp-content/uploads/2026/02/chatbot.png';
    if ( empty( $current ) ) {
        $opts['chat_icon_url'] = $https;
        $changed = true;
    } elseif ( $current === $http_old ) {
        $opts['chat_icon_url'] = $https;
        $changed = true;
    }

    // auto_embed defaults to ON — fix installs where it was never explicitly set
    if ( ! isset( $opts['auto_embed'] ) ) {
        $opts['auto_embed'] = 1;
        $changed = true;
    }

    // Migrate over-strict threshold values from old defaults (0.62, 0.73) to 0.45
    $old_thresholds = array( '0.62', '0.73', 0.62, 0.73 );
    if ( ! isset( $opts['similarity_threshold'] ) || in_array( $opts['similarity_threshold'], $old_thresholds, true ) ) {
        $opts['similarity_threshold'] = 0.45;
        $changed = true;
    }

    // Model defaults — migrate stale/old values to current recommended models
    $stale_answer  = array( 'gemini-1.5-flash', 'gpt-5-mini', 'gemini-2.5-flash', 'gemini-3.1-flash-lite', '' );
    $stale_embed   = array( 'text-embedding-3-small', '' );
    if ( empty( $opts['answer_model'] ) || in_array( $opts['answer_model'], $stale_answer, true ) ) {
        $opts['answer_model'] = 'gemini-2.0-flash-lite';
        $changed = true;
    }
    if ( empty( $opts['embed_model'] ) || in_array( $opts['embed_model'], $stale_embed, true ) ) {
        $opts['embed_model'] = 'gemini-embedding-001';
        $changed = true;
    }

    if ( $changed ) {
        update_option( 'zoeaibot_options', $opts );
    }
}

// ─── Colour helpers ───────────────────────────────────────────────────────────

/**
 * Convert a hex colour to "R,G,B" string for use in rgba().
 *
 * @param string $hex  e.g. '#6366f1' or '#fff'
 * @return string      e.g. '99,102,241'
 */
function zoeaibot_hex_to_rgb( $hex ) {
    $hex = ltrim( $hex, '#' );
    if ( strlen( $hex ) === 3 ) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if ( strlen( $hex ) !== 6 ) return '99,102,241';
    $r = hexdec( substr( $hex, 0, 2 ) );
    $g = hexdec( substr( $hex, 2, 2 ) );
    $b = hexdec( substr( $hex, 4, 2 ) );
    return $r . ',' . $g . ',' . $b;
}

/**
 * Darken a hex colour by subtracting a fixed amount from each channel.
 *
 * @param string $hex
 * @param int    $amount  0–255
 * @return string
 */
function zoeaibot_darken_hex( $hex, $amount = 20 ) {
    $hex = ltrim( $hex, '#' );
    if ( strlen( $hex ) === 3 ) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if ( strlen( $hex ) !== 6 ) return '#4f46e5';
    $r = max( 0, hexdec( substr( $hex, 0, 2 ) ) - $amount );
    $g = max( 0, hexdec( substr( $hex, 2, 2 ) ) - $amount );
    $b = max( 0, hexdec( substr( $hex, 4, 2 ) ) - $amount );
    return sprintf( '#%02x%02x%02x', $r, $g, $b );
}

// ─── Frontend asset enqueue ───────────────────────────────────────────────────

add_action( 'wp_enqueue_scripts', 'zoeaibot_enqueue_widget' );

function zoeaibot_enqueue_widget() {
    $opts = get_option( 'zoeaibot_options', array() );
    $auto = isset( $opts['auto_embed'] ) ? (bool) $opts['auto_embed'] : true;
    if ( ! $auto ) { return; }

    zoeaibot_do_enqueue_widget( $opts );
}

function zoeaibot_do_enqueue_widget( $opts ) {
    wp_enqueue_style(
        'zoeaibot_widget_css',
        ZOEAIBOT_PLUGIN_URL . 'assets/widget.css',
        array(),
        ZOEAIBOT_VERSION
    );

    // ── Custom CSS overrides ──────────────────────────────────────────────────
    $accent       = ! empty( $opts['accent_color'] )     ? $opts['accent_color']     : '#6366f1';
    $bot_bubble   = ! empty( $opts['bot_bubble_color'] ) ? $opts['bot_bubble_color'] : '#f1f3f9';
    $position     = ! empty( $opts['widget_position'] )  ? $opts['widget_position']  : 'right';
    $br_preset    = ! empty( $opts['border_radius'] )    ? $opts['border_radius']    : 'rounded';
    $theme        = ! empty( $opts['theme'] )            ? $opts['theme']            : 'light';

    // Derive dark variant of accent (darken by ~10%)
    $accent_dark = zoeaibot_darken_hex( $accent, 18 );
    // Soft tint (accent at 12% opacity for hover states)
    $accent_rgb  = zoeaibot_hex_to_rgb( $accent );
    $accent_soft = 'rgba(' . $accent_rgb . ',.12)';

    // Border radius map
    $br_map = array(
        'rounded' => '22px',
        'soft'    => '12px',
        'sharp'   => '6px',
    );
    $radius = isset( $br_map[ $br_preset ] ) ? $br_map[ $br_preset ] : '22px';

    // Position
    $pos_side  = ( $position === 'left' ) ? 'left' : 'right';
    $opp_side  = ( $position === 'left' ) ? 'right' : 'left';

    $custom_css = "
.zoeaibot-root {
    --z-accent:        {$accent};
    --z-accent-dark:   {$accent_dark};
    --z-accent-soft:   {$accent_soft};
    --z-user-bubble:   linear-gradient(135deg,{$accent},{$accent_dark});
    --z-bot-bubble:    {$bot_bubble};
    --z-radius:        {$radius};
    {$pos_side}: 22px;
    {$opp_side}: auto;
}
.zoeaibot-panel {
    border-radius: {$radius};
    {$pos_side}: 0;
    {$opp_side}: auto;
    transform-origin: bottom {$pos_side};
}
@media (max-width: 520px) {
    .zoeaibot-root  { {$pos_side}: 16px; {$opp_side}: auto; }
    .zoeaibot-panel { border-radius: {$radius} {$radius} 0 0; }
}";

    // Dark theme override for bot bubble
    if ( $theme === 'dark' ) {
        $rgb = zoeaibot_hex_to_rgb( $bot_bubble );
        // Use a slightly darker variant in dark mode
        $dark_bot = zoeaibot_darken_hex( $bot_bubble, 20 );
        $custom_css .= "\n.zoeaibot-root.dark { --z-bot-bubble: {$dark_bot}; }";
    }

    wp_add_inline_style( 'zoeaibot_widget_css', $custom_css );

    wp_enqueue_script(
        'zoeaibot_widget_js',
        ZOEAIBOT_PLUGIN_URL . 'assets/widget.js',
        array(),
        ZOEAIBOT_VERSION,
        false
    );

    $config = array(
        'restBase'       => esc_url_raw( rest_url( 'zoeaibot/v1' ) ),
        'nonce'          => wp_create_nonce( 'wp_rest' ),
        'siteName'       => get_bloginfo( 'name' ),
        'ctaText'        => isset( $opts['lead_cta_text'] )    ? $opts['lead_cta_text']   : 'Want a quick proposal / checklist? Leave your details and we\'ll send it.',
        'brand'          => isset( $opts['brand_name'] )       ? $opts['brand_name']      : get_bloginfo( 'name' ),
        'logoUrl'        => isset( $opts['brand_logo_url'] )   ? esc_url_raw( $opts['brand_logo_url'] ) : '',
        'chatIconUrl'    => ! empty( $opts['chat_icon_url'] )  ? esc_url_raw( $opts['chat_icon_url'] )  : '',
        'theme'          => $theme,
        'position'       => $position,
        'welcomeMessage' => isset( $opts['welcome_message'] )  ? $opts['welcome_message'] : 'Hi! 👋 How can I help you today?',
    );

    wp_add_inline_script( 'zoeaibot_widget_js', 'window.ZOEAIBOT_CONFIG=' . wp_json_encode( $config ) . ';', 'before' );
}

// ─── Shortcode ────────────────────────────────────────────────────────────────

add_shortcode( 'zoe_ai_bot', 'zoeaibot_shortcode' );
add_shortcode( 'zcs_ai_chatbot', 'zoeaibot_shortcode' ); // backward-compat alias

function zoeaibot_shortcode() {
    $opts = get_option( 'zoeaibot_options', array() );
    zoeaibot_do_enqueue_widget( $opts );
    return '<div class="zoeaibot-shortcode-anchor"></div>';
}

// ─── WP-Cron: auto re-index ───────────────────────────────────────────────────

add_filter( 'cron_schedules', 'zoeaibot_add_cron_schedules' );

function zoeaibot_add_cron_schedules( $schedules ) {
    if ( ! isset( $schedules['weekly'] ) ) {
        $schedules['weekly'] = array(
            'interval' => 7 * DAY_IN_SECONDS,
            'display'  => __( 'Once Weekly' ),
        );
    }
    return $schedules;
}

/**
 * Calculate the next Unix timestamp for a given HH:MM time in a timezone.
 *
 * @param string $hhmm  e.g. '16:00'
 * @param string $tz    e.g. 'Asia/Kolkata'
 * @return int Unix timestamp
 */
function zoeaibot_next_run_timestamp( $hhmm = '16:00', $tz = 'Asia/Kolkata' ) {
    try {
        $parts = explode( ':', $hhmm );
        $h     = isset( $parts[0] ) ? (int) $parts[0] : 16;
        $m     = isset( $parts[1] ) ? (int) $parts[1] : 0;

        $zone = new DateTimeZone( $tz ? $tz : 'Asia/Kolkata' );
        $now  = new DateTime( 'now', $zone );
        $run  = new DateTime( 'now', $zone );
        $run->setTime( $h, $m, 0 );

        if ( $run <= $now ) {
            $run->modify( '+1 day' );
        }
        return $run->getTimestamp();
    } catch ( Exception $e ) {
        return time() + HOUR_IN_SECONDS;
    }
}

add_action( 'plugins_loaded',              'zoeaibot_setup_cron' );
add_action( 'update_option_zoeaibot_options', 'zoeaibot_setup_cron_on_save', 10, 3 );

function zoeaibot_setup_cron_on_save( $old, $new, $option ) {
    zoeaibot_setup_cron();
}

function zoeaibot_setup_cron() {
    $opts  = get_option( 'zoeaibot_options', array() );
    $sched = isset( $opts['auto_reindex_schedule'] ) ? $opts['auto_reindex_schedule'] : 'daily';
    $time  = isset( $opts['auto_reindex_time'] )     ? $opts['auto_reindex_time']     : '16:00';
    $tz    = isset( $opts['auto_reindex_tz'] )        ? $opts['auto_reindex_tz']        : 'Asia/Kolkata';

    $sig  = $sched . '|' . $time . '|' . $tz;
    $prev = isset( $opts['auto_reindex_sig'] ) ? $opts['auto_reindex_sig'] : '';

    if ( $sched === 'off' ) {
        wp_clear_scheduled_hook( 'zoeaibot_auto_reindex' );
        if ( $prev !== $sig ) {
            $opts['auto_reindex_sig'] = $sig;
            update_option( 'zoeaibot_options', $opts );
        }
        return;
    }

    $recurrence       = ( $sched === 'weekly' ) ? 'weekly' : 'daily';
    $needs_reschedule = ( ! wp_next_scheduled( 'zoeaibot_auto_reindex' ) || $prev !== $sig );

    if ( $needs_reschedule ) {
        wp_clear_scheduled_hook( 'zoeaibot_auto_reindex' );
        $ts = zoeaibot_next_run_timestamp( $time, $tz );
        wp_schedule_event( $ts, $recurrence, 'zoeaibot_auto_reindex' );

        $opts['auto_reindex_sig'] = $sig;
        update_option( 'zoeaibot_options', $opts );
    }
}

add_action( 'zoeaibot_auto_reindex', 'zoeaibot_run_auto_reindex' );

function zoeaibot_run_auto_reindex() {
    if ( ! function_exists( 'zoeaibot_index_selected_content' ) ) return;

    $result = zoeaibot_index_selected_content();
    $opts   = get_option( 'zoeaibot_options', array() );

    $dt = new DateTime( 'now', new DateTimeZone( 'Asia/Kolkata' ) );
    $opts['last_auto_index_run'] = $dt->format( 'Y-m-d H:i:s' ) . ' IST';

    if ( is_wp_error( $result ) ) {
        $opts['last_auto_index_status']  = 'error';
        $opts['last_auto_index_message'] = $result->get_error_message();
    } else {
        $opts['last_auto_index_status']  = 'ok';
        $opts['last_auto_index_message'] = 'Indexed ' . (int) $result['indexed_posts'] . ' pages, ' . (int) $result['chunks'] . ' chunks.';
    }

    update_option( 'zoeaibot_options', $opts );
}
