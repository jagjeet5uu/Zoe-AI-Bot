<?php
/**
 * Content ingestion — batched background queue system.
 * Processes 5 pages per cron run to avoid timeouts on any host.
 * PHP compatibility: 7.4 – 8.x
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// ─── Text helpers ─────────────────────────────────────────────────────────────

function zoeaibot_clean_text( $html ) {
    $html = apply_filters( 'the_content', $html );
    $text = wp_strip_all_tags( $html, true );
    $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = preg_replace( '/\s+/', ' ', $text );
    return trim( $text );
}

function zoeaibot_chunk_text( $text, $max_chars = 2200 ) {
    if ( ! $text ) return array();
    $paras = preg_split( '/(\r\n|\r|\n)+/', $text );
    if ( count( $paras ) <= 1 ) {
        $paras = preg_split( '/(?<=[\.!\?])\s+/', $text );
    }
    $chunks = array();
    $buf    = '';
    foreach ( $paras as $p ) {
        $p = trim( $p );
        if ( $p === '' ) continue;
        if ( mb_strlen( $buf . ' ' . $p ) > $max_chars ) {
            if ( $buf !== '' ) { $chunks[] = trim( $buf ); $buf = ''; }
            while ( mb_strlen( $p ) > $max_chars ) {
                $chunks[] = trim( mb_substr( $p, 0, $max_chars ) );
                $p = mb_substr( $p, $max_chars );
            }
        }
        $buf .= ( $buf === '' ? '' : ' ' ) . $p;
    }
    if ( trim( $buf ) !== '' ) $chunks[] = trim( $buf );
    return $chunks;
}

function zoeaibot_fetch_rendered_page_text( $url ) {
    $res = wp_remote_get( $url, array(
        'timeout' => 20,
        'headers' => array( 'User-Agent' => 'ZoeAIBot/1.0 (+WordPress)' ),
    ) );
    if ( is_wp_error( $res ) ) return '';
    $code = wp_remote_retrieve_response_code( $res );
    if ( $code < 200 || $code >= 300 ) return '';
    $html = wp_remote_retrieve_body( $res );
    if ( ! $html ) return '';
    $html = preg_replace( '#<script[^>]*>.*?</script>#is', ' ', $html );
    $html = preg_replace( '#<style[^>]*>.*?</style>#is',   ' ', $html );
    $html = preg_replace( '#<noscript[^>]*>.*?</noscript>#is', ' ', $html );
    if ( preg_match( '#<main[^>]*>(.*?)</main>#is', $html, $m ) ) {
        $html = $m[1];
    } elseif ( preg_match( '#<body[^>]*>(.*?)</body>#is', $html, $m2 ) ) {
        $html = $m2[1];
    }
    $text = wp_strip_all_tags( $html, true );
    $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = preg_replace( '/\s+/', ' ', $text );
    return trim( $text );
}

function zoeaibot_vector_norm( $vec ) {
    $sum = 0.0;
    foreach ( $vec as $v ) { $sum += (float) $v * (float) $v; }
    return sqrt( $sum );
}

function zoeaibot_get_indexed_post_types() {
    $opts  = get_option( 'zoeaibot_options', array() );
    $types = isset( $opts['indexed_post_types'] ) && is_array( $opts['indexed_post_types'] )
        ? $opts['indexed_post_types'] : array( 'page' );
    return array_filter( array_map( 'sanitize_key', $types ) );
}

// ─── Progress transient ───────────────────────────────────────────────────────

function zoeaibot_progress_set( $data ) {
    set_transient( 'zoeaibot_index_progress', $data, 10 * MINUTE_IN_SECONDS );
}

function zoeaibot_progress_get() {
    $d = get_transient( 'zoeaibot_index_progress' );
    return is_array( $d ) ? $d : array( 'status' => 'idle', 'message' => '', 'done' => 0, 'total' => 0, 'pct' => 0 );
}

function zoeaibot_progress_clear() {
    delete_transient( 'zoeaibot_index_progress' );
}

// ─── Queue helpers ────────────────────────────────────────────────────────────

/**
 * Write the queue to a persistent option.
 * Queue shape: { 'pending' => [ids...], 'total' => N, 'done' => N, 'started_at' => ts }
 */
