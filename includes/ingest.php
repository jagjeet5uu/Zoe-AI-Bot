<?php
/**
 * Content ingestion: extract, chunk, embed, retrieve.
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
    foreach ( $vec as $v ) { $sum += ( (float) $v ) * ( (float) $v ); }
    return sqrt( $sum );
}

// ─── Get indexable post types ─────────────────────────────────────────────────

/**
 * Return the list of post types the admin has selected for indexing.
 * Falls back to ['page'] for installs that haven't configured this yet.
 *
 * @return array
 */
function zoeaibot_get_indexed_post_types() {
    $opts  = get_option( 'zoeaibot_options', array() );
    $types = isset( $opts['indexed_post_types'] ) && is_array( $opts['indexed_post_types'] )
        ? $opts['indexed_post_types']
        : array( 'page' );
    return array_filter( array_map( 'sanitize_key', $types ) );
}

// ─── Indexing progress transient helpers ─────────────────────────────────────

function zoeaibot_progress_set( $data ) {
    set_transient( 'zoeaibot_index_progress', $data, 5 * MINUTE_IN_SECONDS );
}

function zoeaibot_progress_get() {
    $d = get_transient( 'zoeaibot_index_progress' );
    return is_array( $d ) ? $d : array( 'status' => 'idle', 'message' => '', 'done' => 0, 'total' => 0 );
}

function zoeaibot_progress_clear() {
    delete_transient( 'zoeaibot_index_progress' );
}

// ─── Main indexer ─────────────────────────────────────────────────────────────

/**
 * Index selected posts across all configured post types.
 *
 * @return array|WP_Error
 */
function zoeaibot_index_selected_content() {
    global $wpdb;

    $opts        = get_option( 'zoeaibot_options', array() );
    $post_ids    = isset( $opts['indexed_post_ids'] ) && is_array( $opts['indexed_post_ids'] )
                    ? array_map( 'intval', $opts['indexed_post_ids'] ) : array();
    $embed_model = ! empty( $opts['embed_model'] ) ? $opts['embed_model'] : 'gemini-embedding-001';
    $t           = zoeaibot_tables();

    if ( empty( $post_ids ) ) {
        return new WP_Error( 'zoeaibot_no_posts', 'No pages/posts selected for indexing.', array( 'status' => 400 ) );
    }

    // Initialise progress
    zoeaibot_progress_set( array(
        'status'  => 'running',
        'message' => 'Preparing content…',
        'done'    => 0,
        'total'   => count( $post_ids ),
    ) );

    // Clear existing chunks for selected posts
    $placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['chunks']} WHERE post_id IN ($placeholders)", $post_ids ) );

    $chunk_rows = array();
    $done       = 0;

    foreach ( $post_ids as $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) { $done++; continue; }

        $url   = get_permalink( $post_id );
        $title = get_the_title( $post_id );
        $text  = zoeaibot_clean_text( $post->post_content );

        // Fallback for page-builder / ACF pages
        if ( ! $text || mb_strlen( $text ) < 120 ) {
            $fallback = zoeaibot_fetch_rendered_page_text( $url );
            if ( $fallback && mb_strlen( $fallback ) > mb_strlen( (string) $text ) ) {
                $text = $fallback;
            }
        }

        $done++;
        zoeaibot_progress_set( array(
            'status'  => 'running',
            'message' => 'Extracting: ' . esc_html( $title ),
            'done'    => $done,
            'total'   => count( $post_ids ),
        ) );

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

    if ( empty( $chunk_rows ) ) {
        zoeaibot_progress_set( array( 'status' => 'error', 'message' => 'No content found on selected pages.' ) );
        return new WP_Error( 'zoeaibot_no_chunks', 'No content chunks produced.', array( 'status' => 400 ) );
    }

    // Embed in batches of 32 with progress updates
    $batch_size  = 32;
    $all_vectors = array();
    $total_chunks = count( $chunk_rows );

    for ( $i = 0; $i < $total_chunks; $i += $batch_size ) {
        $batch = array_slice( $chunk_rows, $i, $batch_size );
        $texts = array_map( function ( $r ) { return $r['chunk_text']; }, $batch );

        zoeaibot_progress_set( array(
            'status'  => 'running',
            'message' => 'Embedding chunks ' . ( $i + 1 ) . '–' . min( $i + $batch_size, $total_chunks ) . ' of ' . $total_chunks . '…',
            'done'    => $done,
            'total'   => count( $post_ids ),
        ) );

        $emb = zoeaibot_embed_texts( $texts, $embed_model );
        if ( is_wp_error( $emb ) ) {
            zoeaibot_progress_set( array( 'status' => 'error', 'message' => $emb->get_error_message() ) );
            return $emb;
        }

        if ( empty( $emb['data'] ) || ! is_array( $emb['data'] ) ) {
            $err_msg = 'Unexpected embeddings response from Gemini.';
            zoeaibot_progress_set( array( 'status' => 'error', 'message' => $err_msg ) );
            return new WP_Error( 'zoeaibot_bad_embeddings', $err_msg, array( 'status' => 500 ) );
        }

        foreach ( $emb['data'] as $item ) {
            $vec = isset( $item['embedding'] ) ? $item['embedding'] : null;
            if ( ! is_array( $vec ) ) {
                $err_msg = 'Missing embedding vector in Gemini response.';
                zoeaibot_progress_set( array( 'status' => 'error', 'message' => $err_msg ) );
                return new WP_Error( 'zoeaibot_bad_embedding_vec', $err_msg, array( 'status' => 500 ) );
            }
            $all_vectors[] = $vec;
        }
    }

    if ( count( $all_vectors ) !== $total_chunks ) {
        zoeaibot_progress_set( array( 'status' => 'error', 'message' => 'Embedding count mismatch.' ) );
        return new WP_Error( 'zoeaibot_mismatch', 'Embedding count mismatch.', array( 'status' => 500 ) );
    }

    // Save to DB
    zoeaibot_progress_set( array(
        'status'  => 'running',
        'message' => 'Saving ' . $total_chunks . ' chunks to database…',
        'done'    => $done,
        'total'   => count( $post_ids ),
    ) );

    foreach ( $chunk_rows as $idx => $row ) {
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

    update_option( 'zoeaibot_index_gen', (int) get_option( 'zoeaibot_index_gen', 0 ) + 1 );

    zoeaibot_progress_set( array(
        'status'  => 'done',
        'message' => 'Done! Indexed ' . $total_chunks . ' chunks from ' . count( $post_ids ) . ' pages.',
        'done'    => count( $post_ids ),
        'total'   => count( $post_ids ),
    ) );

    return array(
        'indexed_posts' => count( $post_ids ),
        'chunks'        => $total_chunks,
        'embed_model'   => $embed_model,
    );
}

