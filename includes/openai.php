<?php
/**
 * Gemini API (Google AI Studio) backend.
 * File kept as openai.php for drop-in compatibility; all calls route to Gemini.
 *
 * PHP compatibility: 7.4 – 8.x
 *
 * Preferred key storage: define( 'ZOE_GEMINI_API_KEY', '...' ); in wp-config.php
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

function zoeaibot_get_openai_key() {
    if ( defined( 'ZOE_GEMINI_API_KEY' ) && ZOE_GEMINI_API_KEY ) {
        return ZOE_GEMINI_API_KEY;
    }
    // Backward-compat constant name
    if ( defined( 'ZOE_OPENAI_API_KEY' ) && ZOE_OPENAI_API_KEY ) {
        return ZOE_OPENAI_API_KEY;
    }
    $opts = get_option( 'zoeaibot_options', array() );
    if ( ! empty( $opts['gemini_api_key'] ) ) {
        return $opts['gemini_api_key'];
    }
    if ( ! empty( $opts['openai_api_key'] ) ) {
        return $opts['openai_api_key'];
    }
    return '';
}

function zoeaibot_gemini_normalize_model( $model ) {
    $model = trim( (string) $model );
    if ( $model === '' ) return '';
    if ( stripos( $model, 'models/' ) === 0 ) return $model;
    return 'models/' . $model;
}

/**
 * Low-level POST to the Gemini REST API.
 * $endpoint must start with '/', e.g. '/models/gemini-2.5-flash:generateContent'
 *
 * @param string $endpoint
 * @param array  $payload
 * @return array|WP_Error
 */
function zoeaibot_openai_post( $endpoint, $payload ) {
    $api_key = zoeaibot_get_openai_key();
    if ( ! $api_key ) {
        return new WP_Error(
            'zoeaibot_no_key',
            'Gemini API key not configured. Define ZOE_GEMINI_API_KEY in wp-config.php.',
            array( 'status' => 500 )
        );
    }

    $base = 'https://generativelanguage.googleapis.com/v1beta';
    $url  = $base . $endpoint;

    $args = array(
        'timeout' => 60,
        'headers' => array(
            'Content-Type'   => 'application/json',
            'x-goog-api-key' => $api_key,
        ),
        'body' => wp_json_encode( $payload ),
    );

    $res = wp_remote_post( $url, $args );
    if ( is_wp_error( $res ) ) return $res;

    $code = wp_remote_retrieve_response_code( $res );
    $body = wp_remote_retrieve_body( $res );
    $json = json_decode( $body, true );

    if ( $code < 200 || $code >= 300 ) {
        $msg = 'Gemini error. HTTP ' . $code;
        if ( is_array( $json ) ) {
            if ( ! empty( $json['error']['message'] ) ) $msg = $json['error']['message'];
            elseif ( ! empty( $json['message'] ) )      $msg = $json['message'];
        }
        return new WP_Error( 'zoeaibot_gemini_error', $msg, array( 'status' => 500, 'http_code' => $code, 'raw' => $body ) );
    }

    return is_array( $json ) ? $json : array();
}

/**
 * Batch-embed texts using a specific task type.
 * Returns an OpenAI-shaped array: [ 'data' => [ ['embedding' => [...]], ... ] ]
 *
 * @param array  $texts
 * @param string $model
 * @param string $taskType  RETRIEVAL_DOCUMENT | RETRIEVAL_QUERY
 * @return array|WP_Error
 */
function zoeaibot_embed_texts_with_task( $texts, $model, $taskType ) {
    $texts = array_values( array_filter(
        array_map( 'strval', (array) $texts ),
        function ( $t ) { return trim( $t ) !== ''; }
    ) );

    if ( empty( $texts ) ) return array( 'data' => array() );

    $m = zoeaibot_gemini_normalize_model( $model );
    if ( ! $m ) {
        return new WP_Error( 'zoeaibot_bad_model', 'Missing embedding model.', array( 'status' => 500 ) );
    }

    $taskType = strtoupper( trim( (string) $taskType ) );
    if ( $taskType === '' ) $taskType = 'RETRIEVAL_DOCUMENT';

    $data    = array();
    $batches = array_chunk( $texts, 20 );

    foreach ( $batches as $batch ) {
        $requests = array();
        foreach ( $batch as $t ) {
            $requests[] = array(
                'model'    => $m,
                'content'  => array( 'parts' => array( array( 'text' => $t ) ) ),
                'taskType' => $taskType,
            );
        }

        $resp = zoeaibot_openai_post( '/' . $m . ':batchEmbedContents', array( 'requests' => $requests ) );
        if ( is_wp_error( $resp ) ) return $resp;

        $embs = isset( $resp['embeddings'] ) ? $resp['embeddings'] : null;
        if ( ! is_array( $embs ) ) {
            return new WP_Error( 'zoeaibot_bad_embeddings', 'Unexpected embeddings response from Gemini.', array( 'status' => 500 ) );
        }

        foreach ( $embs as $e ) {
            $values = null;
            if ( isset( $e['values'] ) && is_array( $e['values'] ) ) {
                $values = $e['values'];
            } elseif ( isset( $e['embedding']['values'] ) && is_array( $e['embedding']['values'] ) ) {
                $values = $e['embedding']['values'];
            }
            if ( ! is_array( $values ) ) {
                return new WP_Error( 'zoeaibot_bad_embedding_vec', 'Missing embedding vector.', array( 'status' => 500 ) );
            }
            $data[] = array( 'embedding' => $values );
        }
    }

    return array( 'data' => $data );
}