function zoeaibot_queue_set( $queue ) {
    update_option( 'zoeaibot_index_queue', $queue, false );
}

function zoeaibot_queue_get() {
    $q = get_option( 'zoeaibot_index_queue', array() );
    return is_array( $q ) ? $q : array();
}

function zoeaibot_queue_clear() {
    delete_option( 'zoeaibot_index_queue' );
}

// ─── Kick off a full index (call this from REST / button) ─────────────────────

/**
 * Enqueue all selected post IDs for background processing and schedule the
 * first batch. Returns immediately — does NOT index anything synchronously.
 *
 * @return array|WP_Error  { 'queued' => N, 'batch_size' => 5 }
 */
function zoeaibot_index_selected_content() {
    $opts     = get_option( 'zoeaibot_options', array() );
    $post_ids = isset( $opts['indexed_post_ids'] ) && is_array( $opts['indexed_post_ids'] )
                ? array_map( 'intval', $opts['indexed_post_ids'] ) : array();

    if ( empty( $post_ids ) ) {
        return new WP_Error( 'zoeaibot_no_posts', 'No pages/posts selected for indexing.', array( 'status' => 400 ) );
    }

    // Only queue published posts
    $valid = array();
    foreach ( $post_ids as $id ) {
        $p = get_post( $id );
        if ( $p && $p->post_status === 'publish' ) $valid[] = $id;
    }
    if ( empty( $valid ) ) {
        return new WP_Error( 'zoeaibot_no_posts', 'None of the selected posts are published.', array( 'status' => 400 ) );
    }

    // Clear old index for these posts
    global $wpdb;
    $t = zoeaibot_tables();
    $placeholders = implode( ',', array_fill( 0, count( $valid ), '%d' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['chunks']} WHERE post_id IN ($placeholders)", $valid ) );

    // Write queue
    $queue = array(
        'pending'    => $valid,
        'total'      => count( $valid ),
        'done'       => 0,
        'started_at' => time(),
    );
    zoeaibot_queue_set( $queue );

    // Set initial progress
    zoeaibot_progress_set( array(
        'status'  => 'running',
        'message' => 'Queued ' . count( $valid ) . ' pages. Starting first batch…',
        'done'    => 0,
        'total'   => count( $valid ),
        'pct'     => 0,
    ) );

    // Fire first batch via cron (5 seconds from now)
    wp_clear_scheduled_hook( 'zoeaibot_process_batch' );
    wp_schedule_single_event( time() + 2, 'zoeaibot_process_batch' );

    // Also call it directly right now if we can (via async loopback)
    zoeaibot_spawn_async_batch();

    return array( 'queued' => count( $valid ), 'batch_size' => 5 );
}

/**
 * Attempt a non-blocking loopback HTTP request so the first batch
 * starts within a second instead of waiting for the next page load.
 */
function zoeaibot_spawn_async_batch() {
    $url = add_query_arg( 'zoeaibot_run_batch', '1', admin_url( 'admin-ajax.php' ) );
    wp_remote_post( $url, array(
        'timeout'   => 0.01,  // fire and forget
        'blocking'  => false,
        'sslverify' => false,
        'body'      => array( 'action' => 'zoeaibot_run_batch', '_nonce' => wp_create_nonce( 'zoeaibot_batch' ) ),
    ) );
}

// AJAX hook for the loopback trigger (non-blocking)
add_action( 'wp_ajax_zoeaibot_run_batch', 'zoeaibot_ajax_run_batch' );
function zoeaibot_ajax_run_batch() {
    if ( ! check_ajax_referer( 'zoeaibot_batch', '_nonce', false ) ) wp_die();
    ignore_user_abort( true );
    if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 120 );
    zoeaibot_process_batch_runner();
    wp_die();
}

