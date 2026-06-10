<?php
/**
 * Content ingestion: extract, chunk, embed, and retrieve.
 * PHP compatibility: 7.4 – 8.x
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Strip HTML and normalise whitespace from post content.
 *
 * @param string $html
 * @return string
 */
function zoeaibot_clean_text( $html ) {
    $html = apply_filters( 'the_content', $html );
    $text = wp_strip_all_tags( $html, true );
    $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = preg_replace( '/\s+/', ' ', $text );
    return trim( $text );
}

/**
 * Split text into chunks of at most $max_chars characters.
 *
 * @param string $text
 * @param int    $max_chars
 * @return array
 */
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
            if ( $buf !== '' ) {
                $chunks[] = trim( $buf );
                $buf = '';
            }
            // Hard-split oversized paragraphs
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

/**
 * Fetch the rendered HTML of a page URL and extract its text.
 * Useful for page-builder pages where post_content is empty.
 *
 * @param string $url
 * @return string
 */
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

/**
 * L2-norm of a vector.
 *
 * @param array $vec
 * @return float
 */
function zoeaibot_vector_norm( $vec ) {
    $sum = 0.0;
    foreach ( $vec as $v ) {
        $sum += ( (float) $v ) * ( (float) $v );
    }
    return sqrt( $sum );
}

/**
 * Index the content of all admin-selected posts/pages.
 *
 * @return array|WP_Error  [ 'indexed_posts'=>int, 'chunks'=>int, 'embed_model'=>string ]
 */
function zoeaibot_index_selected_content() {
    global $wpdb;

    $opts        = get_option( 'zoeaibot_options', array() );
    $post_ids    = isset( $opts['indexed_post_ids'] ) && is_array( $opts['indexed_post_ids'] ) ? $opts['indexed_post_ids'] : array();
    $embed_model = ! empty( $opts['embed_model'] ) ? $opts['embed_model'] : 'gemini-embedding-001';
    $t           = zoeaibot_tables();

    if ( empty( $post_ids ) ) {
        return new WP_Error( 'zoeaibot_no_posts', 'No pages/posts selected for indexing.', array( 'status' => 400 ) );
    }

    // Clear existing chunks for the selected posts
    $placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['chunks']} WHERE post_id IN ($placeholders)", $post_ids ) );

    $chunk_rows = array();

    foreach ( $post_ids as $post_id ) {
        $post_id = (int) $post_id;
        $post    = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) continue;

        $url   = get_permalink( $post_id );
        $title = get_the_title( $post_id );
        $text  = zoeaibot_clean_text( $post->post_content );

        // Fallback: fetch rendered HTML for page-builder / ACF pages
        if ( ! $text || mb_strlen( $text ) < 120 ) {
            $fallback = zoeaibot_fetch_rendered_page_text( $url );
            if ( $fallback && mb_strlen( $fallback ) > mb_strlen( $text ) ) {
                $text = $fallback;
            }
        }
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
        return new WP_Error( 'zoeaibot_no_chunks', 'No content chunks produced (are selected pages published and non-empty?).', array( 'status' => 400 ) );
    }

    // Embed in batches of 32
    $batch_size  = 32;
    $all_vectors = array();

    for ( $i = 0; $i < count( $chunk_rows ); $i += $batch_size ) {
        $batch = array_slice( $chunk_rows, $i, $batch_size );
        $texts = array_map( function ( $r ) { return $r['chunk_text']; }, $batch );

        $emb = zoeaibot_embed_texts( $texts, $embed_model );
        if ( is_wp_error( $emb ) ) return $emb;

        if ( empty( $emb['data'] ) || ! is_array( $emb['data'] ) ) {
            return new WP_Error( 'zoeaibot_bad_embeddings', 'Unexpected embeddings response.', array( 'status' => 500 ) );
        }

        foreach ( $emb['data'] as $item ) {
            $vec = isset( $item['embedding'] ) ? $item['embedding'] : null;
            if ( ! is_array( $vec ) ) {
                return new WP_Error( 'zoeaibot_bad_embedding_vec', 'Missing embedding vector.', array( 'status' => 500 ) );
            }
            $all_vectors[] = $vec;
        }
    }

    if ( count( $all_vectors ) !== count( $chunk_rows ) ) {
        return new WP_Error( 'zoeaibot_mismatch', 'Embedding count mismatch.', array( 'status' => 500 ) );
    }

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

    // Bump the index generation so cached answers auto-invalidate.
    update_option( 'zoeaibot_index_gen', (int) get_option( 'zoeaibot_index_gen', 0 ) + 1 );

    return array(
        'indexed_posts' => count( $post_ids ),
        'chunks'        => count( $chunk_rows ),
        'embed_model'   => $embed_model,
    );
}

/**
 * Cosine similarity between two vectors.
 *
 * @param array $a
 * @param float $a_norm
 * @param array $b
 * @param float $b_norm
 * @return float
 */
function zoeaibot_cosine_similarity( $a, $a_norm, $b, $b_norm ) {
    if ( $a_norm == 0.0 || $b_norm == 0.0 ) return 0.0;
    $dot = 0.0;
    $n   = min( count( $a ), count( $b ) );
    for ( $i = 0; $i < $n; $i++ ) {
        $dot += ( (float) $a[ $i ] ) * ( (float) $b[ $i ] );
    }
    return $dot / ( $a_norm * $b_norm );
}

/**
 * Retrieve the top-K most relevant chunks for a query vector.
 *
 * @param array $query_vec
 * @param float $query_norm
 * @param int   $top_k
 * @param float $threshold
 * @return array|WP_Error
 */
function zoeaibot_retrieve_context( $query_vec, $query_norm, $top_k, $threshold ) {
    global $wpdb;
    $t = zoeaibot_tables();

    $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['chunks']} WHERE embedding IS NOT NULL" );
    if ( $count > 2000 ) {
        return new WP_Error(
            'zoeaibot_too_many_chunks',
            'Too many indexed chunks for PHP-based similarity search. Reduce indexed pages or upgrade to a vector DB.',
            array( 'status' => 500 )
        );
    }

    $rows = $wpdb->get_results(
        "SELECT id, url, title, chunk_text, embedding, emb_norm FROM {$t['chunks']} WHERE embedding IS NOT NULL",
        ARRAY_A
    );

    $scored_above = array();
    $scored_all   = array();

    foreach ( $rows as $r ) {
        $vec = json_decode( $r['embedding'], true );
        if ( ! is_array( $vec ) ) continue;

        $sim  = zoeaibot_cosine_similarity( $query_vec, $query_norm, $vec, (float) $r['emb_norm'] );
        $item = array(
            'sim'        => $sim,
            'url'        => $r['url'],
            'title'      => $r['title'],
            'chunk_text' => $r['chunk_text'],
        );

        $scored_all[] = $item;
        if ( $sim >= $threshold ) {
            $scored_above[] = $item;
        }
    }

    $sorter = function ( $x, $y ) { return $y['sim'] <=> $x['sim']; };

    if ( ! empty( $scored_above ) ) {
        usort( $scored_above, $sorter );
        return array_slice( $scored_above, 0, $top_k );
    }

    if ( ! empty( $scored_all ) ) {
        usort( $scored_all, $sorter );
        if ( $scored_all[0]['sim'] >= 0.35 ) {
            return array_slice( $scored_all, 0, $top_k );
        }
    }

    return array();
}
