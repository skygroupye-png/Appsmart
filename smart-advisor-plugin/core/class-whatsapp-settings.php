<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Settings {
    const OPTION                     = 'sa_whatsapp_config';
    const SECRETS_OPTION             = 'sa_whatsapp_meta_secrets';
    const VERIFY_TOKEN_MIGRATION_OPTION = 'sa_meta_verify_token_migrated_v1';
    const DEFAULT_META_GRAPH_VERSION = 'v23.0';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 45 );
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
        add_action( 'init', [ __CLASS__, 'migrate_legacy_verify_token' ], 1 );
        add_action( 'wp_ajax_sa_test_meta_connection', [ __CLASS__, 'ajax_test_meta_connection' ] );
        add_filter( 'option_page_capability_sa_whatsapp_group', [ __CLASS__, 'required_capability' ] );
    }

    public static function required_capability() {
        return 'manage_options';
    }

    public static function defaults() {
        return [
            'enabled'        => 1,
            'integration_enabled' => 1,
            'memory_sync_enabled' => 1,
            'knowledge_enabled' => 1,
            'bot_name'       => 'مساعد المتجر',
            'memory_minutes' => 15,
            'reply_mode'     => 'single_link',
            'whatsapp_number'            => '',
            'strict_sender_phone'        => 0,
            'inbox_retention_days'       => 14,
            'meta_webhook_enabled'       => 1,
            'meta_delivery_mode'         => 'auto_api',
            'hybrid_day_start'           => '09:00',
            'hybrid_day_end'             => '21:00',
            'meta_send_product_cards'    => 1,
            'meta_phone_echo_cooldown_min' => 15,
            'meta_phone_number_id'       => '',
            'meta_graph_version'         => self::DEFAULT_META_GRAPH_VERSION,
            'agent_core_enabled'         => 1,
            'link_request_message'  => 'لربط حسابك بالواتساب، أرسل رقم جوالك المسجل في المتجر (مثال: 777123456).

🔒 يُستخدم فقط لإنشاء رابط دخول مؤقت لمدة 10 دقائق.',
            'magic_link_msg'        => "✅ رابط الدخول إلى حسابك:\n\n{link}\n\n⏱️ صالح 10 دقائق ويُستخدم مرة واحدة.",
            'skills'         => [ 'greeting' => 1, 'product_search' => 1, 'offers' => 1 ],
            'max_history'    => 4,
            'reply_templates' => [
                'welcome' => "أهلاً بك! أنا {bot_name} من {store_name} 🌹",
                'products_intro' => 'وجدت لك هذه المنتجات:',
                'products_outro' => 'هل تريد تفاصيل أكثر أو مقارنة المنتجات؟',
                'no_products' => 'لم أجد منتجات مطابقة لطلبك حالياً. جرّب تغيير كلمات البحث أو أخبرني بما تبحث عنه.',
                'offers_intro' => 'هذه بعض العروض المتاحة حالياً:',
                'no_offers' => 'لا توجد منتجات عليها عروض ومتاحة للشراء حالياً.',
                'ask_clarification' => 'هل يمكنك توضيح طلبك أكثر حتى أساعدك بشكل أدق؟',
                'search_disabled' => 'البحث عن المنتجات غير متاح حالياً. يمكنك التواصل مع فريق المتجر للمساعدة.',
                'offers_disabled' => 'خدمة العروض والخصومات غير متاحة حالياً.',
                'service_error' => 'عذراً، أواجه مشكلة مؤقتة في الخدمة. حاول مرة أخرى بعد قليل.',
                'registration_success' => "✅ تم إنشاء حسابك بنجاح!\n\n🔐 لتفعيل الحساب وتعيين كلمة المرور، اضغط هنا:\n\n{link}\n\n⏱️ الرابط صالح 24 ساعة.",
                'registration_exists' => "ℹ️ هذا الرقم مسجل مسبقاً.\n\nللدخول، استخدم: اربط حسابي {phone}",
                'registration_error' => '❌ تعذر إنشاء الحساب: {error}',
                'login_link_intro' => '🔗 جاري ربط رقمك {phone} بحسابك...',
                'new_account_intro' => '🆕 جاري تسجيل حساب جديد على رقمك {phone}...',
                'link_request' => "لربط حسابك بالواتساب، أرسل رقم جوالك المسجل في المتجر (مثال: 777123456).\n\n🔒 يُستخدم فقط لإنشاء رابط دخول مؤقت لمدة 10 دقائق.",
                'magic_link' => "✅ رابط الدخول إلى حسابك:\n\n{link}\n\n⏱️ صالح 10 دقائق ويُستخدم مرة واحدة.",
            ],
        ];
    }

    public static function get_config() {
        $saved = get_option( self::OPTION, [] );
        $config = wp_parse_args( is_array($saved) ? $saved : [], self::defaults() );
        if ( isset($saved['skills']) && is_array($saved['skills']) ) {
            $config['skills'] = wp_parse_args( $saved['skills'], self::defaults()['skills'] );
        }
        // Conversational templates are intentionally not loaded: AutoMate AI owns wording.
        $config['reply_templates'] = self::defaults()['reply_templates'];
        // Secrets must never be attached to get_config().
        unset(
            $config['meta_access_token'],
            $config['meta_app_secret'],
            $config['meta_verify_token'],
            $config['clear_meta_access_token'],
            $config['clear_meta_app_secret'],
            $config['clear_meta_verify_token']
        );
        return $config;
    }

    public static function menu() {
        add_submenu_page( 'smart-advisor', 'إعدادات الواتساب', 'إعدادات الواتساب', 'manage_options', 'sa-whatsapp', [ __CLASS__, 'render' ] );
    }

    public static function register() {
        register_setting( 'sa_whatsapp_group', self::OPTION, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
    }

    public static function has_wp_config_constant( $const_name ) {
        return defined( $const_name ) && '' !== trim( (string) constant( $const_name ) );
    }

    /**
     * Derive a 256-bit encryption key deterministically from WordPress cryptographic keys/salts using HKDF-SHA256.
     *
     * @return string|WP_Error 32-byte binary key
     */
    private static function derive_meta_crypto_key() {
        $parts        = [];
        $placeholders = [ 'put your unique phrase here', 'changeme', 'replace-me' ];
        $wp_consts    = [
            'AUTH_KEY',
            'SECURE_AUTH_KEY',
            'LOGGED_IN_KEY',
            'NONCE_KEY',
            'AUTH_SALT',
            'SECURE_AUTH_SALT',
            'LOGGED_IN_SALT',
            'NONCE_SALT',
        ];
        foreach ( $wp_consts as $const ) {
            if ( defined( $const ) ) {
                $val = (string) constant( $const );
                if ( '' !== trim( $val ) && ! in_array( strtolower( trim( $val ) ), $placeholders, true ) ) {
                    $parts[] = $const . '=' . $val;
                }
            }
        }
        if ( empty( $parts ) && function_exists( 'wp_salt' ) ) {
            $s1 = (string) wp_salt( 'auth' );
            $s2 = (string) wp_salt( 'secure_auth' );
            if ( '' !== trim( $s1 ) ) {
                $parts[] = 'wp_salt_auth=' . $s1;
            }
            if ( '' !== trim( $s2 ) ) {
                $parts[] = 'wp_salt_secure=' . $s2;
            }
        }
        if ( empty( $parts ) ) {
            return new WP_Error( 'sa_meta_missing_master_key', 'لا تتوفر مفاتيح WordPress (AUTH_KEY / salts) اللازمة لاشتقاق مفتاح التشفير.' );
        }

        $ikm  = implode( '|', $parts );
        $salt = 'sa_whatsapp_meta_secrets_salt_v1';
        $info = 'smart-advisor:meta-wa-secrets:aes-256-gcm:v1';

        if ( function_exists( 'hash_hkdf' ) ) {
            $derived = hash_hkdf( 'sha256', $ikm, 32, $info, $salt );
            if ( is_string( $derived ) && 32 === strlen( $derived ) ) {
                return $derived;
            }
        }

        // Pure-PHP RFC 5869 HKDF-SHA256 fallback (no extra extensions required).
        $prk = hash_hmac( 'sha256', $ikm, $salt, true );
        $t1  = hash_hmac( 'sha256', $info . "\x01", $prk, true );
        return substr( $t1, 0, 32 );
    }

    /**
     * Check whether authenticated AES-256-GCM encryption is supported on this PHP runtime.
     */
    public static function is_aes_256_gcm_supported() {
        if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) && function_exists( 'openssl_get_cipher_methods' ) ) {
            $methods = array_map( 'strtolower', (array) openssl_get_cipher_methods( true ) );
            if ( in_array( 'aes-256-gcm', $methods, true ) ) {
                return true;
            }
        }
        if ( function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
            return true;
        }
        return false;
    }

    /**
     * Encrypt a Meta secret value with AES-256-GCM and AAD bound to the field name.
     *
     * @param string $plaintext
     * @param string $field_key 'access_token', 'app_secret', or 'verify_token'
     * @return array|WP_Error
     */
    public static function encrypt_meta_secret( $plaintext, $field_key ) {
        $plaintext = (string) $plaintext;
        $field_key = sanitize_key( (string) $field_key );
        if ( '' === $plaintext || ! in_array( $field_key, [ 'access_token', 'app_secret', 'verify_token' ], true ) ) {
            return new WP_Error( 'sa_meta_invalid_secret_payload', 'بيانات التشفير غير صالحة.' );
        }

        $key = self::derive_meta_crypto_key();
        if ( is_wp_error( $key ) ) {
            return $key;
        }

        $aad = 'sa_meta_wa:v1:' . $field_key;

        // Primary: OpenSSL AES-256-GCM (built into standard PHP 7.4+ OpenSSL)
        if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_get_cipher_methods' ) ) {
            $methods = array_map( 'strtolower', (array) openssl_get_cipher_methods( true ) );
            if ( in_array( 'aes-256-gcm', $methods, true ) ) {
                try {
                    $iv = random_bytes( 12 );
                } catch ( Exception $e ) {
                    return new WP_Error( 'sa_meta_rng_failed', 'تعذر توليد IV عشوائي آمن.' );
                }
                $tag = '';
                $ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16 );
                if ( false === $ct || 16 !== strlen( (string) $tag ) ) {
                    return new WP_Error( 'sa_meta_encrypt_failed', 'فشل تشفير السر عبر AES-256-GCM.' );
                }
                return [
                    'v'   => 1,
                    'alg' => 'aes-256-gcm',
                    'iv'  => base64_encode( $iv ),
                    'tag' => base64_encode( $tag ),
                    'ct'  => base64_encode( $ct ),
                    'fp'  => substr( hash( 'sha256', $key ), 0, 8 ),
                    'at'  => gmdate( 'Y-m-d H:i:s' ),
                ];
            }
        }

        // Secondary fallback: libsodium hardware AES-256-GCM (if OpenSSL lacks GCM)
        if ( function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
            try {
                $nonce = random_bytes( SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES );
            } catch ( Exception $e ) {
                return new WP_Error( 'sa_meta_rng_failed', 'تعذر توليد Nonce عشوائي آمن.' );
            }
            $combined = sodium_crypto_aead_aes256gcm_encrypt( $plaintext, $aad, $nonce, $key );
            if ( ! is_string( $combined ) || strlen( $combined ) <= 16 ) {
                return new WP_Error( 'sa_meta_encrypt_failed', 'فشل تشفير السر عبر Sodium AES-256-GCM.' );
            }
            $tag = substr( $combined, -16 );
            $ct  = substr( $combined, 0, -16 );
            return [
                'v'   => 1,
                'alg' => 'sodium-aes-256-gcm',
                'iv'  => base64_encode( $nonce ),
                'tag' => base64_encode( $tag ),
                'ct'  => base64_encode( $ct ),
                'fp'  => substr( hash( 'sha256', $key ), 0, 8 ),
                'at'  => gmdate( 'Y-m-d H:i:s' ),
            ];
        }

        return new WP_Error( 'sa_meta_crypto_unavailable', 'امتداد AES-256-GCM غير متاح في بيئة PHP الحالية؛ لن يتم حفظ الأسرار كنص صريح.' );
    }

    /**
     * Decrypt a stored Meta secret envelope and verify authentication tag + AAD.
     *
     * @param mixed  $envelope
     * @param string $field_key
     * @return string|WP_Error
     */
    public static function decrypt_meta_secret( $envelope, $field_key ) {
        $field_key = sanitize_key( (string) $field_key );
        if ( ! is_array( $envelope ) || 1 !== (int) ( $envelope['v'] ?? 0 ) ) {
            return new WP_Error( 'sa_meta_invalid_envelope', 'تنسيق السر المشفر غير صالح.' );
        }
        $alg = (string) ( $envelope['alg'] ?? '' );
        $iv  = base64_decode( (string) ( $envelope['iv'] ?? '' ), true );
        $tag = base64_decode( (string) ( $envelope['tag'] ?? '' ), true );
        $ct  = base64_decode( (string) ( $envelope['ct'] ?? '' ), true );

        if ( false === $iv || false === $tag || false === $ct || 12 !== strlen( $iv ) || 16 !== strlen( $tag ) || '' === $ct ) {
            return new WP_Error( 'sa_meta_corrupted_ciphertext', 'البيانات المشفرة تالفة أو ناقصة.' );
        }

        $key = self::derive_meta_crypto_key();
        if ( is_wp_error( $key ) ) {
            return $key;
        }
        $aad = 'sa_meta_wa:v1:' . $field_key;

        if ( 'aes-256-gcm' === $alg && function_exists( 'openssl_decrypt' ) ) {
            $plain = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad );
            if ( false === $plain || '' === $plain ) {
                return new WP_Error( 'sa_meta_decrypt_failed', 'تعذر فك تشفير السر أو تحقق التوقيع.' );
            }
            return (string) $plain;
        }

        if ( 'sodium-aes-256-gcm' === $alg && function_exists( 'sodium_crypto_aead_aes256gcm_is_available' ) && sodium_crypto_aead_aes256gcm_is_available() ) {
            $plain = sodium_crypto_aead_aes256gcm_decrypt( $ct . $tag, $aad, $iv, $key );
            if ( false === $plain || '' === $plain ) {
                return new WP_Error( 'sa_meta_decrypt_failed', 'تعذر فك تشفير السر أو تحقق التوقيع.' );
            }
            return (string) $plain;
        }

        return new WP_Error( 'sa_meta_unsupported_alg', 'خوارزمية التشفير غير مدعومة.' );
    }

    private static function get_stored_meta_secrets() {
        $raw = get_option( self::SECRETS_OPTION, [] );
        return is_array( $raw ) ? $raw : [];
    }

    private static function save_stored_meta_secrets( array $secrets ) {
        $clean = [];
        foreach ( [ 'access_token', 'app_secret', 'verify_token' ] as $k ) {
            if ( isset( $secrets[ $k ] ) && is_array( $secrets[ $k ] ) ) {
                $clean[ $k ] = $secrets[ $k ];
            }
        }
        if ( empty( $clean ) ) {
            $res = delete_option( self::SECRETS_OPTION );
        } else {
            // Always store encrypted secrets with autoload = false.
            $res = update_option( self::SECRETS_OPTION, $clean, false );
        }
        if ( class_exists( 'SA_Settings' ) && method_exists( 'SA_Settings', 'clear_option_cache' ) ) {
            SA_Settings::clear_option_cache( self::SECRETS_OPTION );
        }
        return $res;
    }

    /**
     * One-time migration of the effective legacy Verify Token from wp-config.php
     * into encrypted database storage. After successful migration, the database
     * is the sole source for Verify Token; the legacy constant is ignored.
     *
     * This preserves the currently active token during the transition and allows
     * administrators to rotate or clear it from the settings screen afterwards.
     */
    public static function migrate_legacy_verify_token() {
        if ( get_option( self::VERIFY_TOKEN_MIGRATION_OPTION, false ) ) {
            return true;
        }

        $secrets = self::get_stored_meta_secrets();
        if ( self::has_wp_config_constant( 'SA_META_WA_VERIFY_TOKEN' ) ) {
            $legacy_value = trim( (string) constant( 'SA_META_WA_VERIFY_TOKEN' ) );
            // A previous request may have completed the encrypted write but failed
            // to persist the migration marker. Detect that case without rotating
            // the ciphertext on every subsequent request.
            if ( isset( $secrets['verify_token'] ) && is_array( $secrets['verify_token'] ) ) {
                $existing_plain = self::decrypt_meta_secret( $secrets['verify_token'], 'verify_token' );
                if ( is_string( $existing_plain ) && hash_equals( $legacy_value, $existing_plain ) ) {
                    update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
                    return true;
                }
            }
            $encrypted   = self::encrypt_meta_secret( $legacy_value, 'verify_token' );
            if ( is_wp_error( $encrypted ) ) {
                return false;
            }
            // Preserve the credential that was active before this upgrade.
            $secrets['verify_token'] = $encrypted;
            if ( ! self::save_stored_meta_secrets( $secrets ) ) {
                return false;
            }
            $check = self::decrypt_meta_secret( $encrypted, 'verify_token' );
            if ( ! is_string( $check ) || ! hash_equals( $legacy_value, $check ) ) {
                return false;
            }
            update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
            return true;
        }

        // If a database token already exists, mark the source transition complete.
        if ( isset( $secrets['verify_token'] ) && is_array( $secrets['verify_token'] ) ) {
            $check = self::decrypt_meta_secret( $secrets['verify_token'], 'verify_token' );
            if ( is_string( $check ) && '' !== $check ) {
                update_option( self::VERIFY_TOKEN_MIGRATION_OPTION, 1, false );
                return true;
            }
        }

        // Do not mark complete when nothing is configured; a constant may be
        // added later and should still be eligible for one-time migration.
        return false;
    }

    /**
     * Resolve a single Meta WhatsApp setting. Verify Token uses encrypted DB
     * storage after one-time migration; other credentials retain wp-config priority.
     * NOTE: Internal server-side use only; never pass secret values into HTML/REST/logs.
     *
     * @param string $field 'phone_number_id'|'graph_version'|'access_token'|'app_secret'|'verify_token'
     * @return array{value:string,configured:bool,source:string,source_label:string,db_saved:bool,decrypt_error:bool}
     */
    public static function resolve_meta_credential( $field ) {
        $field = sanitize_key( (string) $field );
        $const_map = [
            'phone_number_id' => 'SA_META_WA_PHONE_NUMBER_ID',
            'graph_version'   => 'SA_META_WA_GRAPH_VERSION',
            'access_token'    => 'SA_META_WA_ACCESS_TOKEN',
            'app_secret'      => 'SA_META_WA_APP_SECRET',
            'verify_token'    => 'SA_META_WA_VERIFY_TOKEN',
        ];
        $const_name = $const_map[ $field ] ?? '';

        $raw_cfg     = get_option( self::OPTION, [] );
        $raw_cfg     = is_array( $raw_cfg ) ? $raw_cfg : [];
        $raw_secrets = self::get_stored_meta_secrets();

        $db_saved = false;
        if ( 'phone_number_id' === $field ) {
            $db_saved = '' !== trim( (string) ( $raw_cfg['meta_phone_number_id'] ?? '' ) );
        } elseif ( 'graph_version' === $field ) {
            $db_saved = '' !== trim( (string) ( $raw_cfg['meta_graph_version'] ?? '' ) );
        } elseif ( in_array( $field, [ 'access_token', 'app_secret', 'verify_token' ], true ) ) {
            $db_saved = isset( $raw_secrets[ $field ] ) && is_array( $raw_secrets[ $field ] );
        }

        if ( 'verify_token' === $field ) {
            self::migrate_legacy_verify_token();
            $raw_secrets = self::get_stored_meta_secrets();
            $db_saved    = isset( $raw_secrets['verify_token'] ) && is_array( $raw_secrets['verify_token'] );
        }

        // Verify Token is deliberately database-first after migration so its
        // value can be managed from Smart Advisor settings. Other credentials
        // keep the established wp-config.php override behavior.
        if ( 'verify_token' !== $field && '' !== $const_name && self::has_wp_config_constant( $const_name ) ) {
            return [
                'value'         => trim( (string) constant( $const_name ) ),
                'configured'    => true,
                'source'        => 'wp-config',
                'source_label'  => 'wp-config.php',
                'db_saved'      => $db_saved,
                'decrypt_error' => false,
            ];
        }

        if ( 'phone_number_id' === $field ) {
            $pid = trim( (string) ( $raw_cfg['meta_phone_number_id'] ?? '' ) );
            if ( '' !== $pid ) {
                return [
                    'value'         => $pid,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => 'قاعدة البيانات',
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => '',
                'configured'    => false,
                'source'        => 'none',
                'source_label'  => 'غير مضبوط',
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        if ( 'graph_version' === $field ) {
            $ver = trim( (string) ( $raw_cfg['meta_graph_version'] ?? '' ) );
            if ( '' !== $ver && preg_match( '/^v[0-9]+\.[0-9]+$/', $ver ) ) {
                return [
                    'value'         => $ver,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => 'قاعدة البيانات',
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => self::DEFAULT_META_GRAPH_VERSION,
                'configured'    => true,
                'source'        => 'default',
                'source_label'  => 'الافتراضي (' . self::DEFAULT_META_GRAPH_VERSION . ')',
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        if ( in_array( $field, [ 'access_token', 'app_secret', 'verify_token' ], true ) && $db_saved ) {
            $plain = self::decrypt_meta_secret( $raw_secrets[ $field ], $field );
            if ( is_string( $plain ) && '' !== $plain ) {
                return [
                    'value'         => $plain,
                    'configured'    => true,
                    'source'        => 'database',
                    'source_label'  => 'قاعدة البيانات',
                    'db_saved'      => true,
                    'decrypt_error' => false,
                ];
            }
            return [
                'value'         => '',
                'configured'    => false,
                'source'        => 'database',
                'source_label'  => 'قاعدة البيانات (تعذر فك التشفير)',
                'db_saved'      => true,
                'decrypt_error' => true,
            ];
        }

        // If the one-time migration cannot complete (for example, crypto support
        // is temporarily unavailable), keep the legacy constant active so Meta
        // verification does not break during deployment. The settings field stays editable.
        if (
            'verify_token' === $field
            && ! get_option( self::VERIFY_TOKEN_MIGRATION_OPTION, false )
            && self::has_wp_config_constant( 'SA_META_WA_VERIFY_TOKEN' )
        ) {
            return [
                'value'         => trim( (string) constant( 'SA_META_WA_VERIFY_TOKEN' ) ),
                'configured'    => true,
                'source'        => 'wp-config-fallback',
                'source_label'  => 'wp-config.php (مؤقتاً حتى نجاح النقل)',
                'db_saved'      => false,
                'decrypt_error' => false,
            ];
        }

        return [
            'value'         => '',
            'configured'    => false,
            'source'        => 'none',
            'source_label'  => 'غير مضبوط',
            'db_saved'      => false,
            'decrypt_error' => false,
        ];
    }

    /**
     * Server-side helper returning only the active credential value with fallback default.
     */
    public static function get_meta_credential_value( $field, $default = '' ) {
        $resolved = self::resolve_meta_credential( $field );
        return ( '' !== $resolved['value'] ) ? $resolved['value'] : $default;
    }

    /**
     * Safe status metadata (never includes any secret values) for Admin UI and diagnostics.
     */
    public static function get_meta_credentials_status() {
        $out = [];
        foreach ( [ 'phone_number_id', 'access_token', 'app_secret', 'graph_version', 'verify_token' ] as $field ) {
            $res = self::resolve_meta_credential( $field );
            unset( $res['value'] );
            $out[ $field ] = $res;
        }
        return $out;
    }

    /**
     * Redact any Meta access tokens, app secrets, or Authorization bearers from logs/errors/responses.
     */
    public static function redact_secrets( $text ) {
        $s = (string) $text;
        if ( '' === $s ) {
            return '';
        }
        foreach ( [ 'access_token', 'app_secret', 'verify_token' ] as $secret_field ) {
            $val = self::get_meta_credential_value( $secret_field );
            if ( is_string( $val ) && strlen( $val ) >= 6 ) {
                $s = str_replace( $val, '[REDACTED_' . strtoupper( $secret_field ) . ']', $s );
            }
        }
        $s = (string) preg_replace( '/(Authorization\s*:\s*Bearer\s+|Bearer\s+)[A-Za-z0-9._\-~+\/=]{6,}/i', '$1[REDACTED]', $s );
        $s = (string) preg_replace( '/\bEAA[A-Za-z0-9]{12,}\b/', '[REDACTED_META_TOKEN]', $s );
        $s = (string) preg_replace( '/([?&](?:access_token|appsecret_proof)=)[^&\s]+/i', '$1[REDACTED]', $s );
        return $s;
    }

    public static function sanitize( $input ) {
        $defaults = self::defaults();
        $old      = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) {
            $old = [];
        }
        if ( ! is_array( $input ) ) {
            return wp_parse_args( $old, $defaults );
        }

        $is_form_submit = ! empty( $input['_sa_form_submit'] );
        $base           = wp_parse_args( $old, $defaults );
        $out            = $defaults;

        foreach ( [ 'enabled', 'integration_enabled', 'memory_sync_enabled', 'knowledge_enabled', 'strict_sender_phone', 'meta_webhook_enabled', 'meta_send_product_cards', 'agent_core_enabled' ] as $bool_key ) {
            if ( $is_form_submit ) {
                $out[ $bool_key ] = ! empty( $input[ $bool_key ] ) ? 1 : 0;
            } elseif ( array_key_exists( $bool_key, $input ) ) {
                $out[ $bool_key ] = ! empty( $input[ $bool_key ] ) ? 1 : 0;
            } else {
                $out[ $bool_key ] = ! empty( $base[ $bool_key ] ) ? 1 : 0;
            }
        }

        $valid_delivery = [ 'auto_api', 'draft_only', 'schedule_hybrid' ];
        $cand_delivery  = sanitize_key( (string) ( $input['meta_delivery_mode'] ?? $base['meta_delivery_mode'] ) );
        $out['meta_delivery_mode'] = in_array( $cand_delivery, $valid_delivery, true ) ? $cand_delivery : 'auto_api';

        foreach ( [ 'hybrid_day_start', 'hybrid_day_end' ] as $time_key ) {
            $cand_t = trim( (string) ( $input[ $time_key ] ?? $base[ $time_key ] ) );
            $out[ $time_key ] = preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $cand_t ) ? $cand_t : $defaults[ $time_key ];
        }
        $out['meta_phone_echo_cooldown_min'] = max( 1, min( 120, absint( $input['meta_phone_echo_cooldown_min'] ?? $base['meta_phone_echo_cooldown_min'] ) ) );

        $has_meta_input = array_key_exists( 'meta_phone_number_id', $input )
            || array_key_exists( 'meta_graph_version', $input )
            || array_key_exists( 'meta_access_token', $input )
            || array_key_exists( 'meta_app_secret', $input )
            || array_key_exists( 'meta_verify_token', $input )
            || ! empty( $input['clear_meta_access_token'] )
            || ! empty( $input['clear_meta_app_secret'] )
            || ! empty( $input['clear_meta_verify_token'] );

        $can_manage = ! function_exists( 'current_user_can' ) || current_user_can( 'manage_options' );
        if ( $has_meta_input && ! $can_manage ) {
            if ( function_exists( 'add_settings_error' ) ) {
                add_settings_error( self::OPTION, 'sa_meta_cap_denied', 'صلاحيات غير كافية لتعديل إعدادات Meta WhatsApp Cloud API.', 'error' );
            }
            $out['meta_phone_number_id'] = (string) ( $base['meta_phone_number_id'] ?? '' );
            $out['meta_graph_version']   = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
        } else {
            // 1) Meta Phone Number ID (keep existing DB value if wp-config.php constant locks UI or field absent)
            if ( ! self::has_wp_config_constant( 'SA_META_WA_PHONE_NUMBER_ID' ) && array_key_exists( 'meta_phone_number_id', $input ) ) {
                $raw_pid = trim( sanitize_text_field( (string) $input['meta_phone_number_id'] ) );
                if ( '' === $raw_pid ) {
                    $out['meta_phone_number_id'] = '';
                } elseif ( preg_match( '/^[0-9]{5,32}$/', $raw_pid ) ) {
                    $out['meta_phone_number_id'] = $raw_pid;
                } else {
                    if ( function_exists( 'add_settings_error' ) ) {
                        add_settings_error( self::OPTION, 'invalid_meta_phone_id', 'رقم تعريف الهاتف (Phone Number ID) غير صالح؛ يجب أن يتكون من 5 إلى 32 رقماً إنجليزياً فقط.', 'error' );
                    }
                    $out['meta_phone_number_id'] = (string) ( $base['meta_phone_number_id'] ?? '' );
                }
            } else {
                $out['meta_phone_number_id'] = (string) ( $base['meta_phone_number_id'] ?? '' );
            }

            // 2) Meta Graph API Version (e.g., v23.0)
            if ( ! self::has_wp_config_constant( 'SA_META_WA_GRAPH_VERSION' ) && array_key_exists( 'meta_graph_version', $input ) ) {
                $raw_ver = trim( sanitize_text_field( (string) $input['meta_graph_version'] ) );
                if ( '' === $raw_ver ) {
                    $out['meta_graph_version'] = self::DEFAULT_META_GRAPH_VERSION;
                } elseif ( preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/', $raw_ver ) ) {
                    $out['meta_graph_version'] = $raw_ver;
                } else {
                    if ( function_exists( 'add_settings_error' ) ) {
                        add_settings_error( self::OPTION, 'invalid_meta_graph_version', 'إصدار Graph API غير صالح. استخدم الصيغة القياسية مثل v23.0.', 'error' );
                    }
                    $out['meta_graph_version'] = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
                }
            } else {
                $out['meta_graph_version'] = (string) ( $base['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION );
            }

            // 3) Encrypted Meta Secrets (stored separately in SECRETS_OPTION with autoload=false; never in sa_whatsapp_config)
            if ( $has_meta_input ) {
                $secrets        = self::get_stored_meta_secrets();
                $secrets_dirty  = false;
                $secret_specs   = [
                    'access_token' => [
                        'input'     => 'meta_access_token',
                        'clear'     => 'clear_meta_access_token',
                        'const'     => 'SA_META_WA_ACCESS_TOKEN',
                        'label'     => 'Access Token',
                        'min_len'   => 10,
                    ],
                    'app_secret' => [
                        'input'     => 'meta_app_secret',
                        'clear'     => 'clear_meta_app_secret',
                        'const'     => 'SA_META_WA_APP_SECRET',
                        'label'     => 'App Secret',
                        'min_len'   => 8,
                    ],
                    'verify_token' => [
                        'input'     => 'meta_verify_token',
                        'clear'     => 'clear_meta_verify_token',
                        'const'     => 'SA_META_WA_VERIFY_TOKEN',
                        'label'     => 'Verify Token',
                        'min_len'   => 4,
                    ],
                ];

                foreach ( $secret_specs as $s_key => $spec ) {
                    if ( ! empty( $input[ $spec['clear'] ] ) ) {
                        if ( isset( $secrets[ $s_key ] ) ) {
                            unset( $secrets[ $s_key ] );
                            $secrets_dirty = true;
                        }
                        continue;
                    }
                    $field_is_editable = ( 'verify_token' === $s_key ) || ! self::has_wp_config_constant( $spec['const'] );
                    if ( $field_is_editable && array_key_exists( $spec['input'], $input ) ) {
                        $raw_val    = function_exists( 'wp_unslash' ) ? wp_unslash( (string) $input[ $spec['input'] ] ) : (string) $input[ $spec['input'] ];
                        $raw_secret = trim( (string) preg_replace( '/[\r\n\t\x00-\x1F\x7F]/', '', $raw_val ) );
                        if ( '' === $raw_secret ) {
                            // Leave blank to preserve existing encrypted secret.
                            continue;
                        }
                        if ( strlen( $raw_secret ) < $spec['min_len'] || strlen( $raw_secret ) > 2048 ) {
                            if ( function_exists( 'add_settings_error' ) ) {
                                add_settings_error( self::OPTION, 'invalid_' . $s_key, sprintf( 'قيمة %s غير صالحة (الطول المطلوب %d إلى 2048 حرفاً).', $spec['label'], $spec['min_len'] ), 'error' );
                            }
                            continue;
                        }
                        $encrypted = self::encrypt_meta_secret( $raw_secret, $s_key );
                        if ( is_wp_error( $encrypted ) ) {
                            if ( function_exists( 'add_settings_error' ) ) {
                                add_settings_error( self::OPTION, 'encrypt_failed_' . $s_key, $encrypted->get_error_message(), 'error' );
                            }
                            continue;
                        }
                        $secrets[ $s_key ] = $encrypted;
                        $secrets_dirty     = true;
                    }
                }

                if ( $secrets_dirty ) {
                    self::save_stored_meta_secrets( $secrets );
                }
            }
        }

        $out['bot_name']             = sanitize_text_field( $input['bot_name'] ?? $base['bot_name'] );
        $out['memory_minutes']       = max( 0, min( 1440, absint( $input['memory_minutes'] ?? $base['memory_minutes'] ) ) );
        $has_wa_number               = $is_form_submit || array_key_exists( 'whatsapp_number', $input );
        $raw_wa_number               = $has_wa_number ? ( $input['whatsapp_number'] ?? '' ) : $base['whatsapp_number'];
        $out['whatsapp_number']      = preg_replace( '/[^0-9]/', '', sanitize_text_field( $raw_wa_number ) );
        $out['inbox_retention_days'] = max( 1, min( 90, absint( $input['inbox_retention_days'] ?? $base['inbox_retention_days'] ) ) );

        $link_req_raw                = array_key_exists( 'link_request_message', $input ) ? $input['link_request_message'] : $base['link_request_message'];
        $out['link_request_message'] = sanitize_textarea_field( $link_req_raw );
        if ( '' === $out['link_request_message'] ) {
            $out['link_request_message'] = $defaults['link_request_message'];
        }

        $magic_raw             = array_key_exists( 'magic_link_msg', $input ) ? $input['magic_link_msg'] : $base['magic_link_msg'];
        $out['magic_link_msg'] = sanitize_textarea_field( $magic_raw );
        if ( '' === $out['magic_link_msg'] ) {
            $out['magic_link_msg'] = $defaults['magic_link_msg'];
        }

        if ( $has_wa_number ) {
            if ( '' !== $out['whatsapp_number'] ) {
                update_option( 'sa_whatsapp_business_number', $out['whatsapp_number'], false );
            } else {
                delete_option( 'sa_whatsapp_business_number' );
            }
        }

        $out['max_history'] = max( 1, min( 20, absint( $input['max_history'] ?? $base['max_history'] ) ) );
        $valid_modes        = [ 'text_only', 'single_link', 'multi_link' ];
        $candidate_mode     = $input['reply_mode'] ?? $base['reply_mode'];
        $out['reply_mode']  = in_array( $candidate_mode, $valid_modes, true ) ? $candidate_mode : 'single_link';

        // No editable WhatsApp reply templates: AutoMate AI composes customer-facing messages.
        $out['reply_templates'] = self::defaults()['reply_templates'];

        $base_skills   = wp_parse_args( is_array( $old['skills'] ?? null ) ? $old['skills'] : [], $defaults['skills'] );
        $input_skills  = isset( $input['skills'] ) && is_array( $input['skills'] ) ? $input['skills'] : null;
        $out['skills'] = [];
        foreach ( array_keys( $defaults['skills'] ) as $sk ) {
            if ( $is_form_submit ) {
                $out['skills'][ $sk ] = ( null !== $input_skills && ! empty( $input_skills[ $sk ] ) ) ? 1 : 0;
            } elseif ( null !== $input_skills && array_key_exists( $sk, $input_skills ) ) {
                $out['skills'][ $sk ] = ! empty( $input_skills[ $sk ] ) ? 1 : 0;
            } else {
                $out['skills'][ $sk ] = ! empty( $base_skills[ $sk ] ) ? 1 : 0;
            }
        }

        if ( ! empty( $input['generate_new_key'] ) ) {
            $new_key = 'SA_WA_' . wp_generate_password( 56, false, false );
            $secret  = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt( 'auth' );
            update_option( 'sa_whatsapp_api_key_hash', hash_hmac( 'sha256', $new_key, $secret ), false );
            update_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal', $new_key );
        }

        // Explicitly guarantee no secret fields ever enter sa_whatsapp_config.
        unset(
            $out['meta_access_token'],
            $out['meta_app_secret'],
            $out['meta_verify_token'],
            $out['clear_meta_access_token'],
            $out['clear_meta_app_secret'],
            $out['clear_meta_verify_token']
        );

        if ( class_exists( 'SA_Settings' ) ) {
            $out = SA_Settings::ensure_db_storable( $out );
            SA_Settings::record_pending_write( self::OPTION, $out );
        }

        return $out;
    }

    /**
     * Read-only Meta Graph API connectivity test (GET /{phone_number_id}); never sends any customer message.
     *
     * @return array{ok:bool,http_status:int,message:string,sources:array}
     */
    public static function test_meta_connection() {
        $pid = self::resolve_meta_credential( 'phone_number_id' );
        $tok = self::resolve_meta_credential( 'access_token' );
        $sec = self::resolve_meta_credential( 'app_secret' );
        $ver = self::resolve_meta_credential( 'graph_version' );
        $vt  = self::resolve_meta_credential( 'verify_token' );

        $sources = [
            'phone_number_id' => $pid['source_label'],
            'access_token'    => $tok['source_label'],
            'app_secret'      => $sec['source_label'],
            'graph_version'   => $ver['source_label'],
            'verify_token'    => $vt['source_label'],
        ];

        if ( ! empty( $tok['decrypt_error'] ) ) {
            return [
                'ok'          => false,
                'http_status' => 500,
                'message'     => 'تعذر فك تشفير Access Token المحفوظ في قاعدة البيانات (ربما تغيرت مفاتيح WordPress). يرجى إعادة إدخاله.',
                'sources'     => $sources,
            ];
        }
        if ( '' === $pid['value'] ) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'message'     => 'رقم تعريف الهاتف (Phone Number ID) غير مضبوط.',
                'sources'     => $sources,
            ];
        }
        if ( '' === $tok['value'] ) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'message'     => 'Access Token غير مضبوط.',
                'sources'     => $sources,
            ];
        }
        $graph_version = preg_match( '/^v[0-9]+\.[0-9]+$/', $ver['value'] ) ? $ver['value'] : self::DEFAULT_META_GRAPH_VERSION;

        if ( ! function_exists( 'wp_remote_get' ) ) {
            return [
                'ok'          => false,
                'http_status' => 500,
                'message'     => 'دالة الاتصال HTTP غير متوفرة.',
                'sources'     => $sources,
            ];
        }

        $url = 'https://graph.facebook.com/' . $graph_version . '/' . rawurlencode( $pid['value'] ) . '?fields=id,display_phone_number,verified_name,quality_rating';
        $response = wp_remote_get( $url, [
            'timeout' => 12,
            'headers' => [
                'Authorization' => 'Bearer ' . $tok['value'],
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            return [
                'ok'          => false,
                'http_status' => 502,
                'message'     => 'خطأ شبكة: ' . self::redact_secrets( $response->get_error_message() ),
                'sources'     => $sources,
            ];
        }

        $status  = (int) wp_remote_retrieve_response_code( $response );
        $body    = (string) wp_remote_retrieve_body( $response );
        $decoded = json_decode( $body, true );

        if ( $status >= 200 && $status < 300 && is_array( $decoded ) && ! empty( $decoded['id'] ) ) {
            $verified_name = sanitize_text_field( (string) ( $decoded['verified_name'] ?? '' ) );
            $quality       = sanitize_text_field( (string) ( $decoded['quality_rating'] ?? '' ) );
            $sec_note      = $sec['configured']
                ? "App Secret: {$sec['source_label']}"
                : 'تنبيه: App Secret غير مضبوط بعد (مطلوب للتحقق من توقيع Webhook الوارد)';

            $parts = [ "متصل بنجاح (HTTP {$status}، {$graph_version})" ];
            if ( '' !== $verified_name ) {
                $parts[] = "الاسم الموثق: {$verified_name}";
            }
            if ( '' !== $quality ) {
                $parts[] = "الجودة: {$quality}";
            }
            $parts[] = "مصدر Token: {$tok['source_label']}";
            $parts[] = $sec_note;

            return [
                'ok'          => true,
                'http_status' => $status,
                'message'     => implode( ' | ', $parts ),
                'sources'     => $sources,
            ];
        }

        $g_code = $decoded['error']['code'] ?? $status;
        $g_msg  = $decoded['error']['message'] ?? 'فشل التحقق من Meta Graph API.';
        return [
            'ok'          => false,
            'http_status' => $status ?: 502,
            'message'     => self::redact_secrets( trim( "HTTP {$status} (رمز {$g_code}): {$g_msg}" ) ),
            'sources'     => $sources,
        ];
    }

    /**
     * AJAX handler for «اختبار اتصال Meta» button (read-only Graph GET, never sends messages or exposes secrets).
     */
    public static function ajax_test_meta_connection() {
        check_ajax_referer( 'sa_test_meta_connection', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'صلاحيات غير كافية.' ], 403 );
        }
        $res = self::test_meta_connection();
        if ( ! empty( $res['ok'] ) ) {
            wp_send_json_success( [
                'message' => $res['message'],
                'sources' => $res['sources'],
            ] );
        }
        wp_send_json_error( [
            'message' => $res['message'],
            'sources' => $res['sources'],
        ], 400 );
    }

    /**
     * Safely update whitelisted Meta delivery controls directly without triggering full form sanitize() side effects or double sanitization.
     */
    public static function update_meta_controls( array $patch ) {
        $old = get_option( self::OPTION, [] );
        if ( ! is_array( $old ) ) {
            $old = [];
        }
        $merged = wp_parse_args( $old, self::defaults() );

        if ( array_key_exists( 'meta_delivery_mode', $patch ) ) {
            $mode = sanitize_key( (string) $patch['meta_delivery_mode'] );
            if ( in_array( $mode, [ 'auto_api', 'draft_only', 'schedule_hybrid' ], true ) ) {
                $merged['meta_delivery_mode'] = $mode;
            }
        }
        if ( array_key_exists( 'meta_webhook_enabled', $patch ) ) {
            $merged['meta_webhook_enabled'] = ! empty( $patch['meta_webhook_enabled'] ) ? 1 : 0;
        }

        if ( class_exists( 'SA_Settings' ) ) {
            $merged = SA_Settings::ensure_db_storable( $merged );
        }

        $filter_tag = 'sanitize_option_' . self::OPTION;
        $had_filter = function_exists( 'has_filter' ) ? has_filter( $filter_tag, [ __CLASS__, 'sanitize' ] ) : false;
        if ( false !== $had_filter && function_exists( 'remove_filter' ) ) {
            remove_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }
        $saved = update_option( self::OPTION, $merged, false );
        if ( false !== $had_filter && function_exists( 'add_filter' ) ) {
            add_filter( $filter_tag, [ __CLASS__, 'sanitize' ], is_int( $had_filter ) ? $had_filter : 10 );
        }

        return $saved;
    }

    /**
     * Resolve effective outbound delivery mode ('auto_api' vs 'draft_only') honoring scheduled day/night hybrid windows.
     */
    public static function resolve_effective_delivery_mode( $config = null, $now_ts = null ) {
        $cfg  = is_array( $config ) ? $config : self::get_config();
        $mode = sanitize_key( (string) ( $cfg['meta_delivery_mode'] ?? 'auto_api' ) );
        if ( 'draft_only' === $mode ) {
            return 'draft_only';
        }
        if ( 'schedule_hybrid' !== $mode ) {
            return 'auto_api';
        }

        $start = (string) ( $cfg['hybrid_day_start'] ?? '09:00' );
        $end   = (string) ( $cfg['hybrid_day_end'] ?? '21:00' );
        $ts    = null !== $now_ts ? (int) $now_ts : time();

        if ( function_exists( 'wp_timezone' ) ) {
            $dt = new DateTimeImmutable( '@' . $ts );
            $hm = $dt->setTimezone( wp_timezone() )->format( 'H:i' );
        } else {
            $hm = gmdate( 'H:i', $ts );
        }

        $in_day_window = ( $start <= $end )
            ? ( $hm >= $start && $hm < $end )
            : ( $hm >= $start || $hm < $end );

        return $in_day_window ? 'draft_only' : 'auto_api';
    }

    private static function handle_automate_admin_actions() {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
            return null;
        }
        if ( empty( $_POST['sa_automate_action'] ) ) {
            return null;
        }
        check_admin_referer( 'sa_automate_admin_action', 'sa_automate_nonce' );
        if ( ! class_exists( 'SA_AutoMate_Integration' ) ) {
            return [ 'ok' => false, 'message' => 'وحدة تكامل AutoMate AI غير محملة.' ];
        }

        $action = sanitize_key( (string) wp_unslash( $_POST['sa_automate_action'] ) );
        if ( 'upsert_rule' === $action ) {
            $keyword    = isset( $_POST['rule_keyword'] ) ? (string) wp_unslash( $_POST['rule_keyword'] ) : '';
            $reply_text = isset( $_POST['rule_reply_text'] ) ? (string) wp_unslash( $_POST['rule_reply_text'] ) : '';
            $match_type = isset( $_POST['rule_match_type'] ) ? (string) wp_unslash( $_POST['rule_match_type'] ) : 'CONTAINS';
            $priority   = isset( $_POST['rule_priority'] ) ? intval( wp_unslash( $_POST['rule_priority'] ) ) : 0;
            $is_enabled = ! empty( $_POST['rule_is_enabled'] );
            return SA_AutoMate_Integration::admin_upsert_rule( [
                'keyword'    => $keyword,
                'reply_text' => $reply_text,
                'match_type' => $match_type,
                'priority'   => $priority,
                'is_enabled' => $is_enabled,
                'reply_type' => 'TEXT',
            ] );
        }
        if ( 'toggle_rule' === $action ) {
            $rule_id = isset( $_POST['rule_id'] ) ? (string) wp_unslash( $_POST['rule_id'] ) : '';
            $enabled = ! empty( $_POST['target_enabled'] );
            return SA_AutoMate_Integration::admin_toggle_rule( $rule_id, $enabled );
        }
        if ( 'delete_rule' === $action ) {
            $rule_id = isset( $_POST['rule_id'] ) ? (string) wp_unslash( $_POST['rule_id'] ) : '';
            return SA_AutoMate_Integration::admin_delete_rule( $rule_id );
        }
        if ( 'reset_telemetry' === $action ) {
            return SA_AutoMate_Integration::admin_reset_telemetry();
        }
        return [ 'ok' => false, 'message' => 'إجراء غير معروف.' ];
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $active_tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'settings';
        if ( ! in_array( $active_tab, [ 'settings', 'outbox_agent', 'automate_dashboard' ], true ) ) {
            $active_tab = 'settings';
        }
        $automate_notice = self::handle_automate_admin_actions();
        if ( null !== $automate_notice ) {
            $active_tab = 'automate_dashboard';
        }
        $outbox_notice = ( 'outbox_agent' === $active_tab && class_exists( 'SA_WhatsApp_Outbox_Admin' ) )
            ? SA_WhatsApp_Outbox_Admin::consume_notice()
            : null;

        $c = self::get_config();
        $has_key = (string) get_option( 'sa_whatsapp_api_key_hash', '' ) !== '';

        $new_key_msg = get_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal', true );
        if ( $new_key_msg ) delete_user_meta( get_current_user_id(), 'sa_wa_new_key_reveal' );
        ?>
        <div class="wrap" dir="rtl">
            <h1>📱 إعدادات الربط مع الواتساب والوكيل الذكي</h1>
            <h2 class="nav-tab-wrapper" style="margin-bottom:16px;">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=settings' ) ); ?>" class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>">إعدادات الربط العامة</a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' ) ); ?>" class="nav-tab <?php echo 'outbox_agent' === $active_tab ? 'nav-tab-active' : ''; ?>">📬 مركز الردود والوكيل (Outbox & Agent)</a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=automate_dashboard' ) ); ?>" class="nav-tab <?php echo 'automate_dashboard' === $active_tab ? 'nav-tab-active' : ''; ?>">📊 لوحة AutoMate AI (القواعد والجودة)</a>
            </h2>

            <?php if ( 'outbox_agent' === $active_tab ) : ?>
                <?php
                if ( class_exists( 'SA_WhatsApp_Outbox_Admin' ) ) {
                    SA_WhatsApp_Outbox_Admin::render_tab( $outbox_notice );
                } else {
                    echo '<div class="notice notice-error"><p>تعذر تحميل وحدة Outbox & Agent.</p></div>';
                }
                ?>
            <?php elseif ( 'automate_dashboard' === $active_tab ) : ?>
                <?php self::render_automate_dashboard( $automate_notice ); ?>
            <?php else : ?>
            <?php
            if ( class_exists( 'SA_Settings' ) ) {
                SA_Settings::render_save_notices( '✅ تم حفظ إعدادات الواتساب والتحقق من تخزينها بنجاح.' );
            } elseif ( function_exists( 'settings_errors' ) ) {
                settings_errors();
            }
            ?>
            <?php if ( $new_key_msg ) : ?>
                <div class="notice notice-success is-dismissible" style="border-right-color:#00a32a">
                    <p><strong>تم توليد المفتاح الجديد بنجاح!</strong> انسخه الآن (لن يظهر مرة أخرى):</p>
                    <code style="font-size:16px; padding:8px; display:block; background:#f0f0f1; user-select:all;"><?php echo esc_html( $new_key_msg ); ?></code>
                </div>
            <?php endif; ?>

            <div class="notice notice-info inline"><p><strong>نقطة الربط:</strong> هذا المسار يستقبل طلبات الرد من وسيط واتساب خارجي، ولا ينشئ اتصالاً تلقائياً بحساب WhatsApp Business.</p><p>عنوان API: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/reply' ) ); ?></code></p><p>أرسل المفتاح في ترويسة <code>X-SA-API-Key</code>، ومُعرّف الرسالة لمنع التكرار عبر <code>message_id</code> أو ترويسة <code>X-Message-ID</code> / <code>Idempotency-Key</code>، والبيانات بصيغة JSON: <code>{"provider":"automate_ai","message_id":"msg_123","sender":"رقم المرسل","phone":"967777123456","message":"نص الرسالة"}</code>.</p></div>
            <form method="post" action="options.php">
                <?php settings_fields( 'sa_whatsapp_group' ); ?>
                <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_sa_form_submit]" value="1">
                
                <h2 class="title">1. إعدادات عامة</h2>
                <table class="form-table">
                    <tr><th>تفعيل الواتساب</th><td><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked($c['enabled'], 1); ?>></td></tr>
                    <tr><th>اسم البوت</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[bot_name]" value="<?php echo esc_attr($c['bot_name']); ?>"></td></tr>
                    <tr><th>رقم الواتساب لاستقبال الرسائل</th><td>
                        <input type="tel" name="<?php echo esc_attr( self::OPTION ); ?>[whatsapp_number]" value="<?php echo esc_attr($c['whatsapp_number']); ?>" placeholder="967777123456" dir="ltr" style="width:250px">
                        <p class="description">الرقم بدون رموز (+ أو مسافات). مثال: 967777123456</p>
                    </td></tr>
                    <tr><th>طريقة إرسال الروابط</th><td>
                        <select name="<?php echo esc_attr( self::OPTION ); ?>[reply_mode]">
                            <option value="text_only" <?php selected($c['reply_mode'], 'text_only'); ?>>نص فقط</option>
                            <option value="single_link" <?php selected($c['reply_mode'], 'single_link'); ?>>رابط واحد فقط (الأفضل للصورة)</option>
                            <option value="multi_link" <?php selected($c['reply_mode'], 'multi_link'); ?>>روابط متعددة</option>
                        </select>
                    </td></tr>
                    <tr><th>التحقق الصارم من ملكية الرقم</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[strict_sender_phone]" value="1" <?php checked($c['strict_sender_phone'] ?? 0, 1); ?>> منع طلبات التسجيل أو رابط الدخول إذا لم ترسل البوابة رقم المرسل الموثق</label>
                        <p class="description">عند عدم التفعيل، يُسمح بوسيط الإشعارات النصي مع التحقق الإلزامي عند وجود رقم، وحظر المجموعات والحسابات الإدارية دائماً.</p>
                    </td></tr>
                    <tr><th>مدة الاحتفاظ بسجل منع التكرار (أيام)</th><td>
                        <input type="number" min="1" max="90" name="<?php echo esc_attr( self::OPTION ); ?>[inbox_retention_days]" value="<?php echo esc_attr($c['inbox_retention_days'] ?? 14); ?>" style="width:90px"> يوم
                    </td></tr>
                </table>

                <h2 class="title">2. المهارات المسموحة</h2>
                <table class="form-table">
                    <tr><th>الردود</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][greeting]" value="1" <?php checked($c['skills']['greeting'], 1); ?>> التحية</label><br>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][product_search]" value="1" <?php checked($c['skills']['product_search'], 1); ?>> البحث عن منتجات</label><br>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[skills][offers]" value="1" <?php checked($c['skills']['offers'], 1); ?>> العروض</label>
                    </td></tr>
                </table>

                <h2 class="title">3. التعاون الذكي مع AutoMate AI</h2>
                <p class="description">في وضع التعاون، التطبيق هو المسؤول عن فهم المحادثة وصياغة الرد وإرساله. الإضافة توفر بيانات WooCommerce وخلاصة الذاكرة الدائمة فقط، ولا تحفظ سجل المحادثة الحي.</p>
                <table class="form-table">
                    <tr><th>تفعيل واجهات التعاون</th><td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[integration_enabled]" value="1" <?php checked($c['integration_enabled'] ?? 1, 1); ?>> السماح لتطبيق AutoMate AI باستخدام واجهات التعاون</label></td></tr>
                    <tr><th>مزامنة خلاصة ذاكرة العميل</th><td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[memory_sync_enabled]" value="1" <?php checked($c['memory_sync_enabled'] ?? 1, 1); ?>> حفظ التفضيلات والحقائق المهمة فقط بعد موافقة العميل</label></td></tr>
                    <tr><th>معرفة المتجر والمنتجات</th><td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[knowledge_enabled]" value="1" <?php checked($c['knowledge_enabled'] ?? 1, 1); ?>> السماح باسترجاع بيانات المنتجات والأسعار والسياسات</label></td></tr>
                </table>
                <div class="notice notice-info inline"><p><strong>واجهات التعاون:</strong></p><p>المعرفة: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/knowledge' ) ); ?></code></p><p>الذاكرة: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/memory' ) ); ?></code></p><p>القدرات: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/capabilities' ) ); ?></code></p><p>القواعد المزامَنة: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/rules' ) ); ?></code></p><p>مؤشرات الجودة: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/whatsapp/assistant/quality-telemetry' ) ); ?></code></p></div>

                <h2 class="title">4. مفتاح الأمان (API Key)</h2>
                <table class="form-table">
                    <tr><th>حالة المفتاح</th><td>
                        <?php if ($has_key): ?><span style="color:green;font-weight:bold;">✅ المفتاح مُعد.</span><br><?php else: ?><span style="color:red;font-weight:bold;">❌ لا يوجد مفتاح.</span><br><?php endif; ?>
                        <label style="display:inline-block; margin-top:10px; padding:8px; border:1px solid #ccd0d4; border-radius:4px;">
                            <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[generate_new_key]" value="1"> توليد مفتاح جديد
                        </label>
                    </td></tr>
                </table>

                <?php
                $meta_status   = self::get_meta_credentials_status();
                $pid_stat      = $meta_status['phone_number_id'];
                $tok_stat      = $meta_status['access_token'];
                $sec_stat      = $meta_status['app_secret'];
                $ver_stat      = $meta_status['graph_version'];
                $vt_stat       = $meta_status['verify_token'];
                $crypto_ok     = self::is_aes_256_gcm_supported();

                $pid_is_const  = ( 'wp-config' === $pid_stat['source'] );
                $tok_is_const  = ( 'wp-config' === $tok_stat['source'] );
                $sec_is_const  = ( 'wp-config' === $sec_stat['source'] );
                $ver_is_const  = ( 'wp-config' === $ver_stat['source'] );
                $vt_is_const   = ( 'wp-config' === $vt_stat['source'] );

                $badge_html = function( array $st ) {
                    if ( ! empty( $st['decrypt_error'] ) ) {
                        return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#fcf0f1;color:#d63638;">⚠️ قاعدة البيانات (تعذر فك التشفير)</span>';
                    }
                    if ( 'wp-config' === $st['source'] ) {
                        return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#edfaef;color:#007017;">🔒 المصدر: wp-config.php</span>';
                    }
                    if ( 'wp-config-fallback' === $st['source'] ) {
                        return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#fcf0f1;color:#996800;">⚠️ مصدر مؤقت: wp-config.php — تعذر إتمام النقل</span>';
                    }
                    if ( 'database' === $st['source'] ) {
                        return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#f0f6fc;color:#135e96;">🗄️ المصدر: قاعدة البيانات</span>';
                    }
                    if ( 'default' === $st['source'] ) {
                        return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#f6f7f7;color:#50575e;">⚙️ المصدر: الافتراضي (' . esc_html( self::DEFAULT_META_GRAPH_VERSION ) . ')</span>';
                    }
                    return '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#fcf9e8;color:#996800;">❌ غير مضبوط</span>';
                };
                ?>
                <h2 class="title">5. إعدادات Meta WhatsApp Cloud API</h2>
                <p class="description">تُعطى الأولوية دائماً لثوابت <code>wp-config.php</code> عند تعريفها، وتُستخدم قاعدة البيانات كبديل عند غيابها مع تشفير <strong>Access Token</strong> و<strong>App Secret</strong> و<strong>Verify Token</strong> بخوارزمية <code>AES-256-GCM</code> (وتخزينها بـ <code>autoload = false</code>).</p>
                <?php if ( ! $crypto_ok ) : ?>
                    <div class="notice notice-warning inline"><p>⚠️ امتداد AES-256-GCM غير متاح في بيئة PHP الحالية؛ لن يتم حفظ الأسرار في قاعدة البيانات ويمكنك استخدام ثوابت <code>wp-config.php</code> بدلاً منها.</p></div>
                <?php endif; ?>
                <table class="form-table">
                    <tr>
                        <th><label for="sa_meta_phone_number_id">Phone Number ID</label></th>
                        <td>
                            <input id="sa_meta_phone_number_id" type="text" inputmode="numeric" pattern="[0-9]{5,32}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_phone_number_id]" value="<?php echo esc_attr( $pid_is_const ? '' : (string) ( $c['meta_phone_number_id'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( $pid_is_const ? 'مُعرَّف عبر wp-config.php' : 'مثال: 100200300400500' ); ?>" class="regular-text" dir="ltr" <?php disabled( $pid_is_const ); ?>>
                            <?php echo $badge_html( $pid_stat ); ?>
                            <p class="description">معرّف رقم الهاتف من لوحة Meta Developers &gt; WhatsApp &gt; API Setup. <?php if ( $pid_is_const ) : ?>تُطبّق قيمة <code>SA_META_WA_PHONE_NUMBER_ID</code> من <code>wp-config.php</code> تلقائياً.<?php endif; ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sa_meta_access_token">Access Token</label></th>
                        <td>
                            <input id="sa_meta_access_token" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_access_token]" value="" placeholder="<?php echo esc_attr( $tok_stat['db_saved'] ? 'محفوظ — اتركه فارغاً للإبقاء عليه' : 'أدخل System User Permanent Token...' ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password" <?php disabled( $tok_is_const ); ?>>
                            <?php echo $badge_html( $tok_stat ); ?>
                            <?php if ( ! $tok_is_const && $tok_stat['db_saved'] ) : ?>
                                <button type="button" class="button button-small sa-meta-change-secret" data-target="sa_meta_access_token">تغيير Access Token</button>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:8px;color:#d63638;font-size:12px;cursor:pointer;">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_access_token]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_access_token">
                                    حذف Access Token المحفوظ
                                </label>
                            <?php elseif ( $tok_is_const && $tok_stat['db_saved'] ) : ?>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:8px;color:#d63638;font-size:12px;cursor:pointer;">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_access_token]" value="1">
                                    حذف النسخة الاحتياطية في قاعدة البيانات
                                </label>
                            <?php endif; ?>
                            <p class="description">
                                <?php if ( $tok_is_const ) : ?>
                                    يُستخدم حالياً ثابت <code>SA_META_WA_ACCESS_TOKEN</code> من <code>wp-config.php</code>.
                                <?php elseif ( ! empty( $tok_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ تعذر فك تشفير القيمة المحفوظة (ربما تغيرت مفاتيح WordPress). أدخل Token جديداً أو احذفه.
                                <?php elseif ( $tok_stat['db_saved'] ) : ?>
                                    ✅ محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false) ولا يُرسل للمتصفح أبداً.
                                <?php else : ?>
                                    يُنصح باستخدام System User Permanent Token من Meta Business Manager.
                                <?php endif; ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sa_meta_app_secret">App Secret</label></th>
                        <td>
                            <input id="sa_meta_app_secret" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_app_secret]" value="" placeholder="<?php echo esc_attr( $sec_stat['db_saved'] ? 'محفوظ — اتركه فارغاً للإبقاء عليه' : 'أدخل App Secret من إعدادات تطبيق Meta...' ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password" <?php disabled( $sec_is_const ); ?>>
                            <?php echo $badge_html( $sec_stat ); ?>
                            <?php if ( ! $sec_is_const && $sec_stat['db_saved'] ) : ?>
                                <button type="button" class="button button-small sa-meta-change-secret" data-target="sa_meta_app_secret">تغيير App Secret</button>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:8px;color:#d63638;font-size:12px;cursor:pointer;">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_app_secret]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_app_secret">
                                    حذف App Secret المحفوظ
                                </label>
                            <?php elseif ( $sec_is_const && $sec_stat['db_saved'] ) : ?>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:8px;color:#d63638;font-size:12px;cursor:pointer;">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_app_secret]" value="1">
                                    حذف النسخة الاحتياطية في قاعدة البيانات
                                </label>
                            <?php endif; ?>
                            <p class="description">
                                <?php if ( $sec_is_const ) : ?>
                                    يُستخدم حالياً ثابت <code>SA_META_WA_APP_SECRET</code> من <code>wp-config.php</code> للتحقق من توقيع Webhook.
                                <?php elseif ( ! empty( $sec_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ تعذر فك تشفير App Secret المحفوظ. أدخل قيمة جديدة أو احذفه.
                                <?php elseif ( $sec_stat['db_saved'] ) : ?>
                                    ✅ محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false) ولا يُرسل للمتصفح أبداً.
                                <?php else : ?>
                                    مطلوب للتحقق من ترويسة <code>X-Hub-Signature-256</code> في إشعارات Webhook الواردة.
                                <?php endif; ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sa_meta_graph_version">Graph API Version</label></th>
                        <td>
                            <input id="sa_meta_graph_version" type="text" pattern="v[0-9]{1,2}\.[0-9]{1,2}" name="<?php echo esc_attr( self::OPTION ); ?>[meta_graph_version]" value="<?php echo esc_attr( $ver_is_const ? '' : (string) ( $c['meta_graph_version'] ?? self::DEFAULT_META_GRAPH_VERSION ) ); ?>" placeholder="<?php echo esc_attr( $ver_is_const ? 'مُعرَّف عبر wp-config.php' : self::DEFAULT_META_GRAPH_VERSION ); ?>" dir="ltr" style="width:130px" <?php disabled( $ver_is_const ); ?>>
                            <?php echo $badge_html( $ver_stat ); ?>
                            <p class="description">الصيغة القياسية مثل <code>v23.0</code>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sa_meta_verify_token">Verify Token (Webhook)</label></th>
                        <td>
                            <input id="sa_meta_verify_token" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_verify_token]" value="" placeholder="<?php echo esc_attr( $vt_stat['db_saved'] ? 'محفوظ — اتركه فارغاً للإبقاء عليه' : 'أدخل نفس Verify Token المسجل في Meta...' ); ?>" class="regular-text sa-meta-secret-input" dir="ltr" autocomplete="new-password">
                            <?php echo $badge_html( $vt_stat ); ?>
                            <button type="button" class="button button-small sa-meta-toggle-secret" data-target="sa_meta_verify_token">إظهار</button>
                            <button type="button" class="button button-small" id="sa-meta-generate-verify-token">توليد رمز قوي</button>
                            <button type="button" class="button button-small" id="sa-meta-copy-verify-token">نسخ الرمز المكتوب</button>
                            <?php if ( $vt_stat['db_saved'] ) : ?>
                                <button type="button" class="button button-small sa-meta-change-secret" data-target="sa_meta_verify_token">تغيير Verify Token</button>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:8px;color:#d63638;font-size:12px;cursor:pointer;">
                                    <input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_meta_verify_token]" value="1" class="sa-meta-clear-secret" data-target="sa_meta_verify_token">
                                    حذف Verify Token المحفوظ
                                </label>
                            <?php endif; ?>
                            <p class="description">
                                <?php if ( 'wp-config-fallback' === $vt_stat['source'] ) : ?>
                                    ⚠️ الرمز الحالي يعمل مؤقتاً من <code>wp-config.php</code> لأن نقله المشفّر لم يكتمل. أدخل الرمز الحالي هنا واحفظه لإتمام النقل.
                                <?php elseif ( ! empty( $vt_stat['decrypt_error'] ) ) : ?>
                                    ⚠️ تعذر فك تشفير Verify Token المحفوظ. أدخل القيمة من جديد أو احذفه.
                                <?php elseif ( $vt_stat['db_saved'] ) : ?>
                                    ✅ محفوظ ومشفّر في قاعدة البيانات (AES-256-GCM، autoload=false). لا يُرسل الرمز المحفوظ إلى المتصفح؛ اترك الحقل فارغاً للإبقاء عليه.
                                <?php else : ?>
                                    أدخل رمز التحقق الذي ستستخدمه في Meta Developers &gt; WhatsApp &gt; Configuration، أو ولّد رمزاً قوياً من الزر أعلاه.
                                <?php endif; ?>
                                <br>رابط Webhook: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/meta-whatsapp/webhook' ) ); ?></code>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>اختبار الاتصال</th>
                        <td>
                            <button type="button" id="sa_test_meta_btn" class="button button-secondary">اختبار اتصال Meta</button>
                            <span id="sa_test_meta_result" style="margin-right:10px;font-weight:bold;"></span>
                            <p class="description">يجري فحص قراءة فقط (<code>GET</code>) لبيانات الرقم على Meta Graph API باستخدام الإعدادات النشطة حالياً دون إرسال أي رسالة واتساب.</p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">6. بوابة Meta WhatsApp Cloud API والتسليم الهجين</h2>
                <p class="description">تحكم من الإضافة مباشرة في تشغيل البوابة المباشرة، وإرسال بطاقات المنتجات بالصور والأزرار، والتبديل بين الإرسال التلقائي عبر API والمسودة المجانية للرد من الهاتف.</p>
                <table class="form-table">
                    <tr><th>تفعيل بوابة Meta Cloud API المباشرة</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[meta_webhook_enabled]" value="1" <?php checked($c['meta_webhook_enabled'] ?? 1, 1); ?>> السماح بالرد عبر نقطة Webhook المباشرة (مستقل عن AutoMate)</label>
                    </td></tr>
                    <tr><th>وضع التسليم والرد</th><td>
                        <select name="<?php echo esc_attr( self::OPTION ); ?>[meta_delivery_mode]">
                            <option value="auto_api" <?php selected($c['meta_delivery_mode'] ?? 'auto_api', 'auto_api'); ?>>آلي فوري عبر API (مدفوع/فوري 24 ساعة مع بطاقات وصور وأزرار)</option>
                            <option value="draft_only" <?php selected($c['meta_delivery_mode'] ?? 'auto_api', 'draft_only'); ?>>مسودة مجانية فقط (تُجهز في Outbox للنسخ والرد من هاتفك)</option>
                            <option value="schedule_hybrid" <?php selected($c['meta_delivery_mode'] ?? 'auto_api', 'schedule_hybrid'); ?>>هجين مجدول (مسودة مجانية نهاراً + إرسال آلي ليلاً وخارج الدوام)</option>
                        </select>
                        <p class="description">في الوضع الهجين أو المسودة، يلتقط النظام صدى ردك من الهاتف (<code>smb_message_echoes</code>) ليغلق المسودة تلقائياً.</p>
                    </td></tr>
                    <tr><th>ساعات الدوام للوضع الهجين</th><td>
                        من <input type="time" name="<?php echo esc_attr( self::OPTION ); ?>[hybrid_day_start]" value="<?php echo esc_attr($c['hybrid_day_start'] ?? '09:00'); ?>">
                        إلى <input type="time" name="<?php echo esc_attr( self::OPTION ); ?>[hybrid_day_end]" value="<?php echo esc_attr($c['hybrid_day_end'] ?? '21:00'); ?>">
                        <p class="description">بتوقيت الموقع المحدد في إعدادات ووردبريس: داخل هذه الساعات تُحفظ الردود كمسودة مجانية، وخارجها تُرسل آلياً عبر API.</p>
                    </td></tr>
                    <tr><th>إرسال بطاقات المنتجات بالصور والأزرار</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[meta_send_product_cards]" value="1" <?php checked($c['meta_send_product_cards'] ?? 1, 1); ?>> إرسال بطاقة صورة + سعر + زر عرض المنتج عبر Cloud API عند توفر منتجات</label>
                    </td></tr>
                    <tr><th>مهلة التوقف بعد ردك من الهاتف (دقائق)</th><td>
                        <input type="number" min="1" max="120" name="<?php echo esc_attr( self::OPTION ); ?>[meta_phone_echo_cooldown_min]" value="<?php echo esc_attr($c['meta_phone_echo_cooldown_min'] ?? 15); ?>" style="width:90px"> دقيقة
                        <p class="description">عندما ترد على العميل من تطبيق واتساب للأعمال على هاتفك، تتحول ردود الوكيل لنفس العميل إلى مسودة لمدة هذه الدقائق كي لا يقاطعك.</p>
                    </td></tr>
                    <tr><th>تفعيل نواة الوكيل الهجين (Agent Core)</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[agent_core_enabled]" value="1" <?php checked($c['agent_core_enabled'] ?? 1, 1); ?>> استخدام Core_Gemini لتوجيه النوايا المعقدة ومقارنة المنتجات مع المسار الاحتياطي المحلي</label>
                    </td></tr>
                </table>

                <?php submit_button( 'حفظ الإعدادات' ); ?>
            </form>
            <script>
            (function(){
                'use strict';
                var metaBtn = document.getElementById('sa_test_meta_btn');
                var metaRes = document.getElementById('sa_test_meta_result');
                var metaNonce = <?php echo wp_json_encode( wp_create_nonce( 'sa_test_meta_connection' ) ); ?>;
                if (metaBtn && metaRes) {
                    metaBtn.addEventListener('click', async function(){
                        metaRes.textContent = '⏳ جارٍ اختبار الاتصال بـ Meta Graph API...';
                        metaRes.style.color = '#646970';
                        metaBtn.disabled = true;
                        try {
                            var res = await fetch(ajaxurl, {
                                method: 'POST',
                                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                                body: new URLSearchParams({ action: 'sa_test_meta_connection', nonce: metaNonce })
                            });
                            var data = await res.json();
                            if (data && data.success) {
                                metaRes.textContent = '✅ ' + (data.data && data.data.message ? data.data.message : 'تم الاتصال بنجاح');
                                metaRes.style.color = '#00a32a';
                            } else {
                                metaRes.textContent = '❌ ' + (data && data.data && data.data.message ? data.data.message : 'فشل الاتصال');
                                metaRes.style.color = '#d63638';
                            }
                        } catch (e) {
                            metaRes.textContent = '❌ ' + e.message;
                            metaRes.style.color = '#d63638';
                        } finally {
                            metaBtn.disabled = false;
                        }
                    });
                }
                document.querySelectorAll('.sa-meta-toggle-secret').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        var target = document.getElementById(btn.getAttribute('data-target'));
                        if (!target) return;
                        var reveal = target.type === 'password';
                        target.type = reveal ? 'text' : 'password';
                        btn.textContent = reveal ? 'إخفاء' : 'إظهار';
                    });
                });
                var verifyInput = document.getElementById('sa_meta_verify_token');
                var generateVerify = document.getElementById('sa-meta-generate-verify-token');
                var copyVerify = document.getElementById('sa-meta-copy-verify-token');
                if (generateVerify && verifyInput) {
                    generateVerify.addEventListener('click', function(){
                        if (!window.crypto || !window.crypto.getRandomValues) {
                            window.alert('المتصفح لا يدعم التوليد العشوائي الآمن.');
                            return;
                        }
                        var bytes = new Uint8Array(32);
                        window.crypto.getRandomValues(bytes);
                        var token = Array.prototype.map.call(bytes, function(b){ return b.toString(16).padStart(2, '0'); }).join('');
                        verifyInput.value = token;
                        verifyInput.type = 'text';
                        verifyInput.focus();
                    });
                }
                if (copyVerify && verifyInput) {
                    copyVerify.addEventListener('click', async function(){
                        if (!verifyInput.value) {
                            window.alert('أدخل أو ولّد الرمز أولاً. الرمز المحفوظ لا يُعرض تلقائياً.');
                            return;
                        }
                        try {
                            await navigator.clipboard.writeText(verifyInput.value);
                            copyVerify.textContent = 'تم النسخ';
                        } catch (e) {
                            verifyInput.select();
                            document.execCommand('copy');
                            copyVerify.textContent = 'تم النسخ';
                        }
                    });
                }
                document.querySelectorAll('.sa-meta-change-secret').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        var targetId = btn.getAttribute('data-target');
                        var inp = targetId ? document.getElementById(targetId) : null;
                        if (!inp) return;
                        var clr = document.querySelector('.sa-meta-clear-secret[data-target="' + targetId + '"]');
                        if (clr) clr.checked = false;
                        inp.placeholder = 'أدخل القيمة الجديدة ثم اضغط حفظ الإعدادات...';
                        inp.focus();
                    });
                });
                document.querySelectorAll('.sa-meta-clear-secret').forEach(function(chk){
                    chk.addEventListener('change', function(){
                        var targetId = chk.getAttribute('data-target');
                        var inp = targetId ? document.getElementById(targetId) : null;
                        if (inp && chk.checked) {
                            inp.value = '';
                        }
                    });
                });
            })();
            </script>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_automate_dashboard( $notice = null ) {
        if ( ! class_exists( 'SA_AutoMate_Integration' ) ) {
            echo '<div class="notice notice-error"><p>تعذر تحميل بيانات تكامل AutoMate AI.</p></div>';
            return;
        }
        $telemetry   = SA_AutoMate_Integration::get_telemetry_state_for_admin();
        $rules_state = SA_AutoMate_Integration::get_rules_state_for_admin();
        $rules       = $rules_state['rules'];
        $form_action = admin_url( 'admin.php?page=sa-whatsapp&tab=automate_dashboard' );
        $updated_ts  = (int) ( $telemetry['updated_at'] ?? 0 );
        $updated_str = $updated_ts > 0 ? date_i18n( 'Y-m-d H:i', (int) floor( $updated_ts / 1000 ) ) : 'لم تتم المزامنة بعد';
        ?>
        <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
            <div class="notice <?php echo ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                <p><?php echo esc_html( (string) $notice['message'] ); ?></p>
            </div>
        <?php endif; ?>

        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:16px; margin-bottom:20px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <h2 style="margin:0;">🛡️ مؤشرات الجودة ومنع التكرار المرسلة من AutoMate AI</h2>
                <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                    <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                    <input type="hidden" name="sa_automate_action" value="reset_telemetry">
                    <button type="submit" class="button" onclick="return confirm('هل تريد تصفير عدادات الجودة؟');">إعادة ضبط المؤشرات</button>
                </form>
            </div>
            <p class="description">آخر تحديث: <strong><?php echo esc_html( $updated_str ); ?></strong>
                <?php if ( ! empty( $telemetry['app_version'] ) ) : ?>
                    | إصدار التطبيق: <code><?php echo esc_html( $telemetry['app_version'] ); ?></code>
                <?php endif; ?>
            </p>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:12px; margin-top:12px;">
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">إجمالي الرسائل</div>
                    <div style="font-size:20px; font-weight:700;"><?php echo esc_html( (string) $telemetry['total_messages'] ); ?></div>
                </div>
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">الردود الناجحة</div>
                    <div style="font-size:20px; font-weight:700;"><?php echo esc_html( (string) $telemetry['total_replies'] ); ?></div>
                </div>
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">متوسط جودة الرد</div>
                    <div style="font-size:20px; font-weight:700; color:#0073aa;"><?php echo esc_html( (string) $telemetry['avg_quality_score'] ); ?>%</div>
                </div>
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">منع التكرار / التبريد</div>
                    <div style="font-size:20px; font-weight:700; color:#00a32a;"><?php echo esc_html( (string) $telemetry['duplicates_prevented'] ); ?></div>
                </div>
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">كتم غير المفهوم</div>
                    <div style="font-size:20px; font-weight:700; color:#d63638;"><?php echo esc_html( (string) $telemetry['ununderstood_suppressed'] ); ?></div>
                </div>
                <div style="background:#f6f7f7; padding:12px; border-radius:4px;">
                    <div style="font-size:12px; color:#646970;">ردود بيانات المتجر الموثقة</div>
                    <div style="font-size:20px; font-weight:700; color:#135e96;"><?php echo esc_html( (string) $telemetry['verified_store_replies'] ); ?></div>
                </div>
            </div>
        </div>

        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:16px; margin-bottom:20px;">
            <h2 style="margin-top:0;">➕ إضافة أو تحديث قاعدة رد تلقائي</h2>
            <p class="description">النسخة الحالية على الخادم: <strong>#<?php echo esc_html( (string) $rules_state['revision'] ); ?></strong> | العدد: <strong><?php echo esc_html( (string) count( $rules ) ); ?></strong> قاعدة. أي تعديل هنا تَسحبه مزامنة التطبيق تلقائياً.</p>
            <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                <input type="hidden" name="sa_automate_action" value="upsert_rule">
                <table class="form-table">
                    <tr>
                        <th><label for="sa_rule_keyword">الكلمة المفتاحية</label></th>
                        <td><input id="sa_rule_keyword" type="text" name="rule_keyword" class="regular-text" required placeholder="مثال: الشحن أو الأسعار"></td>
                    </tr>
                    <tr>
                        <th><label for="sa_rule_match_type">نوع المطابقة</label></th>
                        <td>
                            <select id="sa_rule_match_type" name="rule_match_type">
                                <option value="CONTAINS">يحتوي (CONTAINS)</option>
                                <option value="EXACT">مطابق تماماً (EXACT)</option>
                                <option value="STARTS_WITH">يبدأ بـ (STARTS_WITH)</option>
                                <option value="REGEX">تعبير نمطي (REGEX)</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sa_rule_reply_text">نص الرد</label></th>
                        <td><textarea id="sa_rule_reply_text" name="rule_reply_text" rows="3" class="large-text" required placeholder="اكتب نص الرد التلقائي المناسب للعملاء..."></textarea></td>
                    </tr>
                    <tr>
                        <th><label for="sa_rule_priority">الأولوية</label></th>
                        <td><input id="sa_rule_priority" type="number" name="rule_priority" value="0" min="-1000" max="10000" style="width:100px;"></td>
                    </tr>
                    <tr>
                        <th>الحالة</th>
                        <td><label><input type="checkbox" name="rule_is_enabled" value="1" checked> مفعّلة</label></td>
                    </tr>
                </table>
                <?php submit_button( 'حفظ القاعدة ومزامنة النسخة' ); ?>
            </form>
        </div>

        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:16px;">
            <h2 style="margin-top:0;">📋 القواعد المزامَنة الحالية (<?php echo esc_html( (string) count( $rules ) ); ?>)</h2>
            <?php if ( empty( $rules ) ) : ?>
                <p>لا توجد قواعد مزامَنة حالياً. أضف قاعدة أعلاه أو قم بدفع القواعد من تطبيق AutoMate AI.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>الكلمة المفتاحية</th>
                            <th>المطابقة</th>
                            <th>نص الرد</th>
                            <th>الأولوية</th>
                            <th>الحالة</th>
                            <th>إجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $rules as $rule ) :
                            $rid        = (string) ( $rule['remote_id'] ?? '' );
                            $is_enabled = ! empty( $rule['is_enabled'] );
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html( (string) ( $rule['keyword'] ?? '' ) ); ?></strong></td>
                                <td><code><?php echo esc_html( (string) ( $rule['match_type'] ?? 'CONTAINS' ) ); ?></code></td>
                                <td style="max-width:340px; white-space:pre-wrap;"><?php echo esc_html( (string) ( $rule['reply_text'] ?? '' ) ); ?></td>
                                <td><?php echo esc_html( (string) ( $rule['priority'] ?? 0 ) ); ?></td>
                                <td>
                                    <?php if ( $is_enabled ) : ?>
                                        <span style="color:#00a32a; font-weight:600;">✅ مفعّلة</span>
                                    <?php else : ?>
                                        <span style="color:#646970;">⏸️ معطّلة</span>
                                    <?php endif; ?>
                                </td>
                                <td style="display:flex; gap:6px; flex-wrap:wrap;">
                                    <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                                        <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                                        <input type="hidden" name="sa_automate_action" value="toggle_rule">
                                        <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rid ); ?>">
                                        <input type="hidden" name="target_enabled" value="<?php echo $is_enabled ? '0' : '1'; ?>">
                                        <button type="submit" class="button button-small"><?php echo $is_enabled ? 'تعطيل' : 'تفعيل'; ?></button>
                                    </form>
                                    <form method="post" action="<?php echo esc_url( $form_action ); ?>">
                                        <?php wp_nonce_field( 'sa_automate_admin_action', 'sa_automate_nonce' ); ?>
                                        <input type="hidden" name="sa_automate_action" value="delete_rule">
                                        <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rid ); ?>">
                                        <button type="submit" class="button button-small button-link-delete" onclick="return confirm('حذف هذه القاعدة؟');">حذف</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}