// ─── Batch processor (WP-Cron hook) ──────────────────────────────────────────

add_action( 'zoeaibot_process_batch', 'zoeaibot_process_batch_runner' );

/**
 * Process up to BATCH_SIZE posts from the queue.
 * Schedules itself again if work remains.
 */
function zoeaibot_process_batch_runner() {
    $BATCH_SIZE = 5;

    $queue = zoeaibot_queue_get();
    if ( empty( $queue ) || empty( $queue['pending'] ) ) {
        zoeaibot_queue_clear();
        return;
    }

    $opts        = get_option( 'zoeaibot_options', array() );
    $embed_model = ! empty( $opts['embed_model'] ) ? $opts['embed_model'] : 'gemini-embedding-001';
    $t           = zoeaibot_tables();

    // Take next batch
    $batch   = array_splice( $queue['pending'], 0, $BATCH_SIZE );
    $total   = $queue['total'];
    $done_so_far = $queue['done'];

    zoeaibot_progress_set( array(
        'status'  => 'running',
        'message' => 'Processing pages ' . ( $done_so_far + 1 ) . '–' . min( $done_so_far + $BATCH_SIZE, $total ) . ' of ' . $total . '…',
        'done'    => $done_so_far,
        'total'   => $total,
        'pct'     => $total > 0 ? (int) round( ( $done_so_far / $total ) * 100 ) : 0,
    ) );

    // Process this batch
    $chunk_rows  = array();
    $batch_done  = 0;

    foreach ( $batch as $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) { $batch_done++; continue; }

        $url   = get_permalink( $post_id );
        $title = get_the_title( $post_id );
        $text  = zoeaibot_clean_text( $post->post_content );

        if ( ! $text || mb_strlen( $text ) < 120 ) {
            $fallback = zoeaibot_fetch_rendered_page_text( $url );
            if ( $fallback && mb_strlen( $fallback ) > mb_strlen( (string) $text ) ) {
                $text = $fallback;
            }
        }
        $batch_done++;
        if ( ! $text ) continue;

        $chunks = zoeaibot_chunk_text( $text, 2200 );
        $hash   = hash( 'sha256', $text );
        foreach ( $chunks as $i => $chunk ) {
            $chunk_rows[] = array(
                'post_id'      => $post_id,
                'url'          => $url,
                'title'        => $title,
                'chunk_index'  => (int) $i,
                'chunk_text'   => $chunk,
                'content_hash' => $hash,
            );
        }
    }

    // Embed the chunks from this batch
    if ( ! empty( $chunk_rows ) ) {
        $embed_batch = 20;
        $all_vectors = array();

        for ( $i = 0; $i < count( $chunk_rows ); $i += $embed_batch ) {
            $slice = array_slice( $chunk_rows, $i, $embed_batch );
            $texts = array_map( function( $r ) { return $r['chunk_text']; }, $slice );
            $emb   = zoeaibot_embed_texts( $texts, $embed_model );

            if ( is_wp_error( $emb ) ) {
                // On API error: requeue this batch, pause 10s, try again
                array_splice( $queue['pending'], 0, 0, $batch );
                zoeaibot_queue_set( $queue );
                zoeaibot_progress_set( array(
                    'status'  => 'running',
                    'message' => '⚠️ API error — retrying: ' . $emb->get_error_message(),
                    'done'    => $done_so_far,
                    'total'   => $total,
                    'pct'     => $total > 0 ? (int) round( ( $done_so_far / $total ) * 100 ) : 0,
                ) );
                wp_schedule_single_event( time() + 15, 'zoeaibot_process_batch' );
                return;
            }

            foreach ( (array) $emb['data'] as $item ) {
                $vec = isset( $item['embedding'] ) ? $item['embedding'] : null;
                if ( is_array( $vec ) ) $all_vectors[] = $vec;
            }
        }

        // Save to DB
        global $wpdb;
        foreach ( $chunk_rows as $idx => $row ) {
            if ( ! isset( $all_vectors[ $idx ] ) ) continue;
            $vec  = $all_vectors[ $idx ];
            $norm = zoeaibot_vector_norm( $vec );
            $wpdb->insert( $t['chunks'], array(
                'post_id'      => $row['post_id'],
                'url'          => $row['url'],
                'title'        => $row['title'],
                'chunk_index'  => $row['chunk_index'],
                'chunk_text'   => $row['chunk_text'],
                'content_hash' => $row['content_hash'],
                'embedding'    => wp_json_encode( $vec ),
                'emb_norm'     => $norm,
            ), array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%f' ) );
        }
    }

    // Update queue state
    $new_done           = $done_so_far + $batch_done;
    $queue['done']      = $new_done;
    // pending was already spliced above
    zoeaibot_queue_set( $queue );

    if ( ! empty( $queue['pending'] ) ) {
        // More batches to go — update progress and schedule next batch
        $pct = $total > 0 ? (int) round( ( $new_done / $total ) * 100 ) : 0;
        zoeaibot_progress_set( array(
            'status'  => 'running',
            'message' => 'Indexed ' . $new_done . ' of ' . $total . ' pages (' . $pct . '%)…',
            'done'    => $new_done,
            'total'   => $total,
            'pct'     => $pct,
        ) );
        // Next batch in 3 seconds
        wp_schedule_single_event( time() + 3, 'zoeaibot_process_batch' );
        zoeaibot_spawn_async_batch();
    } else {
        // All done!
        update_option( 'zoeaibot_index_gen', (int) get_option( 'zoeaibot_index_gen', 0 ) + 1 );
        zoeaibot_queue_clear();
        zoeaibot_progress_set( array(
            'status'  => 'done',
            'message' => '✅ Done! Indexed ' . $total . ' pages successfully.',
            'done'    => $total,
            'total'   => $total,
            'pct'     => 100,
        ) );

        // Write final status to options so it shows in the admin
        $opts = get_option( 'zoeaibot_options', array() );
        $dt   = new DateTime( 'now', new DateTimeZone( 'Asia/Kolkata' ) );
        $opts['last_auto_index_run']     = $dt->format( 'Y-m-d H:i:s' ) . ' IST';
        $opts['last_auto_index_status']  = 'ok';
        $opts['last_auto_index_message'] = 'Indexed ' . $total . ' pages in background.';
        update_option( 'zoeaibot_options', $opts );
    }
}

