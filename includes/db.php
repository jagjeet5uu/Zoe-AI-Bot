<?php
/**
 * Database table helpers and install routine.
 * PHP compatibility: 7.4 – 8.x
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Return the prefixed table names used by this plugin.
 *
 * @return array
 */
function zoeaibot_tables() {
    global $wpdb;
    return array(
        'chunks'   => $wpdb->prefix . 'zoeaibot_chunks',
        'leads'    => $wpdb->prefix . 'zoeaibot_leads',
        'feedback' => $wpdb->prefix . 'zoeaibot_feedback',
    );
}

/**
 * Create (or upgrade) plugin tables and seed default options.
 * Called on activation and safe to call multiple times (dbDelta is idempotent).
 */
function zoeaibot_install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset_collate = $wpdb->get_charset_collate();
    $t               = zoeaibot_tables();

    $sql1 = "CREATE TABLE {$t['chunks']} (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        post_id       BIGINT UNSIGNED NOT NULL,
        url           TEXT            NOT NULL,
        title         TEXT            NOT NULL,
        chunk_index   INT             NOT NULL DEFAULT 0,
        chunk_text    LONGTEXT        NOT NULL,
        content_hash  VARCHAR(64)     NOT NULL DEFAULT '',
        embedding     LONGTEXT        NULL,
        emb_norm      DOUBLE          NULL,
        created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY post_id  (post_id),
        KEY content_hash (content_hash)
    ) $charset_collate;";

    $sql2 = "CREATE TABLE {$t['leads']} (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name         VARCHAR(190)    NOT NULL DEFAULT '',
        email        VARCHAR(190)    NOT NULL DEFAULT '',
        phone        VARCHAR(64)     NULL,
        company      VARCHAR(190)    NULL,
        requirement  TEXT            NULL,
        transcript   LONGTEXT        NULL,
        page_url     TEXT            NULL,
        created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY email   (email)
    ) $charset_collate;";

    $sql3 = "CREATE TABLE {$t['feedback']} (
        id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id    VARCHAR(64)     NOT NULL DEFAULT '',
        rating        TINYINT         NOT NULL DEFAULT 0,
        question      TEXT            NULL,
        answer        LONGTEXT        NULL,
        page_url      TEXT            NULL,
        created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY rating  (rating),
        KEY created_at (created_at)
    ) $charset_collate;";

    dbDelta( $sql1 );
    dbDelta( $sql2 );
    dbDelta( $sql3 );

    // Seed defaults only on fresh install
    $defaults = array(
        'auto_embed'          => 1,
        'brand_name'          => 'Zionai',
        'brand_logo_url'      => 'https://zionai.com/wp-content/themes/zion/img/logo.svg',
        'chat_icon_url'       => 'https://zionclouds.com/wp-content/uploads/2026/02/chatbot.png',
        'answer_model'        => 'gemini-2.0-flash-lite',
        'embed_model'         => 'gemini-embedding-001',
        'top_k'               => 10,
        'similarity_threshold'=> 0.45,
        'max_output_tokens'   => 650,
        'lead_cta_text'       => 'Get our Cloud Readiness Checklist + a quick proposal. Share your details and we\'ll send it.',
        'lead_notify_email'   => get_option( 'admin_email' ),
        'lead_magnet_url'     => '',
        'rate_limit_per_hour' => 60,
        'theme'               => 'light',
        'accent_color'        => '#6366f1',
        'bot_bubble_color'    => '#f1f3f9',
        'widget_position'     => 'right',
        'border_radius'       => 'rounded',
        'welcome_message'     => 'Hi! 👋 How can I help you today?',
        'auto_reindex_schedule' => 'daily',
        'auto_reindex_time'   => '16:00',
        'auto_reindex_tz'     => 'Asia/Kolkata',
        'indexed_post_types'  => array( 'page', 'post' ),
        // Auto-select all currently published pages + posts
        'indexed_post_ids'    => zoeaibot_get_all_published_ids(),
    );

    if ( ! get_option( 'zoeaibot_options' ) ) {
        add_option( 'zoeaibot_options', $defaults );
    }
}

/**
 * Get IDs of all currently published pages and posts.
 * Used to pre-select content on fresh install.
 *
 * @return array
 */
function zoeaibot_get_all_published_ids() {
    $ids = get_posts( array(
        'post_type'      => array( 'page', 'post' ),
        'post_status'    => 'publish',
        'posts_per_page' => 500,
        'fields'         => 'ids',
    ) );
    return array_map( 'intval', $ids ?: array() );
}