/**
 * @param array  $texts
 * @param string $model
 * @return array|WP_Error
 */
function zoeaibot_embed_texts( $texts, $model ) {
    return zoeaibot_embed_texts_with_task( $texts, $model, 'RETRIEVAL_DOCUMENT' );
}

/**
 * Call the Gemini generateContent endpoint.
 * Returns an OpenAI-shaped array: [ 'output_text' => '...', 'raw' => [...] ]
 *
 * @param string $model
 * @param string $system
 * @param string $developer
 * @param array  $messages   [ ['role'=>'user|assistant','content'=>'...'], ... ]
 * @param int    $max_output_tokens
 * @return array|WP_Error
 */
function zoeaibot_generate_answer( $model, $system, $developer, $messages, $max_output_tokens ) {
    $m = zoeaibot_gemini_normalize_model( $model );
    if ( ! $m ) {
        return new WP_Error( 'zoeaibot_bad_model', 'Missing answer model.', array( 'status' => 500 ) );
    }

    $contents = array();
    foreach ( (array) $messages as $msg ) {
        if ( ! is_array( $msg ) ) continue;
        $role = ( isset( $msg['role'] ) && $msg['role'] === 'assistant' ) ? 'model' : 'user';
        $text = isset( $msg['content'] ) ? (string) $msg['content'] : '';
        if ( trim( $text ) === '' ) continue;
        $contents[] = array(
            'role'  => $role,
            'parts' => array( array( 'text' => $text ) ),
        );
    }

    if ( empty( $contents ) ) {
        $contents[] = array( 'role' => 'user', 'parts' => array( array( 'text' => 'Hello' ) ) );
    }

    $sys_text = trim( (string) $system );
    $dev_text = trim( (string) $developer );
    $sys_all  = $sys_text;
    if ( $dev_text ) $sys_all .= "\n\n" . $dev_text;

    $payload = array(
        'system_instruction' => array( 'parts' => array( array( 'text' => $sys_all ) ) ),
        'contents'           => $contents,
        'generationConfig'   => array(
            'maxOutputTokens' => (int) $max_output_tokens,
            'temperature'     => 0.0,
        ),
    );

    $resp = zoeaibot_openai_post( '/' . $m . ':generateContent', $payload );
    if ( is_wp_error( $resp ) ) return $resp;

    $text = '';
    if ( ! empty( $resp['candidates'][0]['content']['parts'] ) && is_array( $resp['candidates'][0]['content']['parts'] ) ) {
        foreach ( $resp['candidates'][0]['content']['parts'] as $p ) {
            if ( ! empty( $p['text'] ) ) $text .= $p['text'];
        }
    }

    return array( 'output_text' => trim( $text ), 'raw' => $resp );
}

/**
 * Extract plain text from a generate_answer response.
 *
 * @param array $resp_json
 * @return string
 */
function zoeaibot_extract_output_text( $resp_json ) {
    if ( ! empty( $resp_json['output_text'] ) && is_string( $resp_json['output_text'] ) ) {
        return $resp_json['output_text'];
    }
    // Legacy OpenAI-shaped fallback
    $out = '';
    if ( ! empty( $resp_json['output'] ) && is_array( $resp_json['output'] ) ) {
        foreach ( $resp_json['output'] as $item ) {
            if ( ! is_array( $item ) ) continue;
            if ( isset( $item['type'] ) && $item['type'] === 'message' && ! empty( $item['content'] ) && is_array( $item['content'] ) ) {
                foreach ( $item['content'] as $part ) {
                    if ( ! is_array( $part ) ) continue;
                    if ( isset( $part['type'] ) && $part['type'] === 'output_text' && isset( $part['text'] ) ) {
                        $out .= $part['text'];
                    }
                }
            }
        }
    }
    return trim( $out );
}
