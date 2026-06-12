<?php
/**
 * Admin UI: settings page, leads page, index trigger.
 * PHP compatibility: 7.4 – 8.x
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// ─── Menu registration ────────────────────────────────────────────────────────

add_action( 'admin_menu', 'zoeaibot_register_menu' );

function zoeaibot_register_menu() {
    add_menu_page(
        'Zoe AI Bot',
        'Zoe AI Bot',
        'manage_options',
        'zoeaibot',
        'zoeaibot_admin_page',
        'dashicons-format-chat',
        58
    );
    add_submenu_page(
        'zoeaibot',
        'Leads',
        'Leads',
        'manage_options',
        'zoeaibot-leads',
        'zoeaibot_admin_leads_page'
    );
    add_submenu_page(
        'zoeaibot',
        'Feedback',
        'Feedback',
        'manage_options',
        'zoeaibot-feedback',
        'zoeaibot_admin_feedback_page'
    );
}

// ─── Settings registration ────────────────────────────────────────────────────

add_action( 'admin_init', 'zoeaibot_register_settings' );

function zoeaibot_register_settings() {
    register_setting( 'zoeaibot_settings', 'zoeaibot_options', 'zoeaibot_sanitize_options' );
}

function zoeaibot_sanitize_options( $opts ) {
    if ( ! is_array( $opts ) ) {
        $opts = array();
    }

    $current = get_option( 'zoeaibot_options', array() );
    if ( ! is_array( $current ) ) {
        $current = array();
    }

    $clean = array();

    $clean['auto_embed']           = ! empty( $opts['auto_embed'] ) ? 1 : 0;
    $clean['brand_name']           = sanitize_text_field( isset( $opts['brand_name'] )      ? $opts['brand_name']      : 'Zionai' );
    $clean['brand_logo_url']       = esc_url_raw( isset( $opts['brand_logo_url'] )          ? $opts['brand_logo_url']  : '' );
    $clean['chat_icon_url']        = esc_url_raw( isset( $opts['chat_icon_url'] )           ? $opts['chat_icon_url']   : '' );
    $clean['answer_model']         = sanitize_text_field( isset( $opts['answer_model'] )    ? $opts['answer_model']    : 'gemini-2.5-flash' );
    $clean['embed_model']          = sanitize_text_field( isset( $opts['embed_model'] )     ? $opts['embed_model']     : 'gemini-embedding-001' );
    $clean['top_k']                = max( 1, min( 15, (int) ( isset( $opts['top_k'] )       ? $opts['top_k']           : 10 ) ) );
    $clean['similarity_threshold'] = (float) ( isset( $opts['similarity_threshold'] )       ? $opts['similarity_threshold'] : 0.62 );
    $clean['max_output_tokens']    = max( 64, min( 2000, (int) ( isset( $opts['max_output_tokens'] ) ? $opts['max_output_tokens'] : 650 ) ) );
    $clean['lead_cta_text']        = sanitize_text_field( isset( $opts['lead_cta_text'] )   ? $opts['lead_cta_text']   : '' );
    $clean['lead_notify_email']    = sanitize_email( isset( $opts['lead_notify_email'] )    ? $opts['lead_notify_email'] : get_option( 'admin_email' ) );
    $clean['lead_magnet_url']      = esc_url_raw( isset( $opts['lead_magnet_url'] )         ? $opts['lead_magnet_url'] : '' );
    $clean['rate_limit_per_hour']  = max( 10, min( 600, (int) ( isset( $opts['rate_limit_per_hour'] ) ? $opts['rate_limit_per_hour'] : 60 ) ) );
    $clean['enable_cache']         = ! empty( $opts['enable_cache'] ) ? 1 : 0;

    // Cron schedule
    $sched = isset( $opts['auto_reindex_schedule'] ) ? sanitize_text_field( $opts['auto_reindex_schedule'] ) : 'daily';
    $clean['auto_reindex_schedule'] = in_array( $sched, array( 'off', 'daily', 'weekly' ), true ) ? $sched : 'daily';

    $t = isset( $opts['auto_reindex_time'] ) ? sanitize_text_field( $opts['auto_reindex_time'] ) : '16:00';
    if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $t ) ) {
        $t = '16:00';
    }
    $clean['auto_reindex_time'] = $t;

    // Theme
    $theme_val = isset( $opts['theme'] ) ? $opts['theme'] : 'light';
    $clean['theme'] = in_array( $theme_val, array( 'light', 'dark' ), true ) ? $theme_val : 'light';

    // Indexed post IDs
    $ids = isset( $opts['indexed_post_ids'] ) ? $opts['indexed_post_ids'] : array();
    $ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
    $ids = array_values( array_filter( $ids, function ( $x ) { return $x > 0; } ) );
    $clean['indexed_post_ids'] = $ids;

    // API key — encrypt before storing; never store plain text
    $submitted_key = isset( $opts['api_key_raw'] ) ? trim( sanitize_text_field( $opts['api_key_raw'] ) ) : '';
    if ( $submitted_key && strpos( $submitted_key, '•' ) === false ) {
        // New key submitted — encrypt it
        $clean['api_key_enc'] = zoeaibot_encrypt( $submitted_key );
        // Remove legacy plain-text field
        unset( $clean['openai_api_key'] );
    } elseif ( ! empty( $current['api_key_enc'] ) ) {
        // No new key submitted — keep existing encrypted value
        $clean['api_key_enc'] = $current['api_key_enc'];
    } elseif ( ! empty( $current['openai_api_key'] ) ) {
        // Migrate legacy plain-text key to encrypted on next save
        $clean['api_key_enc'] = zoeaibot_encrypt( $current['openai_api_key'] );
    }

    // Preserve runtime-only fields written by the cron job (never from form input)
    $runtime_fields = array( 'auto_reindex_tz', 'auto_reindex_sig', 'last_auto_index_run', 'last_auto_index_status', 'last_auto_index_message' );
    foreach ( $runtime_fields as $field ) {
        $clean[ $field ] = isset( $current[ $field ] ) ? $current[ $field ] : '';
    }

    return $clean;
}

// ─── Index action ─────────────────────────────────────────────────────────────

add_action( 'admin_post_zoeaibot_index', 'zoeaibot_handle_index_action' );

function zoeaibot_handle_index_action() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Forbidden' );
    }
    check_admin_referer( 'zoeaibot_index_action' );

    $res = zoeaibot_index_selected_content();

    if ( is_wp_error( $res ) ) {
        wp_safe_redirect( admin_url( 'admin.php?page=zoeaibot&tab=index&zoeaibot_err=' . rawurlencode( $res->get_error_message() ) ) );
        exit;
    }

    wp_safe_redirect( admin_url( 'admin.php?page=zoeaibot&tab=index&zoeaibot_ok=' . rawurlencode( 'Indexed: ' . (int) $res['chunks'] . ' chunks from ' . (int) $res['indexed_posts'] . ' pages.' ) ) );
    exit;
}

// ─── Export leads CSV ─────────────────────────────────────────────────────────

add_action( 'admin_post_zoeaibot_export_leads', 'zoeaibot_handle_export_leads' );

function zoeaibot_handle_export_leads() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Forbidden' );
    }
    check_admin_referer( 'zoeaibot_export_leads' );

    $range     = isset( $_GET['range'] )     ? sanitize_text_field( wp_unslash( $_GET['range'] ) )     : '';
    $email     = isset( $_GET['email'] )     ? sanitize_text_field( wp_unslash( $_GET['email'] ) )     : '';
    $date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
    $date_to   = isset( $_GET['date_to'] )   ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) )   : '';

    global $wpdb;
    $t      = zoeaibot_tables();
    $where  = array();
    $params = array();

    if ( $email ) {
        $where[]  = 'email LIKE %s';
        $params[] = '%' . $wpdb->esc_like( $email ) . '%';
    }

    if ( $range === '7d' ) {
        $where[]  = 'created_at >= %s';
        $params[] = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
    } else {
        if ( $date_from ) {
            $where[]  = 'created_at >= %s';
            $params[] = $date_from . ' 00:00:00';
        }
        if ( $date_to ) {
            $where[]  = 'created_at <= %s';
            $params[] = $date_to . ' 23:59:59';
        }
    }

    $sql = "SELECT id, name, email, phone, company, requirement, transcript, page_url, created_at FROM {$t['leads']}";
    if ( ! empty( $where ) ) {
        $sql .= ' WHERE ' . implode( ' AND ', $where );
    }
    $sql .= ' ORDER BY id DESC';

    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    $rows = empty( $params )
        ? $wpdb->get_results( $sql, ARRAY_A )
        : $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

    $suffix = ( $range === '7d' ) ? 'last-7-days' : 'export';

    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename=zoeaibot-leads-' . $suffix . '-' . gmdate( 'Y-m-d' ) . '.csv' );
    header( 'Pragma: no-cache' );
    header( 'Expires: 0' );

    $out = fopen( 'php://output', 'w' );
    fputcsv( $out, array( 'id', 'created_at', 'name', 'email', 'phone', 'company', 'requirement', 'page_url', 'transcript' ) );

    if ( is_array( $rows ) ) {
        foreach ( $rows as $r ) {
            fputcsv( $out, array(
                $r['id'],
                $r['created_at'],
                $r['name'],
                $r['email'],
                $r['phone'],
                $r['company'],
                $r['requirement'],
                $r['page_url'],
                $r['transcript'],
            ) );
        }
    }

    fclose( $out );
    exit;
}

// ─── Delete lead ──────────────────────────────────────────────────────────────

add_action( 'admin_post_zoeaibot_delete_lead', 'zoeaibot_handle_delete_lead' );

function zoeaibot_handle_delete_lead() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Forbidden' );
    }

    $lead_id = isset( $_GET['lead_id'] ) ? (int) $_GET['lead_id'] : 0;
    if ( ! $lead_id ) {
        wp_safe_redirect( admin_url( 'admin.php?page=zoeaibot-leads' ) );
        exit;
    }

    check_admin_referer( 'zoeaibot_delete_lead_' . $lead_id );

    global $wpdb;
    $t = zoeaibot_tables();
    $wpdb->delete( $t['leads'], array( 'id' => $lead_id ), array( '%d' ) );

    wp_safe_redirect( admin_url( 'admin.php?page=zoeaibot-leads&deleted=1' ) );
    exit;
}

// ─── Settings page ────────────────────────────────────────────────────────────

function zoeaibot_admin_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $opts = get_option( 'zoeaibot_options', array() );
    if ( ! is_array( $opts ) ) $opts = array();

    $err = isset( $_GET['zoeaibot_err'] ) ? sanitize_text_field( wp_unslash( $_GET['zoeaibot_err'] ) ) : '';
    $ok  = isset( $_GET['zoeaibot_ok'] )  ? sanitize_text_field( wp_unslash( $_GET['zoeaibot_ok'] ) )  : '';

    // Active tab — default to 'settings', switch to 'index' on index-related notices
    $active = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'settings';
    if ( $ok && ( strpos( $ok, 'chunk' ) !== false || strpos( $ok, 'ndex' ) !== false ) ) {
        $active = 'index';
    }
    if ( ! in_array( $active, array( 'settings', 'index' ), true ) ) {
        $active = 'settings';
    }

    $base         = admin_url( 'admin.php?page=zoeaibot' );
    $tab_settings = add_query_arg( 'tab', 'settings', $base );
    $tab_index    = add_query_arg( 'tab', 'index',    $base );

    echo '<div class="wrap">';
    echo '<h1 style="margin-bottom:6px;">Zoe AI Bot <span style="font-size:13px;font-weight:400;opacity:.55">v' . esc_html( ZOEAIBOT_VERSION ) . '</span></h1>';

    // Tab nav
    echo '<nav class="nav-tab-wrapper" style="margin-bottom:0;">';
    echo '<a href="' . esc_url( $tab_settings ) . '" class="nav-tab' . ( $active === 'settings' ? ' nav-tab-active' : '' ) . '">⚙️ Settings</a>';
    echo '<a href="' . esc_url( $tab_index )    . '" class="nav-tab' . ( $active === 'index'    ? ' nav-tab-active' : '' ) . '">📄 Index Pages</a>';
    echo '</nav>';

    // Notices (shown in both tabs)
    echo '<div style="margin-top:14px;">';
    if ( $err ) echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $err ) . '</p></div>';
    if ( $ok )  echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $ok ) . '</p></div>';
    echo '</div>';

    // ══════════════════════════════════════════════════════════════
    // TAB 1 — SETTINGS
    // ══════════════════════════════════════════════════════════════
    if ( $active === 'settings' ) :

    echo '<form method="post" action="options.php" style="margin-top:16px;">';
    settings_fields( 'zoeaibot_settings' );
    echo '<table class="form-table" role="presentation">';

    // ── Widget ──────────────────────────────────────────────────────────────
    echo '<tr><th colspan="2" style="padding-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#646970;border-bottom:1px solid #dcdcde;">Widget</th></tr>';

    echo '<tr><th scope="row">Auto embed</th><td>';
    echo '<label><input type="checkbox" name="zoeaibot_options[auto_embed]" value="1" ' . checked( 1, (int) ( isset( $opts['auto_embed'] ) ? $opts['auto_embed'] : 1 ), false ) . '> Enable site-wide</label>';
    echo '<p class="description">If disabled, place the widget manually with <code>[zoe_ai_bot]</code>.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Brand name</th><td>';
    echo '<input type="text" class="regular-text" name="zoeaibot_options[brand_name]" value="' . esc_attr( isset( $opts['brand_name'] ) ? $opts['brand_name'] : 'Zionai' ) . '">';
    echo '<p class="description">Shown in the widget header and AI responses.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Brand logo URL</th><td>';
    echo '<input type="url" class="large-text" name="zoeaibot_options[brand_logo_url]" value="' . esc_attr( isset( $opts['brand_logo_url'] ) ? $opts['brand_logo_url'] : '' ) . '">';
    echo '</td></tr>';

    echo '<tr><th scope="row">Chat button icon URL</th><td>';
    echo '<input type="url" class="large-text" name="zoeaibot_options[chat_icon_url]" value="' . esc_attr( isset( $opts['chat_icon_url'] ) ? $opts['chat_icon_url'] : '' ) . '">';
    echo '</td></tr>';

    $theme = isset( $opts['theme'] ) ? $opts['theme'] : 'light';
    echo '<tr><th scope="row">Theme</th><td>';
    echo '<select name="zoeaibot_options[theme]">';
    echo '<option value="light"' . selected( $theme, 'light', false ) . '>Light</option>';
    echo '<option value="dark"'  . selected( $theme, 'dark',  false ) . '>Dark</option>';
    echo '</select>';
    echo '</td></tr>';

    // ── AI Model ─────────────────────────────────────────────────────────────
    echo '<tr><th colspan="2" style="padding-top:18px;padding-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#646970;border-bottom:1px solid #dcdcde;">AI Model</th></tr>';

    // API Key
    $has_const   = defined( 'ZOE_GEMINI_API_KEY' ) && ZOE_GEMINI_API_KEY;
    $current_key = zoeaibot_get_api_key();
    $masked      = $current_key ? zoeaibot_mask_key( $current_key ) : '';

    echo '<tr><th scope="row">Gemini API Key</th><td>';
    if ( $has_const ) {
        echo '<p style="margin:0;padding:7px 10px;background:#f0fdf4;border:1px solid #86efac;border-radius:6px;color:#166534;font-size:13px;">✅ Loaded from <code>wp-config.php</code> — no need to enter here.</p>';
    } elseif ( $masked ) {
        echo '<p style="margin:0 0 8px;font-size:13px;color:#3c434a;">Current key: <code style="background:#f6f7f7;padding:2px 7px;border-radius:4px;">' . esc_html( $masked ) . '</code></p>';
        echo '<p style="margin:0 0 8px;font-size:12px;color:#646970;">Leave blank to keep the current key, or enter a new one to replace it.</p>';
    }
    echo '<input type="password" class="regular-text" name="zoeaibot_options[api_key_raw]" value="" autocomplete="new-password" placeholder="' . ( $masked ? 'Enter new key to replace' : 'Paste your Gemini API key' ) . '">';
    echo '<p class="description">Free key at <a href="https://aistudio.google.com" target="_blank" rel="noopener noreferrer">aistudio.google.com</a>. Stored encrypted. Prefer <code>define(\'ZOE_GEMINI_API_KEY\',\'...\')</code> in wp-config.php.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Answer model</th><td>';
    echo '<input type="text" class="regular-text" name="zoeaibot_options[answer_model]" value="' . esc_attr( isset( $opts['answer_model'] ) ? $opts['answer_model'] : 'gemini-3.1-flash-lite' ) . '">';
    echo '<p class="description">Recommended: <code>gemini-3.1-flash-lite</code> (cheapest). Also: <code>gemini-2.5-flash</code>, <code>gemini-3.5-flash</code>.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Embedding model</th><td>';
    echo '<input type="text" class="regular-text" name="zoeaibot_options[embed_model]" value="' . esc_attr( isset( $opts['embed_model'] ) ? $opts['embed_model'] : 'gemini-embedding-001' ) . '">';
    echo '</td></tr>';

    echo '<tr><th scope="row">Retrieval top-K</th><td>';
    echo '<input type="number" min="1" max="15" name="zoeaibot_options[top_k]" value="' . esc_attr( isset( $opts['top_k'] ) ? $opts['top_k'] : 8 ) . '">';
    echo '<p class="description">Number of content chunks retrieved per question.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Similarity threshold</th><td>';
    echo '<input type="number" step="0.01" min="0" max="1" name="zoeaibot_options[similarity_threshold]" value="' . esc_attr( isset( $opts['similarity_threshold'] ) ? $opts['similarity_threshold'] : 0.62 ) . '">';
    echo '<p class="description">Raise for stricter, more precise matches.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Max output tokens</th><td>';
    echo '<input type="number" min="64" max="2000" name="zoeaibot_options[max_output_tokens]" value="' . esc_attr( isset( $opts['max_output_tokens'] ) ? $opts['max_output_tokens'] : 650 ) . '">';
    echo '</td></tr>';

    // ── Performance ──────────────────────────────────────────────────────────
    echo '<tr><th colspan="2" style="padding-top:18px;padding-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#646970;border-bottom:1px solid #dcdcde;">Performance & Security</th></tr>';

    echo '<tr><th scope="row">Rate limit (per IP / hour)</th><td>';
    echo '<input type="number" min="10" max="600" name="zoeaibot_options[rate_limit_per_hour]" value="' . esc_attr( isset( $opts['rate_limit_per_hour'] ) ? $opts['rate_limit_per_hour'] : 60 ) . '">';
    echo '</td></tr>';

    $cache_on = ! isset( $opts['enable_cache'] ) || ! empty( $opts['enable_cache'] );
    echo '<tr><th scope="row">Response cache</th><td>';
    echo '<label><input type="checkbox" name="zoeaibot_options[enable_cache]" value="1" ' . checked( true, $cache_on, false ) . '> Cache answers &amp; query embeddings</label>';
    echo '<p class="description">Speeds up repeat questions, cuts API cost. Auto-clears on re-index.</p>';
    echo '</td></tr>';

    // ── Auto Re-index ────────────────────────────────────────────────────────
    echo '<tr><th colspan="2" style="padding-top:18px;padding-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#646970;border-bottom:1px solid #dcdcde;">Auto Re-index</th></tr>';

    $v = isset( $opts['auto_reindex_schedule'] ) ? $opts['auto_reindex_schedule'] : 'daily';
    echo '<tr><th scope="row">Schedule</th><td>';
    echo '<select name="zoeaibot_options[auto_reindex_schedule]">';
    echo '<option value="off"'    . selected( $v, 'off',    false ) . '>Off (manual only)</option>';
    echo '<option value="daily"'  . selected( $v, 'daily',  false ) . '>Daily</option>';
    echo '<option value="weekly"' . selected( $v, 'weekly', false ) . '>Weekly</option>';
    echo '</select>';
    echo '<p class="description">Uses WP-Cron. Needs real site traffic (or a server cron) to fire.</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">Time (IST)</th><td>';
    echo '<input type="text" class="regular-text" name="zoeaibot_options[auto_reindex_time]" value="' . esc_attr( isset( $opts['auto_reindex_time'] ) ? $opts['auto_reindex_time'] : '16:00' ) . '" placeholder="16:00">';
    echo '<p class="description">24h format, e.g. <code>16:00</code></p>';
    echo '</td></tr>';

    $lr = isset( $opts['last_auto_index_run'] )     ? $opts['last_auto_index_run']     : '';
    $ls = isset( $opts['last_auto_index_status'] )  ? $opts['last_auto_index_status']  : '';
    $lm = isset( $opts['last_auto_index_message'] ) ? $opts['last_auto_index_message'] : '';
    echo '<tr><th scope="row">Last run</th><td>';
    echo '<strong>' . ( $lr ? esc_html( $lr ) : '&mdash;' ) . '</strong>';
    if ( $ls ) echo ' <span style="opacity:.7">(' . esc_html( $ls ) . ')</span>';
    if ( $lm ) echo '<div style="margin-top:5px;max-width:700px;">' . esc_html( $lm ) . '</div>';
    echo '</td></tr>';

    // ── Lead Capture ─────────────────────────────────────────────────────────
    echo '<tr><th colspan="2" style="padding-top:18px;padding-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#646970;border-bottom:1px solid #dcdcde;">Lead Capture</th></tr>';

    echo '<tr><th scope="row">Lead CTA text</th><td>';
    echo '<input type="text" class="large-text" name="zoeaibot_options[lead_cta_text]" value="' . esc_attr( isset( $opts['lead_cta_text'] ) ? $opts['lead_cta_text'] : '' ) . '">';
    echo '</td></tr>';

    echo '<tr><th scope="row">Notification email</th><td>';
    echo '<input type="email" class="regular-text" name="zoeaibot_options[lead_notify_email]" value="' . esc_attr( isset( $opts['lead_notify_email'] ) ? $opts['lead_notify_email'] : get_option( 'admin_email' ) ) . '">';
    echo '</td></tr>';

    echo '<tr><th scope="row">Lead magnet URL</th><td>';
    echo '<input type="url" class="large-text" name="zoeaibot_options[lead_magnet_url]" value="' . esc_attr( isset( $opts['lead_magnet_url'] ) ? $opts['lead_magnet_url'] : '' ) . '">';
    echo '<p class="description">Emailed to the visitor after they submit the lead form.</p>';
    echo '</td></tr>';

    echo '</table>';
    submit_button( 'Save settings' );
    echo '</form>';

    endif; // settings tab

    // ══════════════════════════════════════════════════════════════
    // TAB 2 — INDEX PAGES
    // ══════════════════════════════════════════════════════════════
    if ( $active === 'index' ) :

    global $wpdb;
    $t = zoeaibot_tables();

    $pages        = get_posts( array(
        'post_type'   => 'page',
        'post_status' => 'publish',
        'numberposts' => 200,
        'orderby'     => 'title',
        'order'       => 'ASC',
    ) );
    $selected     = isset( $opts['indexed_post_ids'] ) && is_array( $opts['indexed_post_ids'] ) ? $opts['indexed_post_ids'] : array();
    $selected_int = array_map( 'intval', $selected );
    $total_pages  = count( $pages );
    $chunk_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['chunks']} WHERE embedding IS NOT NULL" );

    echo '<div style="margin-top:16px;">';
    echo '<p>Select published pages for the bot\'s knowledge base, then click <strong>Index now</strong>.</p>';

    // Status banner
    if ( $chunk_count === 0 ) {
        echo '<div style="padding:10px 14px;background:#fff8e1;border:1px solid #f6c90e;border-left:4px solid #f6c90e;border-radius:6px;margin-bottom:16px;max-width:780px;">';
        echo '<strong>⚠️ Not indexed yet</strong> — The bot answers "I don\'t know" until you index content. Select pages below and click <strong>Index now</strong>.';
        echo '</div>';
    } else {
        echo '<div style="padding:10px 14px;background:#f0fdf4;border:1px solid #86efac;border-left:4px solid #22c55e;border-radius:6px;margin-bottom:16px;max-width:780px;">';
        echo '✅ <strong>' . number_format( $chunk_count ) . '</strong> chunk(s) indexed and ready. Re-index after updating content.';
        echo '</div>';
    }

    // Page selection form
    echo '<form method="post" action="options.php">';
    settings_fields( 'zoeaibot_settings' );

    // Select All toolbar
    $all_checked = ( count( $selected_int ) === $total_pages && $total_pages > 0 );
    echo '<div style="display:flex;align-items:center;gap:16px;margin-bottom:14px;padding:10px 14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;max-width:900px;">';
    echo '<label style="display:flex;align-items:center;gap:8px;font-weight:600;cursor:pointer;margin:0;">';
    echo '<input type="checkbox" id="zoeaibot-select-all" ' . checked( $all_checked, true, false ) . ' style="width:16px;height:16px;">';
    echo 'Select all pages';
    echo '</label>';
    echo '<span style="color:#646970;font-size:13px;" id="zoeaibot-selected-count">' . count( $selected_int ) . ' of ' . $total_pages . ' selected</span>';
    echo '</div>';

    echo '<div style="display:flex;flex-wrap:wrap;gap:10px;max-width:900px;margin-bottom:16px;" id="zoeaibot-page-list">';
    foreach ( $pages as $p ) {
        $checked = in_array( (int) $p->ID, $selected_int, true );
        echo '<label style="min-width:260px;display:flex;gap:8px;align-items:flex-start;cursor:pointer;">';
        echo '<input type="checkbox" class="zoeaibot-page-cb" name="zoeaibot_options[indexed_post_ids][]" value="' . (int) $p->ID . '" ' . checked( $checked, true, false ) . '>';
        echo '<span>' . esc_html( $p->post_title ) . '</span>';
        echo '</label>';
    }
    echo '</div>';

    echo '<script>
(function(){
    var sel  = document.getElementById("zoeaibot-select-all");
    var cnt  = document.getElementById("zoeaibot-selected-count");
    var list = document.getElementById("zoeaibot-page-list");
    var tot  = ' . (int) $total_pages . ';
    function upd(){
        var n = list.querySelectorAll(".zoeaibot-page-cb:checked").length;
        cnt.textContent = n + " of " + tot + " selected";
        sel.indeterminate = ( n > 0 && n < tot );
        sel.checked = ( n === tot );
    }
    sel.addEventListener("change", function(){
        list.querySelectorAll(".zoeaibot-page-cb").forEach(function(c){ c.checked = sel.checked; });
        upd();
    });
    list.addEventListener("change", function(e){
        if ( e.target && e.target.classList.contains("zoeaibot-page-cb") ) upd();
    });
})();
</script>';

    submit_button( 'Save selected pages', 'primary', 'submit', true, array( 'style' => 'margin-right:8px;' ) );
    echo '</form>';

    // Index now — separate form (different action)
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-top:-4px;">';
    wp_nonce_field( 'zoeaibot_index_action' );
    echo '<input type="hidden" name="action" value="zoeaibot_index">';
    submit_button( 'Index now (create/update embeddings)', 'primary' );
    echo '</form>';

    echo '</div>';

    endif; // index tab

    echo '</div>'; // .wrap
}

// ─── Leads page ───────────────────────────────────────────────────────────────

function zoeaibot_admin_leads_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    global $wpdb;
    $t = zoeaibot_tables();

    $email     = isset( $_GET['email'] )     ? sanitize_text_field( wp_unslash( $_GET['email'] ) )     : '';
    $date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
    $date_to   = isset( $_GET['date_to'] )   ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) )   : '';

    $where  = array();
    $params = array();

    if ( $email ) {
        $where[]  = 'email LIKE %s';
        $params[] = '%' . $wpdb->esc_like( $email ) . '%';
    }
    if ( $date_from ) {
        $where[]  = 'created_at >= %s';
        $params[] = $date_from . ' 00:00:00';
    }
    if ( $date_to ) {
        $where[]  = 'created_at <= %s';
        $params[] = $date_to . ' 23:59:59';
    }

    $limit              = 200;
    $params_with_limit  = array_merge( $params, array( $limit ) );

    $base_sql = "SELECT id, name, email, phone, company, requirement, transcript, page_url, created_at FROM {$t['leads']}";

    if ( ! empty( $where ) ) {
        $sql = $base_sql . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $params_with_limit ), ARRAY_A );
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( $base_sql . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A );
    }

    $base_export   = admin_url( 'admin-post.php?action=zoeaibot_export_leads' );
    $export_args   = array();
    if ( $email )     $export_args['email']     = $email;
    if ( $date_from ) $export_args['date_from'] = $date_from;
    if ( $date_to )   $export_args['date_to']   = $date_to;

    $export_url    = wp_nonce_url( add_query_arg( $export_args, $base_export ), 'zoeaibot_export_leads' );
    $export_7d_url = wp_nonce_url( add_query_arg( array( 'range' => '7d' ), $base_export ), 'zoeaibot_export_leads' );
    $reset_url     = admin_url( 'admin.php?page=zoeaibot-leads' );

    echo '<div class="wrap"><h1>Chatbot Leads</h1>';

    if ( isset( $_GET['deleted'] ) ) {
        echo '<div class="notice notice-success is-dismissible"><p>Lead deleted.</p></div>';
    }

    echo '<p>Latest leads captured from the chatbot.</p>';

    // Filter form
    echo '<form method="get" style="margin:12px 0 14px;">';
    echo '<input type="hidden" name="page" value="zoeaibot-leads">';
    echo '<label style="margin-right:10px;">Email contains<br>';
    echo '<input type="text" name="email" value="' . esc_attr( $email ) . '" class="regular-text" placeholder="example@domain.com"></label>';
    echo '<label style="margin-right:10px;">Date from<br>';
    echo '<input type="date" name="date_from" value="' . esc_attr( $date_from ) . '"></label>';
    echo '<label style="margin-right:10px;">Date to<br>';
    echo '<input type="date" name="date_to" value="' . esc_attr( $date_to ) . '"></label>';
    echo '<p style="margin-top:10px;">';
    echo '<button class="button button-primary" type="submit">Filter</button> ';
    echo '<a class="button" href="' . esc_url( $reset_url ) . '">Reset</a> ';
    echo '<a class="button button-secondary" href="' . esc_url( $export_url ) . '">Export CSV (filtered)</a> ';
    echo '<a class="button" href="' . esc_url( $export_7d_url ) . '">Export last 7 days</a>';
    echo '</p></form>';

    if ( empty( $rows ) ) {
        echo '<div class="notice notice-info"><p>No leads found.</p></div></div>';
        return;
    }

    echo '<table class="widefat fixed striped">';
    echo '<thead><tr>';
    echo '<th style="width:140px;">Date</th>';
    echo '<th style="width:170px;">Name</th>';
    echo '<th style="width:210px;">Email</th>';
    echo '<th style="width:130px;">Phone</th>';
    echo '<th style="width:160px;">Company</th>';
    echo '<th>Details</th>';
    echo '<th style="width:80px;">Action</th>';
    echo '</tr></thead><tbody>';

    foreach ( $rows as $r ) {
        $id         = (int) $r['id'];
        $date       = esc_html( $r['created_at'] );
        $name       = esc_html( $r['name'] );
        $email_v    = esc_html( $r['email'] );
        $phone      = esc_html( $r['phone'] );
        $company    = esc_html( $r['company'] );
        $req        = esc_html( $r['requirement'] );
        $page       = esc_url( $r['page_url'] );
        $transcript = esc_html( $r['transcript'] );

        $del_url = wp_nonce_url(
            add_query_arg( array( 'action' => 'zoeaibot_delete_lead', 'lead_id' => $id ), admin_url( 'admin-post.php' ) ),
            'zoeaibot_delete_lead_' . $id
        );

        echo '<tr>';
        echo '<td>' . $date . '</td>';
        echo '<td>' . $name . '</td>';
        echo '<td><a href="mailto:' . esc_attr( $r['email'] ) . '">' . $email_v . '</a></td>';
        echo '<td>' . $phone . '</td>';
        echo '<td>' . $company . '</td>';
        echo '<td><details><summary style="cursor:pointer;">View</summary>';
        if ( $page ) {
            echo '<p><strong>Page:</strong> <a href="' . $page . '" target="_blank" rel="noopener noreferrer">' . $page . '</a></p>';
        }
        if ( $req ) {
            echo '<p><strong>Requirement:</strong><br>' . nl2br( $req ) . '</p>';
        }
        if ( $transcript ) {
            echo '<p><strong>Transcript:</strong></p>';
            echo '<pre style="white-space:pre-wrap;max-height:260px;overflow:auto;background:#f6f7f7;padding:10px;border:1px solid #dcdcde;border-radius:6px;">' . $transcript . '</pre>';
        }
        echo '</details></td>';
        echo '<td><a class="button button-small" href="' . esc_url( $del_url ) . '" onclick="return confirm(\'Delete this lead?\');">Delete</a></td>';
        echo '</tr>';
    }

    echo '</tbody></table></div>';
}

// ─── Feedback page ────────────────────────────────────────────────────────────

function zoeaibot_admin_feedback_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    global $wpdb;
    $t = zoeaibot_tables();

    $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['feedback']}" );
    $up    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['feedback']} WHERE rating = 1" );
    $down  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['feedback']} WHERE rating = -1" );
    $rate  = $total > 0 ? round( ( $up / $total ) * 100 ) : 0;

    echo '<div class="wrap"><h1>Chatbot Feedback</h1>';
    echo '<p>How visitors rated the bot\'s answers. Use the thumbs-down items to find content gaps.</p>';

    // Summary cards
    echo '<div style="display:flex;gap:14px;flex-wrap:wrap;margin:16px 0 22px;">';
    $cards = array(
        array( 'Total ratings', number_format( $total ), '#2271b1' ),
        array( 'Helpful 👍',    number_format( $up ),    '#1a9d54' ),
        array( 'Not helpful 👎', number_format( $down ), '#d63638' ),
        array( 'Satisfaction',  $rate . '%',             '#6366f1' ),
    );
    foreach ( $cards as $c ) {
        echo '<div style="flex:1;min-width:150px;background:#fff;border:1px solid #dcdcde;border-left:4px solid ' . esc_attr( $c[2] ) . ';border-radius:8px;padding:14px 16px;">';
        echo '<div style="font-size:12px;color:#646970;text-transform:uppercase;letter-spacing:.04em;">' . esc_html( $c[0] ) . '</div>';
        echo '<div style="font-size:26px;font-weight:700;margin-top:4px;color:#1d2327;">' . esc_html( $c[1] ) . '</div>';
        echo '</div>';
    }
    echo '</div>';

    if ( $total === 0 ) {
        echo '<div class="notice notice-info"><p>No feedback yet. Once visitors rate answers with 👍 / 👎, results appear here.</p></div></div>';
        return;
    }

    // Filter: all / down only
    $show = isset( $_GET['show'] ) ? sanitize_text_field( wp_unslash( $_GET['show'] ) ) : 'all';
    $base = admin_url( 'admin.php?page=zoeaibot-feedback' );
    echo '<p>';
    echo '<a class="button ' . ( $show !== 'down' ? 'button-primary' : '' ) . '" href="' . esc_url( $base ) . '">All</a> ';
    echo '<a class="button ' . ( $show === 'down' ? 'button-primary' : '' ) . '" href="' . esc_url( add_query_arg( 'show', 'down', $base ) ) . '">Needs attention (👎)</a>';
    echo '</p>';

    $where = ( $show === 'down' ) ? 'WHERE rating = -1' : '';
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
    $sql  = "SELECT rating, question, answer, page_url, created_at FROM {$t['feedback']} {$where} ORDER BY id DESC LIMIT %d";
    $rows = $wpdb->get_results( $wpdb->prepare( $sql, 200 ), ARRAY_A );

    echo '<table class="widefat fixed striped"><thead><tr>';
    echo '<th style="width:140px;">Date</th>';
    echo '<th style="width:70px;">Rating</th>';
    echo '<th>Question</th>';
    echo '<th>Answer</th>';
    echo '</tr></thead><tbody>';

    foreach ( $rows as $r ) {
        $badge = ( (int) $r['rating'] === 1 )
            ? '<span style="color:#1a9d54;font-weight:600;">👍</span>'
            : '<span style="color:#d63638;font-weight:600;">👎</span>';
        echo '<tr>';
        echo '<td>' . esc_html( $r['created_at'] ) . '</td>';
        echo '<td>' . $badge . '</td>';
        echo '<td>' . esc_html( $r['question'] ) . '</td>';
        echo '<td><details><summary style="cursor:pointer;">View</summary><div style="margin-top:6px;white-space:pre-wrap;">' . esc_html( $r['answer'] ) . '</div>';
        if ( $r['page_url'] ) {
            echo '<p style="margin-top:6px;"><a href="' . esc_url( $r['page_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $r['page_url'] ) . '</a></p>';
        }
        echo '</details></td>';
        echo '</tr>';
    }

    echo '</tbody></table></div>';
}
