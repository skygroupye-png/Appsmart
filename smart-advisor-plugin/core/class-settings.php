<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Settings {
    const OPTION            = 'sa_config';
    const AI_TEST_TRANSIENT = 'sa_ai_last_test_v1';

    private static $pending_writes = [];

    public static function init() {
        self::maybe_migrate_legacy_settings();
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ] );
        add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
        add_action( 'wp_ajax_sa_test_provider', [ __CLASS__, 'ajax_test_provider' ] );
        add_action( 'updated_option', [ __CLASS__, 'on_option_saved' ] );
        add_action( 'added_option', [ __CLASS__, 'on_option_saved' ] );
        add_filter( 'pre_set_transient_settings_errors', [ __CLASS__, 'verify_settings_errors_transient' ] );
    }

    public static function enqueue_admin_assets() {
        $page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
        if ( ! in_array( $page, [ 'smart-advisor', 'sa-whatsapp', 'sa-customer-service', 'smart-advisor-diagnostics' ], true ) ) {
            return;
        }
        $ver = defined( 'MBA_VERSION' ) ? MBA_VERSION : '7.0.1';
        if ( defined( 'MBA_SANDBOX_URL' ) && function_exists( 'wp_enqueue_style' ) ) {
            wp_enqueue_style( 'sa-admin-ui', MBA_SANDBOX_URL . 'assets/css/sa-admin.css', [], $ver );
        }
        if ( defined( 'MBA_SANDBOX_URL' ) && function_exists( 'wp_enqueue_script' ) ) {
            wp_enqueue_script( 'sa-admin-ui', MBA_SANDBOX_URL . 'assets/js/sa-admin.js', [], $ver, true );
        }
    }

    private static function save_provider_test_result( $provider, $ok, $http_code, $message ) {
        if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
            return;
        }
        $all = get_transient( self::AI_TEST_TRANSIENT );
        if ( ! is_array( $all ) ) {
            $all = [];
        }
        $clean_msg = sanitize_text_field( (string) $message );
        if ( class_exists( 'SA_Diagnostic_Logger' ) && method_exists( 'SA_Diagnostic_Logger', 'redact_text' ) ) {
            $clean_msg = SA_Diagnostic_Logger::redact_text( $clean_msg );
        }
        $all[ sanitize_key( (string) $provider ) ] = [
            'ok'        => (bool) $ok,
            'http_code' => (int) $http_code,
            'message'   => substr( $clean_msg, 0, 180 ),
            'tested_at' => time(),
        ];
        $ttl = defined( 'DAY_IN_SECONDS' ) ? ( 7 * DAY_IN_SECONDS ) : 604800;
        set_transient( self::AI_TEST_TRANSIENT, $all, $ttl );
    }

    public static function get_last_provider_tests() {
        if ( ! function_exists( 'get_transient' ) ) {
            return [];
        }
        $raw = get_transient( self::AI_TEST_TRANSIENT );
        return is_array( $raw ) ? $raw : [];
    }

    /** نقل إعدادات الإصدارات السابقة دون حذف الخيار القديم. */
    private static function maybe_migrate_legacy_settings() {
        $current = get_option( self::OPTION, null );
        if ( is_array( $current ) && ! empty( $current ) ) return;

        $legacy = get_option( 'mba_settings', [] );
        if ( ! is_array( $legacy ) || empty( $legacy ) ) return;

        $horizontal = $legacy['horizontal_position'] ?? 'right';
        $config = [
            'provider'         => $legacy['provider'] ?? 'gateway',
            'api_key'          => $legacy['api_key'] ?? '',
            'gateway_url'      => $legacy['gateway_url'] ?? '',
            'gateway_key'      => $legacy['gateway_key'] ?? '',
            'model'            => $legacy['model'] ?? 'smart-advisor',
            'ollama_url'       => $legacy['ollama_url'] ?? 'http://172.18.0.8:11434/v1/chat/completions',
            'ollama_model'     => $legacy['ollama_model'] ?? 'qwen2.5:1.5b',
            'icon_color'       => $legacy['icon_bg_color'] ?? '#e91e63',
            'icon_symbol'      => self::sanitize_icon_symbol( $legacy['icon_symbol'] ?? 'دردشة' ),
            'position'         => 'left' === $horizontal ? 'bottom-left' : 'bottom-right',
            'display_mode'     => $legacy['display_mode'] ?? 'all',
            'display_page_ids' => $legacy['display_page_ids'] ?? '',
            'display_to_guests' => true,
            'display_to_logged_in' => true,
        ];
        update_option( self::OPTION, self::sanitize( $config ), false );
    }

    public static function add_menu() {
        add_menu_page( 'Smart Advisor', 'Smart Advisor', 'manage_options', 'smart-advisor', [ __CLASS__, 'render' ], 'dashicons-format-chat', 56 );
    }

    public static function register_settings() {
        register_setting( 'sa_group', self::OPTION, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
    }

    public static function sanitize_icon_symbol( $raw_symbol ) {
        $symbol = sanitize_text_field( (string) $raw_symbol );
        // Remove 4-byte UTF-8 emojis and variation selectors that break non-utf8mb4 wp_options or render inconsistently.
        $clean  = @preg_replace( '/[\x{10000}-\x{10FFFF}\x{FE0E}\x{FE0F}\x{200D}]+/u', '', $symbol );
        if ( null === $clean ) {
            $clean = preg_replace( '/[\xF0-\xF4][\x80-\xBF]{3}/', '', $symbol );
        }
        $clean = trim( (string) $clean );
        if ( '' === $clean ) {
            return 'دردشة';
        }
        return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 12, 'UTF-8' ) : substr( $clean, 0, 24 );
    }

    public static function db_supports_utf8mb4() {
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_col_charset' ) ) {
            $charset = $wpdb->get_col_charset( $wpdb->options, 'option_value' );
            if ( is_string( $charset ) && '' !== $charset ) {
                return 'utf8mb4' === strtolower( $charset );
            }
        }
        return true;
    }

    public static function ensure_db_storable( $value ) {
        if ( self::db_supports_utf8mb4() ) {
            return $value;
        }
        if ( is_string( $value ) ) {
            $clean = @preg_replace( '/[\x{10000}-\x{10FFFF}\x{FE0E}\x{FE0F}\x{200D}]+/u', '', $value );
            if ( null === $clean ) {
                $clean = preg_replace( '/[\xF0-\xF4][\x80-\xBF]{3}/', '', $value );
            }
            return trim( (string) preg_replace( '/[ \t]{2,}/', ' ', (string) $clean ) );
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $k => $v ) {
                $value[ $k ] = self::ensure_db_storable( $v );
            }
        }
        return $value;
    }

    public static function sanitize( $input ) {
        if ( ! is_array( $input ) ) return get_option( self::OPTION, [] );
        $old = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) $old = [];

        $clear_api     = ! empty( $input['clear_api_key'] );
        $clear_gateway = ! empty( $input['clear_gateway_key'] );

        $gateway_url = isset( $input['gateway_url'] ) ? self::sanitize_http_url( $input['gateway_url'], self::OPTION ) : ( $old['gateway_url'] ?? '' );
        $ollama_url  = isset( $input['ollama_url'] )  ? self::sanitize_http_url( $input['ollama_url'], self::OPTION )  : ( $old['ollama_url'] ?? 'http://172.18.0.8:11434/v1/chat/completions' );
        $raw_ids = sanitize_text_field( (string) ( $input['display_page_ids'] ?? ( $old['display_page_ids'] ?? '' ) ) );
        $ids = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw_ids ) ) );
        $mode = sanitize_key( $input['display_mode'] ?? ( $old['display_mode'] ?? 'all' ) );
        $position = sanitize_key( $input['position'] ?? ( $old['position'] ?? 'bottom-right' ) );
        $symbol = self::sanitize_icon_symbol( $input['icon_symbol'] ?? ( $old['icon_symbol'] ?? 'دردشة' ) );

        $raw_api_key     = ! empty( $input['api_key'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $input['api_key'] ) : $input['api_key'] ) : '';
        $raw_gateway_key = ! empty( $input['gateway_key'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $input['gateway_key'] ) : $input['gateway_key'] ) : '';

        $result = [
            'provider'         => in_array( sanitize_key( $input['provider'] ?? ( $old['provider'] ?? 'gateway' ) ), [ 'gateway', 'gemini', 'ollama' ], true ) ? sanitize_key( $input['provider'] ?? ( $old['provider'] ?? 'gateway' ) ) : 'gateway',
            'api_key'          => $clear_api ? '' : ( '' !== $raw_api_key ? trim( sanitize_text_field( $raw_api_key ) ) : ( $old['api_key'] ?? '' ) ),
            'gateway_url'      => $gateway_url,
            'gateway_key'      => $clear_gateway ? '' : ( '' !== $raw_gateway_key ? trim( sanitize_text_field( $raw_gateway_key ) ) : ( $old['gateway_key'] ?? '' ) ),
            'model'            => trim( sanitize_text_field( $input['model'] ?? ( $old['model'] ?? 'smart-advisor' ) ) ),
            'ollama_url'       => $ollama_url,
            'ollama_model'     => trim( sanitize_text_field( $input['ollama_model'] ?? ( $old['ollama_model'] ?? 'qwen2.5:1.5b' ) ) ),
            'icon_color'       => sanitize_hex_color( $input['icon_color'] ?? ( $old['icon_color'] ?? '#e91e63' ) ) ?: '#e91e63',
            'icon_symbol'      => $symbol,
            'position'         => in_array( $position, [ 'bottom-right', 'bottom-left' ], true ) ? $position : 'bottom-right',
            'display_mode'     => in_array( $mode, [ 'all', 'home', 'shop', 'product', 'pages', 'except_pages' ], true ) ? $mode : 'all',
            'display_page_ids' => implode( ',', array_unique( $ids ) ),
            // Missing keys default to enabled for backward compatibility; hidden inputs submit explicit 0.
            'display_to_guests' => isset( $input['display_to_guests'] ) ? ( '1' === (string) $input['display_to_guests'] ) : ( array_key_exists( 'display_to_guests', $old ) ? (bool) $old['display_to_guests'] : true ),
            'display_to_logged_in' => isset( $input['display_to_logged_in'] ) ? ( '1' === (string) $input['display_to_logged_in'] ) : ( array_key_exists( 'display_to_logged_in', $old ) ? (bool) $old['display_to_logged_in'] : true ),
        ];
        $result = self::ensure_db_storable( $result );
        self::record_pending_write( self::OPTION, $result );
        return $result;
    }

    public static function sanitize_http_url( $raw_url, $setting_key = self::OPTION ) {
        $raw = trim( (string) $raw_url );
        if ( '' === $raw ) {
            return '';
        }
        if ( false === strpos( $raw, '://' ) && preg_match( '/^[a-z0-9.\-:]+(\/.*)?$/i', $raw ) ) {
            $is_local = (bool) preg_match( '/^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/i', $raw );
            $raw = ( $is_local ? 'http://' : 'https://' ) . $raw;
        }
        $clean = esc_url_raw( $raw, [ 'http', 'https' ] );
        if ( '' === $clean && function_exists( 'add_settings_error' ) ) {
            add_settings_error( $setting_key, 'invalid_url', 'تم تجاهل رابط غير صالح؛ يُسمح فقط بروابط http:// أو https://.', 'error' );
        }
        return $clean;
    }

    public static function record_pending_write( $option, $value ) {
        self::$pending_writes[ (string) $option ] = $value;
    }

    public static function clear_option_cache( $option ) {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $option, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
        }
    }

    public static function on_option_saved( $option ) {
        $watched = [
            self::OPTION,
            'sa_whatsapp_config',
            'sa_whatsapp_meta_secrets',
            'sa_project_type_configs',
            'sa_customer_service_config',
            'sa_whatsapp_business_number',
            'sa_whatsapp_api_key_hash',
        ];
        if ( in_array( $option, $watched, true ) ) {
            self::clear_option_cache( $option );
        }
        if ( self::OPTION === $option && class_exists( 'Core_Gemini' ) && method_exists( 'Core_Gemini', 'reset_all_circuits' ) ) {
            Core_Gemini::reset_all_circuits();
        }
    }

    public static function read_option_direct( $option, $default = null ) {
        global $wpdb;
        if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
            $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
            if ( null !== $raw ) {
                return function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw ) : $raw;
            }
            if ( class_exists( 'wpdb', false ) && $wpdb instanceof wpdb ) {
                return $default;
            }
        }
        self::clear_option_cache( $option );
        return get_option( $option, $default );
    }

    private static function canonicalize_value( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        $count = count( $value );
        $is_list = ( 0 === $count ) || ( array_keys( $value ) === range( 0, $count - 1 ) );
        if ( ! $is_list ) {
            ksort( $value );
        }
        foreach ( $value as $k => $v ) {
            $value[ $k ] = self::canonicalize_value( $v );
        }
        return $value;
    }

    public static function verify_persisted( $option, $expected ) {
        global $wpdb;
        $pre_error = ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) ? (string) $wpdb->last_error : '';
        $actual    = self::read_option_direct( $option, '__sa_missing__' );
        if ( '__sa_missing__' === $actual ) {
            return false;
        }
        if ( self::canonicalize_value( $actual ) === self::canonicalize_value( $expected ) ) {
            return true;
        }
        return false;
    }

    public static function verify_settings_errors_transient( $errors ) {
        if ( empty( self::$pending_writes ) || ! is_array( $errors ) ) {
            return $errors;
        }
        global $wpdb;
        $db_err         = ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) ? (string) $wpdb->last_error : '';
        $failed_options = [];
        foreach ( self::$pending_writes as $option => $expected ) {
            self::clear_option_cache( $option );
            if ( ! self::verify_persisted( $option, $expected ) ) {
                $failed_options[] = $option;
            }
        }
        self::$pending_writes = [];
        if ( ! empty( $failed_options ) ) {
            $filtered = [];
            foreach ( $errors as $err ) {
                if ( is_array( $err ) && ( $err['code'] ?? '' ) === 'settings_updated' ) {
                    continue;
                }
                $filtered[] = $err;
            }
            $detail = '' !== $db_err ? ' [' . esc_html( $db_err ) . ']' : '';
            $filtered[] = [
                'setting' => $failed_options[0],
                'code'    => 'sa_persistence_failed',
                'message' => 'تعذر التحقق من حفظ الإعدادات فعلياً في قاعدة البيانات (' . esc_html( implode( ', ', $failed_options ) ) . ').' . $detail . ' قد يوجد خطأ في قاعدة البيانات أو طبقة التخزين المؤقت.',
                'type'    => 'error',
            ];
            return $filtered;
        }
        return $errors;
    }

    public static function render_save_notices( $success_message = '✅ تم حفظ الإعدادات والتحقق من تخزينها بنجاح' ) {
        $notices_html = '';
        if ( function_exists( 'settings_errors' ) ) {
            ob_start();
            settings_errors();
            $notices_html = (string) ob_get_clean();
            echo $notices_html;
        }
        if ( isset( $_GET['settings-updated'] ) && false === strpos( $notices_html, 'notice-error' ) && false === strpos( $notices_html, 'settings_updated' ) ) {
            echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html( $success_message ) . '</strong></p></div>';
        }
    }

    public static function get( $key, $default = '' ) {
        if ( 'api_key' === $key && defined( 'SA_GEMINI_API_KEY' ) && SA_GEMINI_API_KEY ) {
            return SA_GEMINI_API_KEY;
        }
        if ( 'gateway_key' === $key && defined( 'SA_GATEWAY_KEY' ) && SA_GATEWAY_KEY ) {
            return SA_GATEWAY_KEY;
        }
        $config = get_option( self::OPTION, [] );
        if ( ! is_array( $config ) ) $config = [];
        return $config[ $key ] ?? $default;
    }

    public static function should_display() {
        if ( is_admin() ) return false;

        // Audience visibility is independent from page targeting.
        if ( is_user_logged_in() ) {
            if ( ! self::get( 'display_to_logged_in', true ) ) return false;
        } else {
            if ( ! self::get( 'display_to_guests', true ) ) return false;
        }
        $mode = self::get( 'display_mode', 'all' );
        $ids  = array_filter( array_map( 'absint', explode( ',', (string) self::get( 'display_page_ids', '' ) ) ) );
        switch ( $mode ) {
            case 'home': return is_front_page();
            case 'product': return function_exists( 'is_product' ) && is_product();
            case 'shop': return ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_category' ) && is_product_category() ) || ( function_exists( 'is_product' ) && is_product() );
            case 'pages': return ! empty( $ids ) && is_page( $ids );
            case 'except_pages': return empty( $ids ) || ! is_page( $ids );
            default: return true;
        }
    }

    /**
     * AJAX: test a provider's connectivity without spending tokens.
     */
    public static function ajax_test_provider() {
        check_ajax_referer( 'sa_test_provider', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'صلاحيات غير كافية' ], 403 );
        }

        $provider = sanitize_key( $_POST['provider'] ?? '' );
        $c = get_option( self::OPTION, [] );
        if ( ! is_array( $c ) ) $c = [];

        $reply_ok = function( $prov, $code, $msg ) {
            self::save_provider_test_result( $prov, true, $code, $msg );
            wp_send_json_success( [ 'message' => $msg, 'http_code' => (int) $code, 'tested_at' => time() ] );
        };
        $reply_err = function( $prov, $code, $msg ) {
            self::save_provider_test_result( $prov, false, $code, $msg );
            wp_send_json_error( [ 'message' => $msg, 'http_code' => (int) $code, 'tested_at' => time() ] );
        };

        switch ( $provider ) {

            case 'gateway':
                $url = $c['gateway_url'] ?? '';
                if ( empty( $url ) ) {
                    $reply_err( 'gateway', 400, 'Gateway URL فارغ' );
                    return;
                }

                $key = self::get( 'gateway_key', '' );
                $headers = [ 'Content-Type' => 'application/json' ];
                if ( $key ) $headers['Authorization'] = 'Bearer ' . $key;

                // Try /models first (no token cost)
                $base = preg_replace( '#/(?:v1|api)/.*$#', '', $url );
                $test_url = rtrim( $base, '/' ) . '/v1/models';

                $response = wp_remote_get( $test_url, [ 'timeout' => 10, 'headers' => $headers ] );
                if ( is_wp_error( $response ) ) {
                    $reply_err( 'gateway', 502, 'خطأ شبكة: ' . esc_html( $response->get_error_message() ) );
                    return;
                }

                $code = (int) wp_remote_retrieve_response_code( $response );
                if ( $code >= 200 && $code < 300 ) {
                    $reply_ok( 'gateway', $code, "يعمل (HTTP {$code})" );
                    return;
                }
                if ( $code === 401 || $code === 403 ) {
                    $reply_err( 'gateway', $code, "المفتاح مرفوض (HTTP {$code})" );
                    return;
                }

                // /models not supported → try minimal chat (1 token cost)
                if ( $code === 404 ) {
                    $response = wp_remote_post( $url, [
                        'timeout' => 15,
                        'headers' => $headers,
                        'body'    => wp_json_encode( [
                            'model'      => $c['model'] ?? 'test',
                            'messages'   => [ [ 'role' => 'user', 'content' => 'hi' ] ],
                            'max_tokens' => 1,
                        ] ),
                    ] );
                    if ( is_wp_error( $response ) ) {
                        $reply_err( 'gateway', 502, 'خطأ شبكة' );
                        return;
                    }
                    $code = (int) wp_remote_retrieve_response_code( $response );
                    if ( $code >= 200 && $code < 300 ) {
                        $reply_ok( 'gateway', $code, "يعمل (HTTP {$code})" );
                        return;
                    }
                }

                $reply_err( 'gateway', $code, "HTTP {$code}" );
                return;

            case 'ollama':
                $url = trim( (string) ( $c['ollama_url'] ?? 'http://172.18.0.8:11434/v1/chat/completions' ) );
                if ( '' === $url ) {
                    $reply_err( 'ollama', 400, 'Ollama URL فارغ (معطّل)' );
                    return;
                }
                $base = preg_replace( '#/(?:v1|api)/.*$#', '', $url );
                $tags_url = rtrim( $base, '/' ) . '/api/tags';

                $response = wp_remote_get( $tags_url, [ 'timeout' => 10 ] );
                if ( is_wp_error( $response ) ) {
                    $reply_err( 'ollama', 502, 'خطأ شبكة: ' . esc_html( $response->get_error_message() ) );
                    return;
                }
                $code = (int) wp_remote_retrieve_response_code( $response );
                if ( $code >= 200 && $code < 300 ) {
                    $data   = json_decode( wp_remote_retrieve_body( $response ), true );
                    $models = array_column( $data['models'] ?? [], 'name' );
                    $summary = ! empty( $models )
                        ? ' — نماذج: ' . implode( ', ', array_slice( $models, 0, 3 ) )
                        : '';
                    $reply_ok( 'ollama', $code, "يعمل (HTTP {$code}){$summary}" );
                    return;
                }
                $reply_err( 'ollama', $code, "HTTP {$code}" );
                return;

            case 'gemini':
                $key = self::get( 'api_key', '' );
                if ( empty( $key ) ) {
                    $reply_err( 'gemini', 400, 'Gemini API Key فارغ' );
                    return;
                }

                $response = wp_remote_get(
                    'https://generativelanguage.googleapis.com/v1beta/models',
                    [ 'timeout' => 10, 'headers' => [ 'x-goog-api-key' => $key ] ]
                );
                if ( is_wp_error( $response ) ) {
                    $reply_err( 'gemini', 502, 'خطأ شبكة: ' . esc_html( $response->get_error_message() ) );
                    return;
                }
                $code = (int) wp_remote_retrieve_response_code( $response );
                if ( $code >= 200 && $code < 300 ) {
                    $reply_ok( 'gemini', $code, "يعمل (HTTP {$code})" );
                    return;
                }
                if ( $code === 400 || $code === 401 || $code === 403 ) {
                    $reply_err( 'gemini', $code, "المفتاح مرفوض (HTTP {$code})" );
                    return;
                }
                $reply_err( 'gemini', $code, "HTTP {$code}" );
                return;

            default:
                wp_send_json_error( [ 'message' => 'مزود غير معروف' ] );
                return;
        }
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $c                 = get_option( self::OPTION, [] );
        if ( ! is_array( $c ) ) $c = [];
        $mode              = $c['display_mode'] ?? 'all';
        $page_ids          = $c['display_page_ids'] ?? '';
        $show_guests       = array_key_exists( 'display_to_guests', $c ) ? (bool) $c['display_to_guests'] : true;
        $show_logged_in    = array_key_exists( 'display_to_logged_in', $c ) ? (bool) $c['display_to_logged_in'] : true;
        $gateway_url       = trim( (string) ( $c['gateway_url'] ?? '' ) );
        $ollama_url        = trim( (string) ( $c['ollama_url'] ?? 'http://172.18.0.8:11434/v1/chat/completions' ) );
        $version           = defined( 'MBA_VERSION' ) ? MBA_VERSION : 'dev';
        $is_local_gateway  = ( $gateway_url !== '' && preg_match( '#^https?://(172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|10\.|127\.)#i', $gateway_url ) );
        $is_local_ollama   = ( $ollama_url !== '' && preg_match( '#^https?://(172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|10\.|127\.)#i', $ollama_url ) );
        $has_const_gemini  = defined( 'SA_GEMINI_API_KEY' ) && SA_GEMINI_API_KEY;
        $has_const_gateway = defined( 'SA_GATEWAY_KEY' ) && SA_GATEWAY_KEY;
        $has_gemini_key    = $has_const_gemini || ! empty( $c['api_key'] );
        $has_gateway_key   = $has_const_gateway || ! empty( $c['gateway_key'] );
        $provider          = $c['provider'] ?? 'gateway';
        $test_nonce        = wp_create_nonce( 'sa_test_provider' );
        $last_tests        = self::get_last_provider_tests();

        $chains = [
            'gateway' => 'NewAPI Gateway → Ollama/Qwen → Gemini Direct',
            'ollama'  => 'Ollama/Qwen → Gemini Direct',
            'gemini'  => 'Gemini Direct فقط',
        ];
        $active_chain = $chains[ $provider ] ?? $chains['gateway'];

        $render_test_badge = function( $prov ) use ( $last_tests ) {
            if ( empty( $last_tests[ $prov ] ) || ! is_array( $last_tests[ $prov ] ) ) {
                return [ 'class' => 'sa-badge--neutral', 'text' => 'لم يُختبر بعد' ];
            }
            $t    = $last_tests[ $prov ];
            $ok   = ! empty( $t['ok'] );
            $time = ! empty( $t['tested_at'] ) ? date_i18n( 'Y-m-d H:i', (int) $t['tested_at'] ) : '';
            $msg  = trim( (string) ( $t['message'] ?? '' ) );
            $txt  = ( $ok ? '✅ ' : '❌ ' ) . ( '' !== $msg ? $msg : ( $ok ? 'يعمل' : 'فشل' ) ) . ( '' !== $time ? ' (' . $time . ')' : '' );
            return [ 'class' => $ok ? 'sa-badge--success' : 'sa-badge--danger', 'text' => $txt ];
        };

        $gw_badge  = $render_test_badge( 'gateway' );
        $ol_badge  = $render_test_badge( 'ollama' );
        $gem_badge = $render_test_badge( 'gemini' );
        ?>
        <div class="wrap sa-admin-wrap" dir="rtl">
            <div class="sa-page-header">
                <div class="sa-page-title-row">
                    <h1 class="sa-page-title">
                        ⚙️ مركز إعدادات الوكيل الذكي ومزودي الذكاء
                        <span class="sa-badge sa-badge--primary">v<?php echo esc_html( $version ); ?></span>
                    </h1>
                    <p class="sa-page-subtitle">إدارة سلسلة مزودي الذكاء الاصطناعي (NewAPI Gateway ثم Ollama/Qwen ثم Gemini) ومظهر نافذة المحادثة والجمهور المستهدف.</p>
                </div>
                <div class="sa-header-links">
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-customer-service' ) ); ?>">🤖 خدمة العملاء والشخصية</a>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp' ) ); ?>">💬 WhatsApp &amp; AutoMate</a>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor-diagnostics' ) ); ?>">🩺 سجل التشخيص</a>
                </div>
            </div>

            <?php self::render_save_notices(); ?>

            <!-- Status Overview Dashboard -->
            <div class="sa-status-grid">
                <div class="sa-stat-tile is-primary">
                    <div class="sa-stat-label">سلسلة المزودين النشطة</div>
                    <div class="sa-stat-val"><?php echo esc_html( strtoupper( $provider ) ); ?> أولاً</div>
                    <div class="sa-stat-meta" dir="ltr"><?php echo esc_html( $active_chain ); ?></div>
                </div>
                <div class="sa-stat-tile <?php echo '' !== $gateway_url ? 'is-success' : 'is-warning'; ?>">
                    <div class="sa-stat-label">1. NewAPI Gateway</div>
                    <div class="sa-stat-val"><?php echo '' !== $gateway_url ? 'مُعدّ' : 'غير مُعدّ'; ?></div>
                    <div class="sa-stat-meta">المفتاح: <?php echo $has_gateway_key ? 'محفوظ' : 'غير محفوظ'; ?> | <?php echo esc_html( $gw_badge['text'] ); ?></div>
                </div>
                <div class="sa-stat-tile <?php echo '' !== $ollama_url ? 'is-success' : 'is-warning'; ?>">
                    <div class="sa-stat-label">2. Ollama / Qwen</div>
                    <div class="sa-stat-val"><?php echo '' !== $ollama_url ? esc_html( (string) ( $c['ollama_model'] ?? 'qwen2.5:1.5b' ) ) : 'معطّل'; ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( $ol_badge['text'] ); ?></div>
                </div>
                <div class="sa-stat-tile <?php echo $has_gemini_key ? 'is-success' : 'is-warning'; ?>">
                    <div class="sa-stat-label">3. Gemini Direct</div>
                    <div class="sa-stat-val"><?php echo $has_gemini_key ? 'مفتاح محفوظ' : 'غير مُعدّ'; ?></div>
                    <div class="sa-stat-meta"><?php echo esc_html( $gem_badge['text'] ); ?></div>
                </div>
            </div>

            <?php if ( $is_local_gateway ) : ?>
                <div class="sa-alert sa-alert--warning">
                    <strong>⚠️ تنبيه عنوان Gateway محلي:</strong>
                    <span>Gateway URL يشير إلى عنوان IP محلي (<code dir="ltr"><?php echo esc_html( $gateway_url ); ?></code>). إذا كان المتجر على بيئة أخرى أو خلف Proxy/CDN، قد لا يعمل هذا الرابط.</span>
                </div>
            <?php endif; ?>

            <?php if ( $is_local_ollama && in_array( $provider, [ 'gateway', 'ollama' ], true ) ) : ?>
                <div class="sa-alert sa-alert--warning">
                    <strong>⚠️ تنبيه Ollama على شبكة داخلية:</strong>
                    <span>الرابط <code dir="ltr"><?php echo esc_html( $ollama_url ); ?></code> يشير إلى عنوان شبكة Docker/محلي. إذا لم تكن حاوية Ollama تعمل على هذا العنوان تحديداً، فستظهر أخطاء <code>network_error</code> في السجل. حدّث العنوان أو اتركه فارغاً لتعطيل Ollama.</span>
                </div>
            <?php endif; ?>

            <?php if ( ! $has_gemini_key && ( 'gemini' === $provider || ( 'ollama' === $provider && '' === $ollama_url ) ) ) : ?>
                <div class="sa-alert sa-alert--warning">
                    <strong>⚠️ تنبيه Gemini:</strong>
                    <span>لا يوجد <code>Gemini API Key</code> مُدخل ولا مزود أساسي نشط. أدخل مفتاح Gemini أو فعّل Gateway / Ollama.</span>
                </div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'sa_group' ); ?>

                <!-- Primary Provider Selection -->
                <div class="sa-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">🔄 أولوية سلسلة الاحتياطي (Fallback Chain)</h2>
                            <p class="sa-card-desc">يبدأ الوكيل من المزود الأساسي المختار، وينتقل تلقائياً للخطوة التالية في السلسلة عند حدوث خطأ شبكة أو انقطاع.</p>
                        </div>
                        <span class="sa-badge sa-badge--primary" dir="ltr"><?php echo esc_html( $active_chain ); ?></span>
                    </div>

                    <div class="sa-field">
                        <div class="sa-field-top">
                            <label class="sa-field-label" for="sa_provider_select">مزود الذكاء الاصطناعي (الأساسي)</label>
                        </div>
                        <div class="sa-field-control">
                            <select id="sa_provider_select" class="sa-select-full" name="<?php echo esc_attr( self::OPTION ); ?>[provider]">
                                <option value="gateway" <?php selected( $c['provider'] ?? 'gateway', 'gateway' ); ?>>1. NewAPI Gateway (ثم Ollama/Qwen ثم Gemini Direct)</option>
                                <option value="ollama" <?php selected( $c['provider'] ?? '', 'ollama' ); ?>>2. Ollama / Qwen (ثم Gemini Direct)</option>
                                <option value="gemini" <?php selected( $c['provider'] ?? '', 'gemini' ); ?>>3. Gemini مباشر فقط</option>
                            </select>
                            <p class="sa-help">ترتيب الاحتياطي ثابت وآمن: يبدأ من الاختيار المحدد ولا يتوقف إلا عند رفض المصادقة (401/403) أو طلب غير صالح (400).</p>
                        </div>
                    </div>
                </div>

                <!-- Providers Grid -->
                <div class="sa-two-col">
                    <!-- NewAPI Gateway -->
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">🌐 1. NewAPI Gateway</h2>
                                <p class="sa-card-desc">بوابة موحدة متوافقة مع OpenAI لإدارة النماذج والمفاتيح.</p>
                            </div>
                            <span class="sa-test-result sa-badge <?php echo esc_attr( $gw_badge['class'] ); ?>" id="sa-test-gateway"><?php echo esc_html( $gw_badge['text'] ); ?></span>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_url">Gateway URL</label>
                                    <button type="button" class="sa-btn sa-btn--sm sa-test-btn" data-provider="gateway" data-nonce="<?php echo esc_attr( $test_nonce ); ?>">🧪 اختبار Gateway</button>
                                </div>
                                <div class="sa-field-control">
                                    <input id="sa_url" type="url" name="<?php echo esc_attr( self::OPTION ); ?>[gateway_url]" value="<?php echo esc_attr( $c['gateway_url'] ?? '' ); ?>" class="regular-text" dir="ltr" placeholder="http://host:port/v1/chat/completions">
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_key">Gateway Token</label>
                                    <?php if ( $has_const_gateway ) : ?>
                                        <span class="sa-badge sa-badge--primary">SA_GATEWAY_KEY</span>
                                    <?php elseif ( ! empty( $c['gateway_key'] ) ) : ?>
                                        <span class="sa-badge sa-badge--success">محفوظ</span>
                                    <?php endif; ?>
                                </div>
                                <div class="sa-field-control">
                                    <div class="sa-input-row">
                                        <input id="sa_key" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[gateway_key]" value="" placeholder="<?php echo ! empty( $c['gateway_key'] ) ? 'محفوظ — اتركه فارغاً للإبقاء عليه' : 'sk-...'; ?>" class="regular-text" dir="ltr" autocomplete="new-password" style="flex:1 1 220px;">
                                        <button type="button" class="sa-btn sa-btn--sm sa-meta-toggle-secret" data-target="sa_key" aria-pressed="false">إظهار</button>
                                    </div>
                                    <?php if ( ! empty( $c['gateway_key'] ) ) : ?>
                                        <label class="sa-check-item" style="background:var(--sa-danger-soft);border-color:var(--sa-danger-border);color:var(--sa-danger);">
                                            <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_gateway_key]" value="1">
                                            <span>مسح المفتاح الحالي المحفوظ في قاعدة البيانات</span>
                                        </label>
                                    <?php endif; ?>
                                    <?php if ( $has_const_gateway ) : ?>
                                        <p class="sa-help">ℹ️ يُستخدم حالياً المفتاح المعرّف برمجياً عبر <code>SA_GATEWAY_KEY</code>.</p>
                                    <?php elseif ( ! empty( $c['gateway_key'] ) ) : ?>
                                        <p class="sa-help">🔒 المفتاح محفوظ ولا يُعرض مطلقاً لأسباب أمنية. اترك الحقل فارغاً للإبقاء عليه.</p>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_model">Model (Gateway)</label>
                                </div>
                                <div class="sa-field-control">
                                    <input id="sa_model" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[model]" value="<?php echo esc_attr( $c['model'] ?? 'smart-advisor' ); ?>" class="regular-text" dir="ltr" pattern="[a-zA-Z0-9._\-/:@]+" title="حروف إنجليزية وأرقام والرموز . _ - / : @">
                                    <p class="sa-help">مثال: <code>smart-advisor</code> أو <code>gemini-2.5-flash</code> أو <code>qwen/qwen2.5-7b</code></p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Ollama / Qwen + Gemini Direct -->
                    <div class="sa-form-stack">
                        <div class="sa-card" style="margin-bottom:0;">
                            <div class="sa-card-head">
                                <div class="sa-card-title-group">
                                    <h2 class="sa-card-title">🦙 2. Ollama / Qwen (محلي أو حاوية)</h2>
                                    <p class="sa-card-desc">يعمل كمحرك احتياطي أو أساسي لتقليل التكلفة وحفظ الخصوصية.</p>
                                </div>
                                <span class="sa-test-result sa-badge <?php echo esc_attr( $ol_badge['class'] ); ?>" id="sa-test-ollama"><?php echo esc_html( $ol_badge['text'] ); ?></span>
                            </div>
                            <div class="sa-form-stack">
                                <div class="sa-field">
                                    <div class="sa-field-top">
                                        <label class="sa-field-label" for="sa_ollama_url">Ollama URL</label>
                                        <button type="button" class="sa-btn sa-btn--sm sa-test-btn" data-provider="ollama" data-nonce="<?php echo esc_attr( $test_nonce ); ?>">🧪 اختبار Ollama</button>
                                    </div>
                                    <div class="sa-field-control">
                                        <input id="sa_ollama_url" type="url" name="<?php echo esc_attr( self::OPTION ); ?>[ollama_url]" value="<?php echo esc_attr( $c['ollama_url'] ?? 'http://172.18.0.8:11434/v1/chat/completions' ); ?>" class="regular-text" dir="ltr" placeholder="http://host:11434/v1/chat/completions">
                                        <p class="sa-help">اترك الحقل فارغاً لتعطيل Ollama وتجنب محاولات الاتصال وأخطاء <code>network_error</code> في السجل.</p>
                                    </div>
                                </div>

                                <div class="sa-field">
                                    <div class="sa-field-top">
                                        <label class="sa-field-label" for="sa_ollama_model">Ollama Model</label>
                                    </div>
                                    <div class="sa-field-control">
                                        <input id="sa_ollama_model" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[ollama_model]" value="<?php echo esc_attr( $c['ollama_model'] ?? 'qwen2.5:1.5b' ); ?>" class="regular-text" dir="ltr" placeholder="qwen2.5:1.5b">
                                        <p class="sa-help">مثال: <code>qwen2.5:1.5b</code> أو <code>llama3.2:3b</code></p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="sa-card" style="margin-bottom:0;">
                            <div class="sa-card-head">
                                <div class="sa-card-title-group">
                                    <h2 class="sa-card-title">✨ 3. Gemini Direct</h2>
                                    <p class="sa-card-desc">الاحتياطي السحابي المباشر عبر Google Generative Language API.</p>
                                </div>
                                <span class="sa-test-result sa-badge <?php echo esc_attr( $gem_badge['class'] ); ?>" id="sa-test-gemini"><?php echo esc_html( $gem_badge['text'] ); ?></span>
                            </div>
                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_api_key">Gemini API Key</label>
                                    <button type="button" class="sa-btn sa-btn--sm sa-test-btn" data-provider="gemini" data-nonce="<?php echo esc_attr( $test_nonce ); ?>">🧪 اختبار Gemini</button>
                                </div>
                                <div class="sa-field-control">
                                    <div class="sa-input-row">
                                        <input id="sa_api_key" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[api_key]" value="" placeholder="<?php echo ! empty( $c['api_key'] ) ? 'محفوظ — اتركه فارغاً' : 'AIza...'; ?>" class="regular-text" dir="ltr" autocomplete="new-password" style="flex:1 1 220px;">
                                        <button type="button" class="sa-btn sa-btn--sm sa-meta-toggle-secret" data-target="sa_api_key" aria-pressed="false">إظهار</button>
                                    </div>
                                    <?php if ( ! empty( $c['api_key'] ) ) : ?>
                                        <label class="sa-check-item" style="background:var(--sa-danger-soft);border-color:var(--sa-danger-border);color:var(--sa-danger);">
                                            <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_api_key]" value="1">
                                            <span>مسح المفتاح الحالي المحفوظ</span>
                                        </label>
                                    <?php endif; ?>
                                    <?php if ( $has_const_gemini ) : ?>
                                        <p class="sa-help">ℹ️ يُستخدم حالياً المفتاح المعرّف برمجياً عبر <code>SA_GEMINI_API_KEY</code>.</p>
                                    <?php elseif ( ! empty( $c['api_key'] ) ) : ?>
                                        <p class="sa-help">🔒 المفتاح محفوظ ولا يُعرض. اترك الحقل فارغاً للإبقاء عليه.</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Read-Only Runtime Reference Accordion -->
                <details class="sa-accordion" style="margin-top:16px;">
                    <summary>
                        <span>ℹ️ ثوابت التشغيل الفعلية للمحرك وقاطع الدائرة (للقراءة فقط)</span>
                        <span class="sa-badge sa-badge--neutral">مرجع برمجي بدون تعديل</span>
                    </summary>
                    <div class="sa-accordion-body">
                        <p class="sa-help" style="margin-bottom:10px;">القيم التالية مضبوطة برمجياً داخل <code>Core_Gemini</code> ولا تُضاف لها إعدادات جديدة لضمان ثبات البروتوكول:</p>
                        <div class="sa-test-kv-grid">
                            <div class="sa-kv-box">
                                <div class="sa-kv-k">Temperature (Gateway / Ollama)</div>
                                <div class="sa-kv-v" dir="ltr">0.7</div>
                            </div>
                            <div class="sa-kv-box">
                                <div class="sa-kv-k">حد التوليد في Ollama (max_tokens / num_predict)</div>
                                <div class="sa-kv-v" dir="ltr">200 (num_ctx: 16384 في /api/chat)</div>
                            </div>
                            <div class="sa-kv-box">
                                <div class="sa-kv-k">قاطع الدائرة التلقائي (Circuit Breaker)</div>
                                <div class="sa-kv-v">يتخطى المزود 60 ثانية بعد فشلين متتاليين</div>
                            </div>
                        </div>
                    </div>
                </details>

                <!-- Widget Design & Audience/Visibility -->
                <div class="sa-two-col">
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">🎨 تصميم زر المحادثة في المتجر</h2>
                                <p class="sa-card-desc">يتحكم في أيقونة الدردشة العائمة داخل صفحات WooCommerce.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_color">لون الزر</label>
                                    <code dir="ltr"><?php echo esc_html( $c['icon_color'] ?? '#e91e63' ); ?></code>
                                </div>
                                <div class="sa-field-control">
                                    <input id="sa_color" type="color" name="<?php echo esc_attr( self::OPTION ); ?>[icon_color]" value="<?php echo esc_attr( $c['icon_color'] ?? '#e91e63' ); ?>" style="width:72px;height:44px;padding:4px;">
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_symbol">نص زر المحادثة</label>
                                </div>
                                <div class="sa-field-control">
                                    <input id="sa_symbol" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[icon_symbol]" value="<?php echo esc_attr( self::sanitize_icon_symbol( $c['icon_symbol'] ?? 'دردشة' ) ); ?>" maxlength="12" style="max-width:200px;" placeholder="دردشة">
                                    <div class="sa-btn-row">
                                        <?php foreach ( [ 'دردشة', 'اسألنا', 'مساعد', 'AI', 'تواصل' ] as $preset ) : ?>
                                            <button type="button" class="sa-btn sa-btn--sm sa-symbol-preset" data-val="<?php echo esc_attr( $preset ); ?>"><?php echo esc_html( $preset ); ?></button>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="sa-help">اكتب نصاً قصيراً (بدلاً من الإيموجي لضمان التوافق مع قواعد البيانات غير الداعمة لـ utf8mb4).</p>
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_pos">الموضع الافتراضي</label>
                                </div>
                                <div class="sa-field-control">
                                    <select id="sa_pos" class="sa-select-full" name="<?php echo esc_attr( self::OPTION ); ?>[position]">
                                        <option value="bottom-right" <?php selected( $c['position'] ?? 'bottom-right', 'bottom-right' ); ?>>أسفل اليمين</option>
                                        <option value="bottom-left" <?php selected( $c['position'] ?? '', 'bottom-left' ); ?>>أسفل اليسار</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">👥 الجمهور وأماكن الظهور</h2>
                                <p class="sa-card-desc">تحكم في من يرى أيقونة الدردشة وفي أي صفحات تظهر.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <span class="sa-field-label">الجمهور المسموح له</span>
                                <div class="sa-form-stack" style="gap:8px;margin-top:4px;">
                                    <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[display_to_guests]" value="0">
                                    <label class="sa-check-item">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[display_to_guests]" value="1" <?php checked( $show_guests ); ?>>
                                        <span><strong>الزوار غير المسجلين</strong><br><small class="sa-help">عند إلغاء التحديد تختفي الأيقونة عن الزوار فقط.</small></span>
                                    </label>

                                    <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[display_to_logged_in]" value="0">
                                    <label class="sa-check-item">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[display_to_logged_in]" value="1" <?php checked( $show_logged_in ); ?>>
                                        <span><strong>الأعضاء المسجلون</strong><br><small class="sa-help">عند إلغاء التحديد تختفي الأيقونة عن الأعضاء المسجلين فقط.</small></span>
                                    </label>
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_mode">نطاق الظهور</label>
                                </div>
                                <div class="sa-field-control">
                                    <select id="sa_mode" class="sa-select-full" name="<?php echo esc_attr( self::OPTION ); ?>[display_mode]">
                                        <option value="all" <?php selected( $mode, 'all' ); ?>>كل الصفحات</option>
                                        <option value="home" <?php selected( $mode, 'home' ); ?>>الرئيسية فقط</option>
                                        <option value="shop" <?php selected( $mode, 'shop' ); ?>>المتجر والتصنيفات والمنتجات</option>
                                        <option value="product" <?php selected( $mode, 'product' ); ?>>المنتجات فقط</option>
                                        <option value="pages" <?php selected( $mode, 'pages' ); ?>>صفحات محددة</option>
                                        <option value="except_pages" <?php selected( $mode, 'except_pages' ); ?>>كل الصفحات ما عدا المحددة</option>
                                    </select>
                                </div>
                            </div>

                            <div class="sa-field">
                                <div class="sa-field-top">
                                    <label class="sa-field-label" for="sa_page_ids">معرّفات الصفحات (Page IDs)</label>
                                </div>
                                <div class="sa-field-control">
                                    <input id="sa_page_ids" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[display_page_ids]" value="<?php echo esc_attr( $page_ids ); ?>" class="regular-text" dir="ltr" placeholder="12, 34, 56">
                                    <p class="sa-help">أرقام الصفحات مفصولة بفواصل (يُستخدم مع «صفحات محددة» أو «ما عدا المحددة»).</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sa-save-bar">
                    <span class="sa-help">يتم التحقق من كتابة الإعدادات فعلياً في قاعدة البيانات عند الحفظ وتصفية قواطع الدائرة تلقائياً.</span>
                    <?php submit_button( '💾 حفظ الإعدادات' ); ?>
                </div>
            </form>
        </div>
        <?php
    }
}


/** Backward-compatible settings facade for the modular core. */
if ( ! class_exists( 'Core_Settings' ) ) { class Core_Settings extends SA_Settings {} }