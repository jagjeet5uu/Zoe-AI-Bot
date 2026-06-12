<?php
/**
 * Gemini API backend + secure API key management.
 * PHP compatibility: 7.4 – 8.x
 *
 * Key storage priority:
 *   1. define( 'ZOE_GEMINI_API_KEY', '...' ) in wp-config.php  (most secure)
 *   2. Plugin settings DB field (encrypted with AUTH_KEY)       (secure fallback)
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// ─── Secure key storage ───────────────────────────────────────────────────────

/**
 * Encrypt a string using AUTH_KEY + AUTH_SALT as key material.
 * Uses openssl_encrypt when available, base64 obfuscation as fallback.
 *
 * @param string $value Plain text to encrypt.
 * @return string       Encrypted, base64-encoded ciphertext.
 */
function zoeaibot_encrypt( $value ) {
    if ( ! $value ) return '';

    // Use OpenSSL AES-256-CBC when available (PHP 7.4+, standard on all hosts)
    if ( function_exists( 'openssl_encrypt' ) ) {
        $key    = substr( hash( 'sha256', AUTH_KEY . AUTH_SALT, true ), 0, 32 );
        $iv_len = openssl_cipher_iv_length( 'aes-256-cbc' );
        $iv     = openssl_random_pseudo_bytes( $iv_len );
        $cipher = openssl_encrypt( $value, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
        return base64_encode( $iv . $cipher );
    }

    // Fallback: simple XOR obfuscation (better than plaintext; not true encryption)
    $key    = AUTH_KEY . AUTH_SALT;
    $klen   = strlen( $key );
    $out    = '';
    $vlen   = strlen( $value );
    for ( $i = 0; $i < $vlen; $i++ ) {
        $out .= chr( ord( $value[ $i ] ) ^ ord( $key[ $i % $klen ] ) );
    }
    return base64_encode( 'xor:' . $out );
}

/**
 * Decrypt a value previously encrypted by zoeaibot_encrypt().
 *
 * @param string $stored Encrypted, base64-encoded ciphertext.
 * @return string        Decrypted plain text.
 */
function zoeaibot_decrypt( $stored ) {
    if ( ! $stored ) return '';

    $decoded = base64_decode( $stored, true );
    if ( $decoded === false ) return '';

    // XOR fallback
    if ( strncmp( $decoded, 'xor:', 4 ) === 0 ) {
        $data   = substr( $decoded, 4 );
        $key    = AUTH_KEY . AUTH_SALT;
        $klen   = strlen( $key );
        $out    = '';
        $dlen   = strlen( $data );
        for ( $i = 0; $i < $dlen; $i++ ) {
            $out .= chr( ord( $data[ $i ] ) ^ ord( $key[ $i % $klen ] ) );
        }
        return $out;
    }

    // OpenSSL
    if ( function_exists( 'openssl_decrypt' ) ) {
        $key    = substr( hash( 'sha256', AUTH_KEY . AUTH_SALT, true ), 0, 32 );
        $iv_len = openssl_cipher_iv_length( 'aes-256-cbc' );
        if ( strlen( $decoded ) <= $iv_len ) return '';
        $iv     = substr( $decoded, 0, $iv_len );
        $cipher = substr( $decoded, $iv_len );
        $plain  = openssl_decrypt( $cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
        return ( $plain === false ) ? '' : $plain;
    }

    return '';
}

/**
 * Mask an API key for display: show first 8 and last 4 chars only.
 * e.g. "AIzaSyBt..." → "AIzaSyBt••••••••••••3kXq"
 *
 * @param string $key
 * @return string
 */
function zoeaibot_mask_key( $key ) {
    if ( ! $key ) return '';
    $len = strlen( $key );
    if ( $len <= 12 ) return str_repeat( '•', $len );
    return substr( $key, 0, 8 ) . str_repeat( '•', max( 4, $len - 12 ) ) . substr( $key, -4 );
}

/**
 * Retrieve the active Gemini API key.
 * Priority: wp-config constant → decrypted DB value.
 *
 * @return string
 */
function zoeaibot_get_api_key() {
    // 1. wp-config constants (never stored in DB)
    foreach ( array( 'ZOE_GEMINI_API_KEY', 'ZOE_OPENAI_API_KEY' ) as $const ) {
        if ( defined( $const ) && constant( $const ) ) {
            return constant( $const );
        }
    }

    // 2. Encrypted value in DB
    $opts = get_option( 'zoeaibot_options', array() );
    if ( ! empty( $opts['api_key_enc'] ) ) {
        return zoeaibot_decrypt( $opts['api_key_enc'] );
    }

    // 3. Legacy plain-text field (migrated on next save)
    if ( ! empty( $opts['openai_api_key'] ) ) {
        return $opts['openai_api_key'];
    }

    return '';
}

// Keep old function name as alias for any code still calling it
function zoeaibot_get_openai_key() { return zoeaibot_get_api_key(); }

// ─── Gemini helpers ───────────────────────────────────────────────────────────

function zoeaibot_gemini_normalize_model( $model ) {
    $model = trim( (string) $model );
    if ( $model === '' ) return '';
    if ( stripos( $model, 'models/' ) === 0 ) return $model;
    return 'models/' . $model;
}

/**
 * Low-level POST to the Gemini REST API.
 *
 * @param string $endpoint  e.g. '/models/gemini-2.0-flash-lite:generateContent'
 * @param array  $payload
 * @return array|WP_Error
 */
function zoeaibot_openai_post( $endpoint, $payload ) {
    $api_key = zoeaibot_get_api_key();
    if ( ! $api_key ) {
        return new WP_Error(
            'zoeaibot_no_key',
            'Gemini API key not configured. Add it in Zoe AI Bot → Settings.',
            array( 'status' => 500 )
        );
    }

    $url  = 'https://generativelanguage.googleapis.com/v1beta' . $endpoint;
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
        $msg = 'Gemini API error (HTTP ' . $code . ').';
        if ( is_array( $json ) && ! empty( $json['error']['message'] ) ) {
            $msg = sanitize_text_field( $json['error']['message'] );
        }
        return new WP_Error( 'zoeaibot_gemini_error', $msg, array( 'status' => 500, 'http_code' => $code ) );
    }

    return is_array( $json ) ? $json : array();
}

/**
 * Batch-embed texts using a specific task type.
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
            return new WP_Error( 'zoeaibot_bad_embeddings', 'Unexpected embeddings response.', array( 'status' => 500 ) );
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
 *
 * @param string $model
 * @param string $system
 * @param string $developer
 * @param array  $messages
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

    $sys_all = trim( (string) $system );
    $dev     = trim( (string) $developer );
    if ( $dev ) $sys_all .= "\n\n" . $dev;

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
