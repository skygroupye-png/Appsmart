<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Settings {
    const OPTION = 'sa_whatsapp_config';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 45 );
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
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
        return $config;
    }

    public static function menu() {
        add_submenu_page( 'smart-advisor', 'إعدادات الواتساب', 'إعدادات الواتساب', 'manage_options', 'sa-whatsapp', [ __CLASS__, 'render' ] );
    }

    public static function register() {
        register_setting( 'sa_whatsapp_group', self::OPTION, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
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

        if ( class_exists( 'SA_Settings' ) ) {
            $out = SA_Settings::ensure_db_storable( $out );
            SA_Settings::record_pending_write( self::OPTION, $out );
        }

        return $out;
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

                <h2 class="title">5. بوابة Meta WhatsApp Cloud API والتسليم الهجين</h2>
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