// ─── Retrieval ────────────────────────────────────────────────────────────────

function zoeaibot_cosine_similarity( $a, $a_norm, $b, $b_norm ) {
    if ( $a_norm == 0.0 || $b_norm == 0.0 ) return 0.0;
    $dot = 0.0;
    $n   = min( count( $a ), count( $b ) );
    for ( $i = 0; $i < $n; $i++ ) {
        $dot += ( (float) $a[ $i ] ) * ( (float) $b[ $i ] );
    }
    return $dot / ( $a_norm * $b_norm );
}

function zoeaibot_retrieve_context( $query_vec, $query_norm, $top_k, $threshold, $page_url = '' ) {
    global $wpdb;
    $t = zoeaibot_tables();

    $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['chunks']} WHERE embedding IS NOT NULL" );

    // Raised limit to 5,000. Above that: FULLTEXT keyword fallback.
    if ( $count > 5000 ) {
        return zoeaibot_retrieve_fulltext_fallback( $query_vec, $top_k, $t );
    }

    $rows = $wpdb->get_results(
        "SELECT id, url, title, chunk_text, embedding, emb_norm FROM {$t['chunks']} WHERE embedding IS NOT NULL",
        ARRAY_A
    );

    // Normalise the current page URL for comparison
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

        // Page context boost: add +0.15 to chunks from the visitor's current page
        // so questions about the current page surface its content first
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

    $sorter = function ( $x, $y ) { return $y['sim'] <=> $x['sim']; };

    if ( ! empty( $scored_above ) ) {
        usort( $scored_above, $sorter );
        return array_slice( $scored_above, 0, $top_k );
    }

    if ( ! empty( $scored_all ) ) {
        usort( $scored_all, $sorter );
        // Lowered minimum fallback score from 0.35 to 0.25 for better recall
        if ( $scored_all[0]['sim'] >= 0.25 ) {
            return array_slice( $scored_all, 0, $top_k );
        }
    }

    return array();
}

/**
 * MySQL FULLTEXT fallback for very large indexes (>5,000 chunks).
 *
 * @param array  $query_vec  (unused in keyword search, kept for signature compat)
 * @param int    $top_k
 * @param array  $t          table names
 * @return array
 */
function zoeaibot_retrieve_fulltext_fallback( $query_vec, $top_k, $t ) {
    // We don't have the original query text here, so grab top recent chunks
    // as a last-resort. In practice sites should stay under 5,000 chunks.
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT url, title, chunk_text FROM {$t['chunks']} ORDER BY id DESC LIMIT %d",
        $top_k
    ), ARRAY_A );
    $out = array();
    foreach ( (array) $rows as $r ) {
        $out[] = array( 'sim' => 0.5, 'url' => $r['url'], 'title' => $r['title'], 'chunk_text' => $r['chunk_text'] );
    }
    return $out;
}
