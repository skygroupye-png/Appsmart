<?php
/**
 * Smart Advisor - AI Provider (with Fallback Chain)
 * Version: 2.1.0
 *
 * Fixes over v1.0.0:
 *  - 404 no longer stops the chain (was classified as bad_request → stopped)
 *  - Circuit breaker: provider skipped for 60s after 2 consecutive failures
 *  - Throttled logging: 1 line per minute per provider (was: every request)
 *  - keep_alive sent to both /api/chat (native) and /v1/chat/completions
 *  - Empty result from one provider no longer silently ignored (bumps circuit)
 *
 * Fallback flow: Gateway → Ollama → Gemini Direct → Apology
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Core_Gemini {

    const OLLAMA_URL  = 'http://172.18.0.8:11434/v1/chat/completions';
    const GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

    /** Circuit breaker: skip a provider for 60s after this many failures. */
    const CB_THRESHOLD = 2;
    const CB_WINDOW    = 60;

    private static $last_trace = [
        'engine'             => '',
        'fallback_triggered' => false,
        'error_code'         => '',
        'steps'              => [],
    ];

    public static function get_last_trace() {
        return self::$last_trace;
    }

    private static function map_engine_label( $step ) {
        switch ( $step ) {
            case 'gateway': return 'NewAPI';
            case 'ollama':  return 'Qwen 2.5:1.5b';
            case 'gemini':  return 'Gemini';
            default:        return (string) $step;
        }
    }

    public static function chat( $messages, $system_prompt, $enable_web_search = false ) {
        $provider           = Core_Settings::get( 'provider', 'gateway' );
        $chain              = self::build_chain( $provider );
        $chain_count        = count( $chain );
        $steps              = [ 'engine_selected' ];
        $fallback_triggered = false;
        $primary_step       = $chain[0] ?? 'gateway';
        $last_error_code    = '';
        self::$last_trace   = [
            'engine'             => self::map_engine_label( $primary_step ),
            'fallback_triggered' => false,
            'error_code'         => '',
            'steps'              => $steps,
        ];

        foreach ( $chain as $idx => $step ) {
            $has_next     = ( $idx < ( $chain_count - 1 ) );
            $engine_label = self::map_engine_label( $step );
            if ( $idx > 0 ) {
                $fallback_triggered = true;
                $steps[] = ( 'ollama' === $step ) ? 'qwen_fallback_dispatched' : ( $step . '_fallback_dispatched' );
            } else {
                $steps[] = ( 'gateway' === $step ) ? 'newapi_dispatched' : ( $step . '_dispatched' );
            }

            // Circuit breaker — skip if recently failed
            if ( self::is_circuit_open( $step ) ) {
                self::throttled_log( $step . ' circuit open — skipping' );
                $steps[] = $step . '_circuit_open';
                $last_error_code = 'circuit_open';
                continue;
            }

            $result = null;
            switch ( $step ) {
                case 'gateway': $result = self::chat_gateway( $messages, $system_prompt ); break;
                case 'ollama':  $result = self::chat_ollama( $messages, $system_prompt ); break;
                case 'gemini':  $result = self::chat_direct_gemini( $messages, $system_prompt ); break;
            }

            // Success → reset circuit and return
            if ( is_string( $result ) && trim( $result ) !== '' ) {
                self::reset_circuit( $step );
                $steps[] = 'engine_response_received';
                self::$last_trace = [
                    'engine'             => $engine_label,
                    'fallback_triggered' => $fallback_triggered,
                    'error_code'         => $fallback_triggered ? $last_error_code : '',
                    'steps'              => $steps,
                ];
                if ( $fallback_triggered && class_exists( 'SA_Diagnostic_Logger' ) ) {
                    SA_Diagnostic_Logger::log_event( [
                        'operation'          => 'wp_ai_engine',
                        'method'             => 'INTERNAL',
                        'path'               => 'Core_Gemini::chat',
                        'http_status'        => 200,
                        'auth_state'         => 'NONE',
                        'stage'              => 'engine_response_received',
                        'error_code'         => $last_error_code ?: 'primary_engine_failed',
                        'short_description'  => 'فشل المحرك الأساسي وتم التحويل بنجاح إلى ' . $engine_label,
                        'engine'             => $engine_label,
                        'fallback_triggered' => true,
                        'outcome'            => 'SUCCESS',
                        'anomalies'          => [ 'PRIMARY_ENGINE_FAILED' ],
                        'steps'              => $steps,
                    ] );
                }
                return $result;
            }

            if ( is_wp_error( $result ) ) {
                $code = $result->get_error_code();
                $last_error_code = $code;
                $steps[] = $step . '_failed_' . $code;

                // Stop ONLY on auth failures or malformed requests (won't change
                // by trying another provider).
                if ( in_array( $code, [ 'auth_error', 'bad_request' ], true ) ) {
                    self::throttled_log( "{$step} failed ({$code}) — stopping chain" );
                    self::$last_trace = [
                        'engine'             => $engine_label,
                        'fallback_triggered' => $fallback_triggered,
                        'error_code'         => $code,
                        'steps'              => $steps,
                    ];
                    if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
                        $err_msg = self::redact_error_text( $result->get_error_message() );
                        SA_Diagnostic_Logger::log_event( [
                            'operation'          => 'wp_ai_engine',
                            'method'             => 'INTERNAL',
                            'path'               => 'Core_Gemini::chat',
                            'http_status'        => ( 'auth_error' === $code ) ? 401 : 400,
                            'auth_state'         => ( 'auth_error' === $code ) ? 'AUTH_REJECTED' : 'NONE',
                            'stage'              => 'engine_selected',
                            'error_code'         => $code,
                            'short_description'  => $err_msg,
                            'engine'             => $engine_label,
                            'fallback_triggered' => $fallback_triggered,
                            'outcome'            => 'FAILURE',
                            'anomalies'          => [ 'gateway' === $step ? 'PRIMARY_ENGINE_FAILED' : 'FALLBACK_ENGINE_FAILED', 'FALLBACK_NOT_TRIGGERED' ],
                            'steps'              => $steps,
                        ] );
                    }
                    return $result;
                }

                // Unconfigured optional fallbacks should not pollute circuit breakers or emit misleading "trying next" errors.
                if ( 'not_configured' === $code ) {
                    if ( 0 === $idx ) {
                        self::throttled_log(
                            $has_next
                                ? "{$step} skipped (not_configured) — trying next"
                                : "{$step} skipped (not_configured) — no fallback configured"
                        );
                    }
                    continue;
                }

                // Everything else transitions to the next provider:
                // network_error, rate_limit, not_found, invalid_response, unknown
                $safe_detail = self::redact_error_text( $result->get_error_message() );
                if ( '' !== $safe_detail ) {
                    $safe_detail = function_exists( 'mb_substr' ) ? mb_substr( $safe_detail, 0, 120, 'UTF-8' ) : substr( $safe_detail, 0, 120 );
                    $log_msg     = "{$step} failed ({$code}: {$safe_detail})";
                } else {
                    $log_msg = "{$step} failed ({$code})";
                }
                $log_msg .= $has_next ? ' — trying next' : ' — no further fallback';
                self::throttled_log( $log_msg );
                self::bump_circuit( $step );
            } else {
                $last_error_code = 'empty_response';
                $steps[] = $step . '_empty';
                self::throttled_log( $has_next ? "{$step} returned empty — trying next" : "{$step} returned empty — no further fallback" );
                self::bump_circuit( $step );
            }
        }

        self::$last_trace = [
            'engine'             => self::map_engine_label( end( $chain ) ?: $primary_step ),
            'fallback_triggered' => $fallback_triggered,
            'error_code'         => 'all_providers_failed',
            'steps'              => $steps,
        ];
        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'          => 'wp_ai_engine',
                'method'             => 'INTERNAL',
                'path'               => 'Core_Gemini::chat',
                'http_status'        => 503,
                'auth_state'         => 'NONE',
                'stage'              => $fallback_triggered ? 'qwen_fallback_dispatched' : 'newapi_dispatched',
                'error_code'         => 'all_providers_failed',
                'short_description'  => 'فشل المحرك الأساسي والاحتياطي في توليد الرد',
                'engine'             => self::$last_trace['engine'],
                'fallback_triggered' => $fallback_triggered,
                'outcome'            => 'FAILURE',
                'anomalies'          => $fallback_triggered ? [ 'PRIMARY_ENGINE_FAILED', 'FALLBACK_ENGINE_FAILED' ] : [ 'PRIMARY_ENGINE_FAILED' ],
                'steps'              => $steps,
            ] );
        }

        return new WP_Error(
            'all_providers_failed',
            'عذراً، خدمة الذكاء الاصطناعي غير متاحة مؤقتاً. حاول بعد قليل.'
        );
    }

    private static function build_chain( $primary ) {
        switch ( $primary ) {
            case 'ollama': return [ 'ollama', 'gemini' ];
            case 'gemini': return [ 'gemini' ];
            case 'gateway':
            default:       return [ 'gateway', 'ollama', 'gemini' ];
        }
    }

    /**
     * Classify HTTP error codes.
     * 404 is now `not_found` (fallback-able), not `bad_request` (stop).
     */
    private static function classify_http_error( $code ) {
        if ( $code === 401 || $code === 403 ) return 'auth_error';
        if ( $code === 404 )                return 'not_found';
        if ( $code === 429 )                return 'rate_limit';
        if ( $code >= 500 )                 return 'network_error';
        if ( $code >= 400 )                 return 'bad_request';
        return 'unknown';
    }

    // -------------------------------------------------------------------------
    // Circuit breaker
    // -------------------------------------------------------------------------

    private static function cb_key( $step ) {
        return 'sa_cb_' . sanitize_key( $step );
    }

    private static function is_circuit_open( $step ) {
        return get_transient( self::cb_key( $step ) ) !== false;
    }

    private static function bump_circuit( $step ) {
        $count_key = self::cb_key( $step ) . '_count';
        $count     = (int) get_transient( $count_key );
        $count++;
        set_transient( $count_key, $count, self::CB_WINDOW );

        if ( $count >= self::CB_THRESHOLD ) {
            set_transient( self::cb_key( $step ), 1, self::CB_WINDOW );
        }
    }

    private static function reset_circuit( $step ) {
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::cb_key( $step ) );
            delete_transient( self::cb_key( $step ) . '_count' );
        }
    }

    public static function reset_all_circuits() {
        foreach ( [ 'gateway', 'ollama', 'gemini', 'vision_ollama', 'vision_gateway', 'vision_gemini' ] as $step ) {
            self::reset_circuit( $step );
        }
    }

    private static function is_private_or_local_url( $url ) {
        $host = wp_parse_url( (string) $url, PHP_URL_HOST );
        if ( ! is_string( $host ) || '' === $host ) {
            return false;
        }
        $host = strtolower( trim( $host, '[]' ) );
        if ( in_array( $host, [ 'localhost', '::1', 'host.docker.internal' ], true ) ) {
            return true;
        }
        if ( substr( $host, -6 ) === '.local' || substr( $host, -9 ) === '.internal' ) {
            return true;
        }
        return (bool) preg_match( '/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host );
    }

    // -------------------------------------------------------------------------
    // Throttled logging & Secret redaction
    // -------------------------------------------------------------------------

    private static function redact_error_text( $text ) {
        $text = (string) $text;
        if ( '' === $text ) {
            return '';
        }
        if ( class_exists( 'SA_Diagnostic_Logger' ) && method_exists( 'SA_Diagnostic_Logger', 'redact_text' ) ) {
            $text = SA_Diagnostic_Logger::redact_text( $text );
        }
        $patterns = [
            '/\bBearer\s+[A-Za-z0-9._\-]{8,}\b/i',
            '/\bAIza[0-9A-Za-z\-_]{20,}\b/',
            '/\bsk-[A-Za-z0-9]{16,}\b/',
            '/\bEAA[A-Za-z0-9]{16,}\b/',
            '/([?&](?:key|api_key|token|access_token|secret)=)[^&\s]+/i',
        ];
        $text = (string) preg_replace( $patterns, '[REDACTED]', $text );
        return sanitize_text_field( $text );
    }

    private static function throttled_log( $msg ) {
        $clean = self::redact_error_text( $msg );
        $key   = 'sa_log_' . md5( $clean );
        if ( get_transient( $key ) !== false ) return;
        set_transient( $key, 1, 60 );
        error_log( '[SA] ' . $clean );
    }

    // -------------------------------------------------------------------------
    // Gateway (OpenAI-compat)
    // -------------------------------------------------------------------------

    private static function chat_gateway( $messages, $system_prompt ) {
        $url = Core_Settings::get( 'gateway_url', '' );
        $key = Core_Settings::get( 'gateway_key', '' );

        if ( empty( $url ) ) {
            return new WP_Error( 'not_configured', 'Gateway URL غير معد' );
        }

        $headers = [ 'Content-Type' => 'application/json' ];
        if ( ! empty( $key ) ) {
            $headers['Authorization'] = 'Bearer ' . $key;
        }

        $contents = [];
        if ( ! empty( $system_prompt ) ) {
            $contents[] = [ 'role' => 'system', 'content' => $system_prompt ];
        }
        foreach ( $messages as $msg ) {
            $role = ( ( $msg['role'] ?? 'user' ) === 'assistant' ) ? 'assistant' : 'user';
            $contents[] = [ 'role' => $role, 'content' => (string) ( $msg['content'] ?? '' ) ];
        }

        $response = wp_remote_post( $url, [
            'timeout' => apply_filters( 'sa_ai_http_timeout', 20 ),
            'headers' => $headers,
            'body'    => wp_json_encode( [
                'model'       => Core_Settings::get( 'model', 'smart-advisor' ),
                'messages'    => $contents,
                'temperature' => 0.7,
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            $reason = self::redact_error_text( $response->get_error_message() );
            return new WP_Error( 'network_error', '' !== $reason ? 'تعذر الاتصال بالبوابة: ' . $reason : 'تعذر الاتصال بالبوابة' );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code < 200 || $code >= 300 ) {
            $type = self::classify_http_error( $code );
            $msg  = $data['error']['message'] ?? "HTTP {$code}";
            return new WP_Error( $type, self::redact_error_text( $msg ) );
        }

        $reply = $data['choices'][0]['message']['content'] ?? '';
        if ( ! is_string( $reply ) || trim( $reply ) === '' ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من البوابة' );
        }

        return $reply;
    }

    // -------------------------------------------------------------------------
    // Ollama (supports both native /api/chat and OpenAI-compat /v1/chat/completions)
    // -------------------------------------------------------------------------

    private static function chat_ollama( $messages, $system_prompt ) {
        $ollama_url   = trim( (string) Core_Settings::get( 'ollama_url', self::OLLAMA_URL ) );
        $ollama_model = trim( (string) Core_Settings::get( 'ollama_model', 'qwen2.5:1.5b' ) );
        if ( '' === $ollama_url ) {
            return new WP_Error( 'not_configured', 'رابط Ollama غير معد' );
        }
        if ( '' === $ollama_model ) {
            $ollama_model = 'qwen2.5:1.5b';
        }

        $contents = [];
        if ( ! empty( $system_prompt ) ) {
            $contents[] = [ 'role' => 'system', 'content' => $system_prompt ];
        }
        foreach ( array_slice( $messages, -10 ) as $msg ) {
            $role = ( ( $msg['role'] ?? 'user' ) === 'assistant' ) ? 'assistant' : 'user';
            $contents[] = [ 'role' => $role, 'content' => (string) ( $msg['content'] ?? '' ) ];
        }

        $is_native_api = ( strpos( $ollama_url, '/api/chat' ) !== false );

        if ( $is_native_api ) {
            // Native Ollama API
            $body = [
                'model'      => $ollama_model,
                'messages'   => $contents,
                'stream'     => false,
                'keep_alive' => '24h',
                'options'    => [
                    'temperature' => 0.7,
                    'num_predict' => 200,
                    'num_ctx'     => 16384,
                ],
            ];
        } else {
            // OpenAI-compatible
            $body = [
                'model'       => $ollama_model,
                'messages'    => $contents,
                'temperature' => 0.7,
                'max_tokens'  => 200,
                'keep_alive'  => '24h',
            ];
        }

        $default_timeout = self::is_private_or_local_url( $ollama_url ) ? 6 : 20;
        $response = wp_remote_post( $ollama_url, [
            'timeout' => apply_filters( 'sa_ai_http_timeout', $default_timeout ),
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) {
            $reason = self::redact_error_text( $response->get_error_message() );
            return new WP_Error( 'network_error', '' !== $reason ? 'تعذر الاتصال بـ Ollama: ' . $reason : 'تعذر الاتصال بـ Ollama' );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code < 200 || $code >= 300 ) {
            $type = self::classify_http_error( $code );
            return new WP_Error( $type, "Ollama HTTP {$code}" );
        }

        $reply = $is_native_api
            ? ( $data['message']['content'] ?? '' )
            : ( $data['choices'][0]['message']['content'] ?? '' );

        if ( ! is_string( $reply ) || trim( $reply ) === '' ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من Ollama' );
        }

        return $reply;
    }

    // -------------------------------------------------------------------------
    // Gemini Direct
    // -------------------------------------------------------------------------

    private static function chat_direct_gemini( $messages, $system_prompt ) {
        $api_key = Core_Settings::get( 'api_key', '' );
        if ( empty( $api_key ) ) {
            return new WP_Error( 'not_configured', 'مفتاح Gemini غير مدخل' );
        }

        $contents = [];
        foreach ( $messages as $msg ) {
            $contents[] = [
                'role'  => ( ( $msg['role'] ?? 'user' ) === 'assistant' ) ? 'model' : 'user',
                'parts' => [ [ 'text' => (string) ( $msg['content'] ?? '' ) ] ],
            ];
        }

        $body = [ 'contents' => $contents ];
        if ( ! empty( $system_prompt ) ) {
            $body['systemInstruction'] = [ 'parts' => [ [ 'text' => $system_prompt ] ] ];
        }

        $model = trim( (string) Core_Settings::get( 'model', 'gemini-2.5-flash' ) );
        if ( '' === $model || 'smart-advisor' === $model || 0 !== stripos( $model, 'gemini' ) ) {
            $model = 'gemini-2.5-flash';
        }
        $model = preg_replace( '/[^a-zA-Z0-9._-]/', '', $model );
        if ( $model === '' ) {
            $model = 'gemini-2.5-flash';
        }

        $response = wp_remote_post(
            self::GEMINI_BASE . rawurlencode( $model ) . ':generateContent',
            [
                'timeout' => apply_filters( 'sa_ai_http_timeout', 20 ),
                'headers' => [
                    'Content-Type'   => 'application/json',
                    'x-goog-api-key' => $api_key,
                ],
                'body' => wp_json_encode( $body ),
            ]
        );

        if ( is_wp_error( $response ) ) {
            $reason = self::redact_error_text( $response->get_error_message() );
            return new WP_Error( 'network_error', '' !== $reason ? 'تعذر الاتصال بجوجل: ' . $reason : 'تعذر الاتصال بجوجل' );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code < 200 || $code >= 300 ) {
            $type = self::classify_http_error( $code );
            $msg  = $data['error']['message'] ?? "HTTP {$code}";
            return new WP_Error( $type, self::redact_error_text( $msg ) );
        }

        $reply = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if ( ! is_string( $reply ) || trim( $reply ) === '' ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من Gemini' );
        }

        return $reply;
    }

    // -------------------------------------------------------------------------
    // Vision / Multimodal Analysis (Smart Option 2: dedicated Ollama VL model)
    // -------------------------------------------------------------------------

    public static function get_vision_model() {
        $vision_model = trim( (string) Core_Settings::get( 'ollama_vision_model', 'qwen2.5vl:3b' ) );
        if ( '' !== $vision_model ) {
            return $vision_model;
        }
        $text_model = trim( (string) Core_Settings::get( 'ollama_model', 'qwen2.5:1.5b' ) );
        if ( '' !== $text_model && preg_match( '/(?:vl|vision|llava|minicpm|bakllava|moondream)/i', $text_model ) ) {
            return $text_model;
        }
        return 'qwen2.5vl:3b';
    }

    /**
     * Analyse an image with dedicated vision routing:
     * Ollama Vision (`ollama_vision_model`, default `qwen2.5vl:3b`) -> Gateway -> Gemini Direct.
     * Keeps fast text chat providers separate and untouched.
     *
     * @param string $image_base64
     * @param string $mime_type
     * @param string $user_prompt
     * @param string $system_prompt
     * @return string|WP_Error
     */
    public static function analyze_image( $image_base64, $mime_type, $user_prompt, $system_prompt = '' ) {
        $mime = strtolower( trim( (string) $mime_type ) );
        if ( 'image/jpg' === $mime ) {
            $mime = 'image/jpeg';
        }
        if ( ! in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
            return new WP_Error( 'unsupported_image_type', 'نوع الصورة غير مدعوم.' );
        }

        $b64 = (string) preg_replace( '#^data:image/[^;]+;base64,#i', '', trim( (string) $image_base64 ) );
        $b64 = (string) preg_replace( '/\s+/', '', $b64 );
        if ( '' === $b64 ) {
            return new WP_Error( 'empty_image', 'بيانات الصورة فارغة.' );
        }

        $chain = self::build_vision_chain();
        $steps = [ 'vision_engine_selected' ];

        foreach ( $chain as $idx => $step ) {
            $cb_step = 'vision_' . $step;
            if ( self::is_circuit_open( $cb_step ) ) {
                $steps[] = $cb_step . '_circuit_open';
                continue;
            }

            $steps[] = $cb_step . '_dispatched';
            $result  = null;
            switch ( $step ) {
                case 'ollama':
                    $result = self::vision_ollama( $b64, $mime, $user_prompt, $system_prompt );
                    break;
                case 'gateway':
                    $result = self::vision_gateway( $b64, $mime, $user_prompt, $system_prompt );
                    break;
                case 'gemini':
                    $result = self::vision_direct_gemini( $b64, $mime, $user_prompt, $system_prompt );
                    break;
            }

            if ( is_string( $result ) && '' !== trim( $result ) ) {
                self::reset_circuit( $cb_step );
                self::$last_trace = [
                    'engine'             => 'ollama' === $step ? self::get_vision_model() : self::map_engine_label( $step ),
                    'fallback_triggered' => $idx > 0,
                    'error_code'         => '',
                    'steps'              => array_merge( $steps, [ 'vision_response_received' ] ),
                ];
                return $result;
            }

            if ( is_wp_error( $result ) ) {
                $code    = $result->get_error_code();
                $steps[] = $cb_step . '_failed_' . $code;
                if ( 'not_configured' === $code ) {
                    continue;
                }
                self::throttled_log( "vision {$step} failed ({$code}): " . $result->get_error_message() );
                if ( ! in_array( $code, [ 'auth_error', 'bad_request' ], true ) ) {
                    self::bump_circuit( $cb_step );
                }
            } else {
                self::bump_circuit( $cb_step );
            }
        }

        return new WP_Error(
            'vision_providers_failed',
            'تعذر تحليل الصورة حالياً. تأكد من تشغيل نموذج الرؤية (qwen2.5vl:3b) على Ollama أو إعداد مزود بديل.'
        );
    }

    private static function build_vision_chain() {
        $ollama_url = trim( (string) Core_Settings::get( 'ollama_url', self::OLLAMA_URL ) );
        $provider   = Core_Settings::get( 'provider', 'gateway' );

        if ( '' !== $ollama_url ) {
            // Option 2 Smart Routing: use dedicated local Ollama Vision model first whenever Ollama is configured.
            return 'gateway' === $provider
                ? [ 'ollama', 'gateway', 'gemini' ]
                : [ 'ollama', 'gemini', 'gateway' ];
        }
        if ( 'gemini' === $provider ) {
            return [ 'gemini', 'gateway' ];
        }
        return [ 'gateway', 'gemini' ];
    }

    private static function vision_ollama( $b64, $mime, $user_prompt, $system_prompt ) {
        $ollama_url = trim( (string) Core_Settings::get( 'ollama_url', self::OLLAMA_URL ) );
        if ( '' === $ollama_url ) {
            return new WP_Error( 'not_configured', 'رابط Ollama غير معد' );
        }

        $vision_model  = self::get_vision_model();
        $is_native_api = ( false !== strpos( $ollama_url, '/api/chat' ) );
        $timeout       = (int) apply_filters( 'sa_ai_vision_http_timeout', 40 );

        if ( $is_native_api ) {
            return self::vision_ollama_native( $ollama_url, $vision_model, $b64, $user_prompt, $system_prompt, $timeout );
        }

        $data_uri = 'data:' . $mime . ';base64,' . $b64;
        $messages = [];
        if ( '' !== trim( (string) $system_prompt ) ) {
            $messages[] = [ 'role' => 'system', 'content' => (string) $system_prompt ];
        }
        $messages[] = [
            'role'    => 'user',
            'content' => [
                [ 'type' => 'text', 'text' => (string) $user_prompt ],
                [ 'type' => 'image_url', 'image_url' => [ 'url' => $data_uri ] ],
            ],
        ];

        $response = wp_remote_post( $ollama_url, [
            'timeout' => $timeout,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'model'       => $vision_model,
                'messages'    => $messages,
                'temperature' => 0.1,
                'max_tokens'  => 500,
                'keep_alive'  => '30m',
            ] ),
        ] );

        if ( ! is_wp_error( $response ) ) {
            $code = (int) wp_remote_retrieve_response_code( $response );
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( $code >= 200 && $code < 300 ) {
                $reply = $data['choices'][0]['message']['content'] ?? '';
                if ( is_string( $reply ) && '' !== trim( $reply ) ) {
                    return $reply;
                }
            }
            // Fallback to native Ollama /api/chat on same host if /v1/chat/completions returned 400/404 or empty.
            if ( false !== stripos( $ollama_url, '/v1/chat/completions' ) && in_array( $code, [ 400, 404, 422 ], true ) ) {
                $native_url = preg_replace( '#/v1/chat/completions/?$#i', '/api/chat', $ollama_url );
                if ( is_string( $native_url ) && '' !== $native_url && $native_url !== $ollama_url ) {
                    return self::vision_ollama_native( $native_url, $vision_model, $b64, $user_prompt, $system_prompt, $timeout );
                }
            }
            return new WP_Error( self::classify_http_error( $code ), "Ollama Vision HTTP {$code}" );
        }

        $reason = self::redact_error_text( $response->get_error_message() );
        return new WP_Error( 'network_error', '' !== $reason ? 'تعذر الاتصال بـ Ollama للصور: ' . $reason : 'تعذر الاتصال بـ Ollama للصور' );
    }

    private static function vision_ollama_native( $native_url, $vision_model, $b64, $user_prompt, $system_prompt, $timeout ) {
        $messages = [];
        if ( '' !== trim( (string) $system_prompt ) ) {
            $messages[] = [ 'role' => 'system', 'content' => (string) $system_prompt ];
        }
        $messages[] = [
            'role'    => 'user',
            'content' => (string) $user_prompt,
            'images'  => [ $b64 ],
        ];

        $response = wp_remote_post( $native_url, [
            'timeout' => $timeout,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'model'      => $vision_model,
                'messages'   => $messages,
                'stream'     => false,
                'keep_alive' => '30m',
                'options'    => [
                    'temperature' => 0.1,
                    'num_predict' => 500,
                    'num_ctx'     => 8192,
                ],
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            $reason = self::redact_error_text( $response->get_error_message() );
            return new WP_Error( 'network_error', '' !== $reason ? 'تعذر الاتصال بـ Ollama للصور: ' . $reason : 'تعذر الاتصال بـ Ollama للصور' );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error( self::classify_http_error( $code ), "Ollama Native Vision HTTP {$code}" );
        }

        $reply = $data['message']['content'] ?? '';
        if ( ! is_string( $reply ) || '' === trim( $reply ) ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من Ollama Vision' );
        }
        return $reply;
    }

    private static function vision_gateway( $b64, $mime, $user_prompt, $system_prompt ) {
        $url = trim( (string) Core_Settings::get( 'gateway_url', '' ) );
        $key = Core_Settings::get( 'gateway_key', '' );
        if ( '' === $url ) {
            return new WP_Error( 'not_configured', 'Gateway URL غير معد' );
        }

        $headers = [ 'Content-Type' => 'application/json' ];
        if ( ! empty( $key ) ) {
            $headers['Authorization'] = 'Bearer ' . $key;
        }

        $messages = [];
        if ( '' !== trim( (string) $system_prompt ) ) {
            $messages[] = [ 'role' => 'system', 'content' => (string) $system_prompt ];
        }
        $messages[] = [
            'role'    => 'user',
            'content' => [
                [ 'type' => 'text', 'text' => (string) $user_prompt ],
                [ 'type' => 'image_url', 'image_url' => [ 'url' => 'data:' . $mime . ';base64,' . $b64 ] ],
            ],
        ];

        $response = wp_remote_post( $url, [
            'timeout' => (int) apply_filters( 'sa_ai_vision_http_timeout', 40 ),
            'headers' => $headers,
            'body'    => wp_json_encode( [
                'model'       => Core_Settings::get( 'model', 'smart-advisor' ),
                'messages'    => $messages,
                'temperature' => 0.1,
                'max_tokens'  => 500,
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'network_error', self::redact_error_text( $response->get_error_message() ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error( self::classify_http_error( $code ), "Gateway Vision HTTP {$code}" );
        }

        $reply = $data['choices'][0]['message']['content'] ?? '';
        if ( ! is_string( $reply ) || '' === trim( $reply ) ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من بوابة الرؤية' );
        }
        return $reply;
    }

    private static function vision_direct_gemini( $b64, $mime, $user_prompt, $system_prompt ) {
        $api_key = Core_Settings::get( 'api_key', '' );
        if ( empty( $api_key ) ) {
            return new WP_Error( 'not_configured', 'مفتاح Gemini غير مدخل' );
        }

        $body = [
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => [
                        [ 'text' => (string) $user_prompt ],
                        [
                            'inlineData' => [
                                'mimeType' => $mime,
                                'data'     => $b64,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        if ( '' !== trim( (string) $system_prompt ) ) {
            $body['systemInstruction'] = [ 'parts' => [ [ 'text' => (string) $system_prompt ] ] ];
        }

        $model = trim( (string) Core_Settings::get( 'model', 'gemini-2.5-flash' ) );
        if ( '' === $model || 'smart-advisor' === $model || 0 !== stripos( $model, 'gemini' ) ) {
            $model = 'gemini-2.5-flash';
        }
        $model = preg_replace( '/[^a-zA-Z0-9._-]/', '', $model ) ?: 'gemini-2.5-flash';

        $response = wp_remote_post(
            self::GEMINI_BASE . rawurlencode( $model ) . ':generateContent',
            [
                'timeout' => (int) apply_filters( 'sa_ai_vision_http_timeout', 40 ),
                'headers' => [
                    'Content-Type'   => 'application/json',
                    'x-goog-api-key' => $api_key,
                ],
                'body'    => wp_json_encode( $body ),
            ]
        );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'network_error', self::redact_error_text( $response->get_error_message() ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error( self::classify_http_error( $code ), "Gemini Vision HTTP {$code}" );
        }

        $reply = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if ( ! is_string( $reply ) || '' === trim( $reply ) ) {
            return new WP_Error( 'invalid_response', 'رد فارغ من Gemini Vision' );
        }
        return $reply;
    }
}