// ─── Single-post indexer (used by post-save hook) ─────────────────────────────

/**
 * Index a single post immediately (used for post-save background event).
 * Lightweight enough for one post — no batching needed.
 *
 * @param int $post_id
 */
function zoeaibot_index_single_post( $post_id ) {
    global $wpdb;

    $opts        = get_option( 'zoeaibot_options', array() );
    $embed_model = ! empty( $opts['embed_model'] ) ? $opts['embed_model'] : 'gemini-embedding-001';
    $t           = zoeaibot_tables();

    $post = get_post( $post_id );
    if ( ! $post || $post->post_status !== 'publish' ) return;

    $url   = get_permalink( $post_id );
    $title = get_the_title( $post_id );
    $text  = zoeaibot_clean_text( $post->post_content );

    if ( ! $text || mb_strlen( $text ) < 120 ) {
        $fallback = zoeaibot_fetch_rendered_page_text( $url );
        if ( $fallback && mb_strlen( $fallback ) > mb_strlen( (string) $text ) ) {
            $text = $fallback;
        }
    }
    if ( ! $text ) return;

    $chunks = zoeaibot_chunk_text( $text, 2200 );
    $hash   = hash( 'sha256', $text );

    // Delete old chunks for this post
    $wpdb->delete( $t['chunks'], array( 'post_id' => (int) $post_id ), array( '%d' ) );

    // Embed
    $chunk_texts = array_map( function( $c ) { return $c; }, $chunks );
    $emb = zoeaibot_embed_texts( $chunk_texts, $embed_model );
    if ( is_wp_error( $emb ) ) return;

    foreach ( $chunks as $i => $chunk ) {
        $vec = isset( $emb['data'][ $i ]['embedding'] ) ? $emb['data'][ $i ]['embedding'] : null;
        if ( ! is_array( $vec ) ) continue;
        $norm = zoeaibot_vector_norm( $vec );
        $wpdb->insert( $t['chunks'], array(
            'post_id'      => (int) $post_id,
            'url'          => $url,
            'title'        => $title,
            'chunk_index'  => $i,
            'chunk_text'   => $chunk,
            'content_hash' => $hash,
            'embedding'    => wp_json_encode( $vec ),
            'emb_norm'     => $norm,
        ), array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%f' ) );
    }
}

// ─── Retrieval ────────────────────────────────────────────────────────────────

function zoeaibot_cosine_similarity( $a, $a_norm, $b, $b_norm ) {
    if ( $a_norm == 0.0 || $b_norm == 0.0 ) return 0.0;
    $dot = 0.0;
    $n   = min( count( $a ), count( $b ) );
    for ( $i = 0; $i < $n; $i++ ) {
        $dot += (float) $a[ $i ] * (float) $b[ $i ];
    }
    return $dot / ( $a_norm * $b_norm );
}

function zoeaibot_retrieve_context( $query_vec, $query_norm, $top_k, $threshold, $page_url = '' ) {
    global $wpdb;
    $t = zoeaibot_tables();

    $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['chunks']} WHERE embedding IS NOT NULL" );
    if ( $count > 5000 ) {
        return zoeaibot_retrieve_fulltext_fallback( $query_vec, $top_k, $t );
    }

    $rows = $wpdb->get_results(
        "SELECT id, url, title, chunk_text, embedding, emb_norm FROM {$t['chunks']} WHERE embedding IS NOT NULL",
        ARRAY_A
    );

    $current_path = '';
    if ( $page_url ) {
        $parsed = wp_parse_url( $page_url );
        $current_path = isset( $parsed['path'] ) ? rtrim( $parsed['path'], '/' ) : '';
    }

    $scored_above = array();
    $scored_all   = array();

    foreach ( $rows as $r ) {
        $vec = json_decode( $r['embedding'], true );
        if ( ! is_array( $vec ) ) continue;
        $sim = zoeaibot_cosine_similarity( $query_vec, $query_norm, $vec, (float) $r['emb_norm'] );

        if ( $current_path && $r['url'] ) {
            $chunk_parsed = wp_parse_url( $r['url'] );
            $chunk_path   = isset( $chunk_parsed['path'] ) ? rtrim( $chunk_parsed['path'], '/' ) : '';
            if ( $chunk_path && $chunk_path === $current_path ) {
                $sim = min( 1.0, $sim + 0.15 );
            }
        }

        $item = array( 'sim' => $sim, 'url' => $r['url'], 'title' => $r['title'], 'chunk_text' => $r['chunk_text'] );
        $scored_all[] = $item;
        if ( $sim >= $threshold ) $scored_above[] = $item;
    }

    $sorter = function( $x, $y ) { return $y['sim'] <=> $x['sim']; };

    if ( ! empty( $scored_above ) ) {
        usort( $scored_above, $sorter );
        return array_slice( $scored_above, 0, $top_k );
    }
    if ( ! empty( $scored_all ) ) {
        usort( $scored_all, $sorter );
        if ( $scored_all[0]['sim'] >= 0.25 ) {
            return array_slice( $scored_all, 0, $top_k );
        }
    }
    return array();
}

function zoeaibot_retrieve_fulltext_fallback( $query_vec, $top_k, $t ) {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT url, title, chunk_text FROM {$t['chunks']} ORDER BY id DESC LIMIT %d", $top_k
    ), ARRAY_A );
    $out = array();
    foreach ( (array) $rows as $r ) {
        $out[] = array( 'sim' => 0.5, 'url' => $r['url'], 'title' => $r['title'], 'chunk_text' => $r['chunk_text'] );
    }
    return $out;
}
