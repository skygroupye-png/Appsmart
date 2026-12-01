<?php
/**
 * Smart Advisor - WhatsApp Outbox & Hybrid Agent Decisions Admin UI (v7.0.0)
 *
 * Security & Concurrency Hardening:
 *  - Post-Redirect-Get (PRG) on admin_init with manage_options + wp_nonce + wp_safe_redirect
 *  - Side-effect-free mode updates via SA_WhatsApp_Settings::update_meta_controls()
 *  - Single atomic DRAFT_READY -> SENDING claim in dispatch_outbox_row($id, true)
 *  - PII masking/redaction on phone numbers, Meta error summaries, and decision excerpts
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Outbox_Admin {

    const NONCE_ACTION = 'sa_outbox_admin_action';
    const NONCE_FIELD  = 'sa_outbox_nonce';
    const NOTICE_KEY   = 'sa_outbox_notice_';

    public static function init() {
        add_action( 'admin_init', [ __CLASS__, 'handle_post_redirect' ] );
    }

    /**
     * Handle POST submissions cleanly via PRG on admin_init before any output is emitted.
     */
    public static function handle_post_redirect() {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
        if ( 'POST' !== $method || empty( $_POST['sa_outbox_action'] ) ) {
            return;
        }
        $page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
        if ( 'sa-whatsapp' !== $page ) {
            return;
        }

        check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

        $action = sanitize_key( (string) wp_unslash( $_POST['sa_outbox_action'] ) );
        $params = [
            'outbox_id'      => absint( wp_unslash( $_POST['outbox_id'] ?? 0 ) ),
            'target_mode'    => sanitize_key( (string) wp_unslash( $_POST['target_mode'] ?? 'auto_api' ) ),
            'target_enabled' => ! empty( $_POST['target_enabled'] ) ? 1 : 0,
            'manual_wamid'   => sanitize_text_field( (string) wp_unslash( $_POST['manual_wamid'] ?? '' ) ),
        ];

        $result = self::execute_action( $action, $params );
        if ( function_exists( 'set_transient' ) ) {
            $uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
            set_transient( self::NOTICE_KEY . $uid, $result, 45 );
        }

        $filter_status = isset( $_GET['outbox_status'] ) ? strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) ) : '';
        $redirect_url  = admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' . ( '' !== $filter_status && 'ALL' !== $filter_status ? '&outbox_status=' . rawurlencode( $filter_status ) : '' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Consume one-time PRG admin notice stored for the current admin user.
     */
    public static function consume_notice() {
        if ( ! function_exists( 'get_transient' ) ) {
            return null;
        }
        $uid    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $key    = self::NOTICE_KEY . $uid;
        $notice = get_transient( $key );
        if ( false !== $notice && function_exists( 'delete_transient' ) ) {
            delete_transient( $key );
        }
        return is_array( $notice ) ? $notice : null;
    }

    /**
     * Execute an authorized Outbox admin action (must only be called after capability + nonce verification).
     *
     * @param string $action
     * @param array  $params
     * @return array{ok:bool,message:string}
     */
    public static function execute_action( $action, array $params = [] ) {
        $action    = sanitize_key( (string) $action );
        $outbox_id = absint( $params['outbox_id'] ?? 0 );

        if ( 'set_delivery_mode' === $action ) {
            $mode = sanitize_key( (string) ( $params['target_mode'] ?? 'auto_api' ) );
            if ( ! in_array( $mode, [ 'auto_api', 'draft_only', 'schedule_hybrid' ], true ) ) {
                return [ 'ok' => false, 'message' => 'وضع تسليم غير صالح.' ];
            }
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                SA_WhatsApp_Settings::update_meta_controls( [ 'meta_delivery_mode' => $mode ] );
            }
            $labels = [
                'auto_api'        => 'آلي فوري عبر Cloud API',
                'draft_only'      => 'مسودة مجانية فقط (نسخ من الهاتف)',
                'schedule_hybrid' => 'هجين مجدول (مسودة نهاراً + آلي ليلاً)',
            ];
            return [ 'ok' => true, 'message' => '✅ تم تغيير وضع الرد إلى: ' . ( $labels[ $mode ] ?? $mode ) ];
        }

        if ( 'toggle_meta_webhook' === $action ) {
            $enable = ! empty( $params['target_enabled'] ) ? 1 : 0;
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                SA_WhatsApp_Settings::update_meta_controls( [ 'meta_webhook_enabled' => $enable ] );
            }
            return [
                'ok'      => true,
                'message' => $enable ? '✅ تم تشغيل بوابة Meta WhatsApp المباشرة.' : '⏸️ تم إيقاف بوابة Meta WhatsApp المباشرة.',
            ];
        }

        if ( 'run_retry_queue' === $action ) {
            if ( ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'وحدة بوابة Meta غير محملة.' ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_due_outbox( 20 );
            if ( ! empty( $res['skipped'] ) ) {
                return [ 'ok' => false, 'message' => '⏸️ تم تخطي المعالجة لأن بوابة Meta متوقفة من الإعدادات.' ];
            }
            return [
                'ok'      => true,
                'message' => sprintf(
                    '🔄 تمت معالجة الطابور: %d عنصر (%d أُرسل، %d فشل، %d غير مؤكد، %d مؤجل، %d قفل منتهٍ نُقل للمراجعة).',
                    (int) $res['dispatched'],
                    (int) $res['sent'],
                    (int) $res['failed'],
                    (int) ( $res['uncertain'] ?? 0 ),
                    (int) $res['paused_by_echo'],
                    (int) ( $res['reconciled_stale'] ?? 0 )
                ),
            ];
        }

        if ( 'send_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة الإرسال غير متوفرة.' ];
            }
            // Single atomic transition DRAFT_READY -> SENDING (prevents double-send race with clicks or cron)
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id, true );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => '🚀 تم إرسال المسودة #' . $outbox_id . ' عبر Meta Cloud API بنجاح.' ];
            }
            if ( ! empty( $res['uncertain'] ) ) {
                return [ 'ok' => false, 'message' => '⚠️ حالة الإرسال #' . $outbox_id . ' غير مؤكدة (UNCERTAIN) وتحتاج مراجعة إدارية قبل أي محاولة جديدة: ' . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ) ];
            }
            return [ 'ok' => false, 'message' => '❌ تعذر إرسال #' . $outbox_id . ': ' . self::redact_sensitive_text( (string) ( $res['error'] ?? 'خطأ غير معروف' ) ) ];
        }

        if ( 'retry_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة Outbox غير متوفرة.' ];
            }
            $ok = SA_WhatsApp_Outbox::prepare_for_immediate_retry( $outbox_id );
            if ( ! $ok ) {
                return [ 'ok' => false, 'message' => 'هذه الرسالة ليست بحالة قابلة لإعادة المحاولة (الحالات غير المؤكدة UNCERTAIN تتطلب مراجعة صريحة).' ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => '✅ نجحت إعادة إرسال #' . $outbox_id . ' عبر Cloud API.' ];
            }
            if ( ! empty( $res['uncertain'] ) ) {
                return [ 'ok' => false, 'message' => '⚠️ النتيجة غير مؤكدة لـ #' . $outbox_id . ' (UNCERTAIN): ' . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ) ];
            }
            if ( ! empty( $res['partial'] ) ) {
                return [ 'ok' => false, 'message' => '⚠️ نجاح جزئي لـ #' . $outbox_id . ' (تم حفظ الرسائل الناجحة ولن يُعاد إرسالها): ' . self::redact_sensitive_text( (string) ( $res['error'] ?? '' ) ) ];
            }
            return [ 'ok' => false, 'message' => '❌ فشلت إعادة المحاولة لـ #' . $outbox_id . ': ' . self::redact_sensitive_text( (string) ( $res['error'] ?? 'خطأ غير معروف' ) ) ];
        }

        if ( 'confirm_uncertain_sent' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة Outbox غير متوفرة.' ];
            }
            $manual_wamid = sanitize_text_field( (string) ( $params['manual_wamid'] ?? '' ) );
            $ok = SA_WhatsApp_Outbox::confirm_uncertain_sent( $outbox_id, $manual_wamid );
            return $ok
                ? [ 'ok' => true, 'message' => '✅ تم اعتماد العنصر #' . $outbox_id . ' كمرسل (SENT) بعد المراجعة الإدارية.' ]
                : [ 'ok' => false, 'message' => 'تعذر تأكيد هذا العنصر (تأكد أن حالته ما زالت UNCERTAIN).' ];
        }

        if ( 'force_retry_uncertain' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة Outbox غير متوفرة.' ];
            }
            $ok = SA_WhatsApp_Outbox::force_retry_uncertain( $outbox_id );
            if ( ! $ok ) {
                return [ 'ok' => false, 'message' => 'تعذر تحويل العنصر #' . $outbox_id . ' لإعادة المحاولة (تأكد أنه بحالة UNCERTAIN).' ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => '✅ تم إعادة إرسال الحالة غير المؤكدة #' . $outbox_id . ' بنجاح.' ];
            }
            return [ 'ok' => false, 'message' => '⚠️ محاولة إعادة الإرسال اليدوية لـ #' . $outbox_id . ' انتهت بنتيجة: ' . self::redact_sensitive_text( (string) ( $res['error'] ?? 'غير مكتمل' ) ) ];
        }

        if ( 'mark_closed' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة غير صالح.' ];
            }
            $closed = SA_WhatsApp_Outbox::cancel_row( $outbox_id );
            return $closed
                ? [ 'ok' => true, 'message' => '✅ تم إغلاق العنصر #' . $outbox_id . ' (لن يُرسل آلياً).' ]
                : [ 'ok' => false, 'message' => 'تعذر إغلاق هذا العنصر أو تمت معالجته مسبقاً.' ];
        }

        return [ 'ok' => false, 'message' => 'إجراء Outbox غير معروف.' ];
    }

    public static function mask_phone( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        $len    = strlen( $digits );
        if ( 0 === $len ) {
            return '—';
        }
        if ( $len <= 4 ) {
            return str_repeat( '*', max( 2, $len - 1 ) ) . substr( $digits, -1 );
        }
        if ( $len <= 8 ) {
            return substr( $digits, 0, 2 ) . str_repeat( '*', $len - 4 ) . substr( $digits, -2 );
        }
        return substr( $digits, 0, 4 ) . str_repeat( '*', $len - 7 ) . substr( $digits, -3 );
    }

    public static function redact_sensitive_text( $text ) {
        $clean = sanitize_text_field( (string) $text );
        if ( '' === $clean ) {
            return '';
        }
        $clean = preg_replace_callback( '/(?<!\d)\+?[0-9][0-9\-\s]{6,14}[0-9](?!\d)/', function( $m ) {
            return self::mask_phone( $m[0] );
        }, $clean );
        $clean = preg_replace( '/([a-zA-Z0-9._%+\-]{1,2})[a-zA-Z0-9._%+\-]*@([a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', '$1***@$2', (string) $clean );
        return (string) $clean;
    }

    public static function render_tab( $notice = null ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( null === $notice ) {
            $notice = self::consume_notice();
        }

        $cfg            = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $configured     = (string) ( $cfg['meta_delivery_mode'] ?? 'auto_api' );
        $effective      = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $cfg ) : 'auto_api';
        $meta_enabled   = ! empty( $cfg['meta_webhook_enabled'] );
        $retention_days = absint( $cfg['inbox_retention_days'] ?? 14 );
        $filter_status  = isset( $_GET['outbox_status'] ) ? strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) ) : '';
        if ( 'ALL' === $filter_status ) {
            $filter_status = '';
        }

        $stats     = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::get_stats() : [];
        $rows      = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::list_recent( 40, $filter_status ) : [];
        $decisions = class_exists( 'SA_Agent_Store' ) ? SA_Agent_Store::list_recent_decisions( 30 ) : [];

        $form_url = admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' . ( '' !== $filter_status ? '&outbox_status=' . rawurlencode( $filter_status ) : '' ) );

        $cnt_drafts    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DRAFT_READY ] ?? 0 );
        $cnt_queued    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_QUEUED ] ?? 0 );
        $cnt_sent      = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DELIVERED ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_READ ] ?? 0 );
        $cnt_echo      = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SUPERSEDED_BY_PHONE ] ?? 0 );
        $cnt_partial   = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED ] ?? 0 );
        $cnt_failed    = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_FAILED ] ?? 0 );
        $cnt_uncertain = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_UNCERTAIN ] ?? 0 );

        if ( class_exists( 'SA_WhatsApp_Settings' ) && method_exists( 'SA_WhatsApp_Settings', 'get_meta_credentials_status' ) ) {
            $meta_creds_status = SA_WhatsApp_Settings::get_meta_credentials_status();
            $secrets_status    = [
                'Token'        => $meta_creds_status['access_token'],
                'Phone ID'     => $meta_creds_status['phone_number_id'],
                'App Secret'   => $meta_creds_status['app_secret'],
                'Verify Token' => $meta_creds_status['verify_token'],
            ];
        } else {
            $secrets_status = [
                'Token'        => [ 'configured' => defined( 'SA_META_WA_ACCESS_TOKEN' ) && '' !== trim( (string) SA_META_WA_ACCESS_TOKEN ), 'source_label' => 'wp-config.php' ],
                'Phone ID'     => [ 'configured' => defined( 'SA_META_WA_PHONE_NUMBER_ID' ) && '' !== trim( (string) SA_META_WA_PHONE_NUMBER_ID ), 'source_label' => 'wp-config.php' ],
                'App Secret'   => [ 'configured' => defined( 'SA_META_WA_APP_SECRET' ) && '' !== trim( (string) SA_META_WA_APP_SECRET ), 'source_label' => 'wp-config.php' ],
                'Verify Token' => [ 'configured' => defined( 'SA_META_WA_VERIFY_TOKEN' ) && '' !== trim( (string) SA_META_WA_VERIFY_TOKEN ), 'source_label' => 'wp-config.php' ],
            ];
        }
        ?>
        <style>
            .sa-outbox-card { background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:16px; margin-bottom:18px; }
            .sa-outbox-flex { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
            .sa-outbox-actions-bar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
            .sa-outbox-mode-badge { display:inline-block; padding:2px 8px; border-radius:4px; font-weight:700; }
            .sa-outbox-mode-draft { background:#fff8e5; color:#996800; }
            .sa-outbox-mode-auto { background:#edfaef; color:#007017; }
            .sa-outbox-secrets { margin-top:12px; padding-top:10px; border-top:1px solid #f0f0f1; display:flex; gap:14px; flex-wrap:wrap; font-size:12px; color:#50575e; }
            .sa-outbox-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(155px, 1fr)); gap:12px; margin-bottom:18px; }
            .sa-outbox-stat { background:#fff; border:1px solid #ccd0d4; padding:12px; border-radius:6px; border-right-width:4px; }
            .sa-outbox-stat-label { font-size:12px; color:#646970; }
            .sa-outbox-stat-val { font-size:22px; font-weight:700; }
            .sa-outbox-copy-wrap { display:flex; gap:8px; align-items:flex-start; flex-wrap:wrap; }
            .sa-outbox-textarea { width:100%; max-width:460px; font-size:12px; background:#f9f9f9; }
            .sa-outbox-products { display:flex; gap:8px; flex-wrap:wrap; margin-top:8px; }
            .sa-outbox-product-chip { display:flex; align-items:center; gap:6px; border:1px solid #e2e4e7; border-radius:6px; padding:4px 8px; background:#fff; max-width:240px; }
            .sa-outbox-product-img { width:36px; height:36px; object-fit:cover; border-radius:4px; }
            .sa-outbox-row-btns { display:flex; flex-direction:column; gap:6px; }
            .sa-outbox-err { font-size:11px; color:#d63638; margin-top:4px; }
        </style>

        <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
            <div class="notice <?php echo ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                <p><?php echo esc_html( (string) $notice['message'] ); ?></p>
            </div>
        <?php endif; ?>

        <div class="sa-outbox-card">
            <div class="sa-outbox-flex">
                <div>
                    <h2 style="margin:0 0 6px 0;">🎛️ التحكم السريع في وضع الرد وبوابة Meta Cloud API</h2>
                    <p class="description" style="margin:0;">
                        الوضع المجدول: <strong><?php echo esc_html( $configured ); ?></strong> |
                        الوضع الفعّال الآن:
                        <span class="sa-outbox-mode-badge <?php echo 'draft_only' === $effective ? 'sa-outbox-mode-draft' : 'sa-outbox-mode-auto'; ?>">
                            <?php echo 'draft_only' === $effective ? '📋 مسودة مجانية للنسخ' : '⚡ آلي عبر Cloud API'; ?>
                        </span>
                        <?php if ( 'schedule_hybrid' === $configured ) : ?>
                            (نافذة النهار: <?php echo esc_html( (string) ( $cfg['hybrid_day_start'] ?? '09:00' ) . ' – ' . ( $cfg['hybrid_day_end'] ?? '21:00' ) ); ?>)
                        <?php endif; ?>
                    </p>
                </div>
                <div class="sa-outbox-actions-bar">
                    <?php
                    $mode_buttons = [
                        'auto_api'        => '⚡ آلي فوري (API)',
                        'draft_only'      => '📋 مسودة مجانية فقط',
                        'schedule_hybrid' => '🌗 هجين مجدول',
                    ];
                    foreach ( $mode_buttons as $m_key => $m_label ) :
                        $is_cur = ( $configured === $m_key );
                    ?>
                        <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                            <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                            <input type="hidden" name="sa_outbox_action" value="set_delivery_mode">
                            <input type="hidden" name="target_mode" value="<?php echo esc_attr( $m_key ); ?>">
                            <button type="submit" class="button <?php echo $is_cur ? 'button-primary' : 'button-secondary'; ?>">
                                <?php echo esc_html( $m_label ); ?>
                            </button>
                        </form>
                    <?php endforeach; ?>

                    <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                        <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                        <input type="hidden" name="sa_outbox_action" value="toggle_meta_webhook">
                        <input type="hidden" name="target_enabled" value="<?php echo $meta_enabled ? '0' : '1'; ?>">
                        <button type="submit" class="button" style="border-color:<?php echo $meta_enabled ? '#00a32a' : '#d63638'; ?>; color:<?php echo $meta_enabled ? '#007017' : '#d63638'; ?>;">
                            <?php echo $meta_enabled ? '🟢 بوابة Meta مفعلة (إيقاف)' : '🔴 بوابة Meta متوقفة (تشغيل)'; ?>
                        </button>
                    </form>
                </div>
            </div>

            <div class="sa-outbox-secrets">
                <span><strong>حالة مفاتيح Meta:</strong></span>
                <?php foreach ( $secrets_status as $s_name => $s_info ) :
                    $s_ok  = is_array( $s_info ) ? ! empty( $s_info['configured'] ) : ! empty( $s_info );
                    $s_src = ( is_array( $s_info ) && ! empty( $s_info['source_label'] ) && $s_ok ) ? ' (' . $s_info['source_label'] . ')' : '';
                    ?>
                    <span><?php echo $s_ok ? '✅' : '❌'; ?> <?php echo esc_html( $s_name . $s_src ); ?></span>
                <?php endforeach; ?>
                <span>| رابط Webhook: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/meta-whatsapp/webhook' ) ); ?></code></span>
            </div>
        </div>

        <div class="sa-outbox-stats">
            <div class="sa-outbox-stat" style="border-right-color:#dba617;">
                <div class="sa-outbox-stat-label">مسودات جاهزة للنسخ (مجاني)</div>
                <div class="sa-outbox-stat-val" style="color:#996800;"><?php echo esc_html( (string) $cnt_drafts ); ?></div>
            </div>
            <div class="sa-outbox-stat" style="border-right-color:#2271b1;">
                <div class="sa-outbox-stat-label">في طابور الإرسال (QUEUED)</div>
                <div class="sa-outbox-stat-val" style="color:#2271b1;"><?php echo esc_html( (string) $cnt_queued ); ?></div>
            </div>
            <div class="sa-outbox-stat" style="border-right-color:#00a32a;">
                <div class="sa-outbox-stat-label">تم الإرسال / الاستلام / القراءة</div>
                <div class="sa-outbox-stat-val" style="color:#007017;"><?php echo esc_html( (string) $cnt_sent ); ?></div>
            </div>
            <div class="sa-outbox-stat" style="border-right-color:#135e96;">
                <div class="sa-outbox-stat-label">أُغلقت برد الهاتف (Echo)</div>
                <div class="sa-outbox-stat-val" style="color:#135e96;"><?php echo esc_html( (string) $cnt_echo ); ?></div>
            </div>
            <div class="sa-outbox-stat" style="border-right-color:#d63638;">
                <div class="sa-outbox-stat-label">فشل الإرسال (للمحاولة)</div>
                <div class="sa-outbox-stat-val" style="color:#d63638;"><?php echo esc_html( (string) ( $cnt_failed + $cnt_partial ) ); ?></div>
            </div>
            <div class="sa-outbox-stat" style="border-right-color:#8c54ff;">
                <div class="sa-outbox-stat-label">غير مؤكدة (تتطلب مراجعة)</div>
                <div class="sa-outbox-stat-val" style="color:#5b2ca0;"><?php echo esc_html( (string) $cnt_uncertain ); ?></div>
            </div>
        </div>

        <div class="sa-outbox-card">
            <div class="sa-outbox-flex" style="margin-bottom:12px;">
                <div>
                    <h2 style="margin:0 0 6px 0;">📬 صندوق الردود الصادرة والمسودات (WhatsApp Outbox)</h2>
                    <div class="sa-outbox-actions-bar">
                        <?php
                        $filters = [
                            ''                    => 'الكل',
                            'DRAFT_READY'         => 'المسودات الجاهزة (' . $cnt_drafts . ')',
                            'QUEUED'              => 'قيد الانتظار (' . $cnt_queued . ')',
                            'UNCERTAIN'           => 'غير مؤكدة (' . $cnt_uncertain . ')',
                            'PARTIAL_FAILED'      => 'إرسال جزئي (' . $cnt_partial . ')',
                            'FAILED'              => 'الفاشلة (' . $cnt_failed . ')',
                            'SENT'                => 'المرسلة',
                            'SENT_VIA_PHONE_ECHO' => 'ردود الهاتف',
                        ];
                        foreach ( $filters as $f_key => $f_label ) :
                            $f_url = admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' . ( '' !== $f_key ? '&outbox_status=' . rawurlencode( $f_key ) : '' ) );
                            $is_active = ( $filter_status === $f_key );
                        ?>
                            <a href="<?php echo esc_url( $f_url ); ?>" class="button button-small <?php echo $is_active ? 'button-primary' : ''; ?>">
                                <?php echo esc_html( $f_label ); ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                    <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                    <input type="hidden" name="sa_outbox_action" value="run_retry_queue">
                    <button type="submit" class="button button-secondary">🔄 تشغيل معالجة الطابور وإعادة الإرسال الآن</button>
                </form>
            </div>

            <?php if ( empty( $rows ) ) : ?>
                <p class="description">لا توجد رسائل أو مسودات في هذا التصنيف حالياً.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th style="width:65px;">#</th>
                            <th style="width:140px;">العميل / النافذة</th>
                            <th style="width:155px;">الحالة والوضع</th>
                            <th>الرد الجاهز (Output Guard) وبطاقات المنتجات</th>
                            <th style="width:185px;">الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $rows as $row ) :
                            $oid        = (int) ( $row['id'] ?? 0 );
                            $status     = (string) ( $row['status'] ?? '' );
                            $phone      = (string) ( $row['recipient_phone'] ?? '' );
                            $mode       = (string) ( $row['delivery_mode'] ?? 'auto_api' );
                            $payload    = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
                            $payload    = is_array( $payload ) ? $payload : [];
                            $products   = is_array( $payload['products'] ?? null ) ? $payload['products'] : [];
                            $manual_txt = (string) ( $payload['manual_text'] ?? $row['reply_text'] ?? '' );
                            $in_window  = ( '' !== $phone && class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) ? SA_Meta_WhatsApp_Webhook::is_within_24h_window( $phone ) : false;
                        ?>
                            <tr>
                                <td>
                                    <strong>#<?php echo esc_html( (string) $oid ); ?></strong><br>
                                    <span style="font-size:11px; color:#646970;"><?php echo esc_html( (string) ( $row['message_type'] ?? 'text' ) ); ?></span>
                                </td>
                                <td>
                                    <code dir="ltr"><?php echo esc_html( self::mask_phone( $phone ) ); ?></code><br>
                                    <span style="font-size:11px; color:<?php echo $in_window ? '#007017' : '#996800'; ?>;">
                                        <?php echo $in_window ? '🟢 نافذة 24س نشطة' : '⏱️ خارج 24س/غير محددة'; ?>
                                    </span><br>
                                    <span style="font-size:11px; color:#646970;"><?php echo esc_html( (string) ( $row['created_at'] ?? '' ) ); ?></span>
                                </td>
                                <td>
                                    <strong><?php echo esc_html( $status ); ?></strong><br>
                                    <span style="font-size:11px; color:#50575e;">وضع: <code><?php echo esc_html( $mode ); ?></code></span>
                                    <?php if ( ! empty( $row['outbound_wamid'] ) ) : ?>
                                        <div style="font-size:10px; color:#50575e; word-break:break-all;">wamid: <?php echo esc_html( substr( (string) $row['outbound_wamid'], 0, 26 ) ); ?>…</div>
                                    <?php endif; ?>
                                    <?php
                                    $delivery_results = is_array( $payload['delivery_results'] ?? null ) ? $payload['delivery_results'] : [];
                                    if ( ! empty( $delivery_results ) ) :
                                        $dr_total = count( $delivery_results );
                                        $dr_sent  = 0;
                                        foreach ( $delivery_results as $dr_item ) {
                                            if ( 'sent' === (string) ( $dr_item['status'] ?? '' ) ) {
                                                $dr_sent++;
                                            }
                                        }
                                    ?>
                                        <div style="font-size:11px; margin-top:4px; color:#1d2327;">
                                            <strong>الرسائل: <?php echo esc_html( $dr_sent . '/' . $dr_total ); ?></strong>
                                            <?php foreach ( $delivery_results as $dr_item ) :
                                                $dr_idx  = (int) ( $dr_item['index'] ?? 0 ) + 1;
                                                $dr_st   = (string) ( $dr_item['status'] ?? '' );
                                                $dr_wid  = (string) ( $dr_item['wamid'] ?? '' );
                                            ?>
                                                <div style="font-size:10px; color:#50575e;">
                                                    #<?php echo esc_html( (string) $dr_idx ); ?> (<?php echo esc_html( (string) ( $dr_item['type'] ?? 'msg' ) ); ?>): <?php echo esc_html( $dr_st ); ?>
                                                    <?php if ( '' !== $dr_wid ) : ?>
                                                        <code><?php echo esc_html( substr( $dr_wid, 0, 14 ) ); ?>…</code>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ) :
                                        $um = is_array( $payload['uncertain_meta'] ?? null ) ? $payload['uncertain_meta'] : [];
                                    ?>
                                        <div style="font-size:10px; color:#5b2ca0; background:#f5f0ff; border:1px solid #d5c4ff; border-radius:4px; padding:4px 6px; margin-top:4px;">
                                            ⚠️ محاولات: <?php echo esc_html( (string) ( $um['attempt_count'] ?? $row['attempt_count'] ?? 1 ) ); ?>
                                            <?php if ( ! empty( $um['attempted_at'] ) ) : ?>
                                                | وقت المحاولة: <?php echo esc_html( (string) $um['attempted_at'] ); ?>
                                            <?php endif; ?>
                                            <?php if ( ! empty( $row['inbound_message_id'] ) ) : ?>
                                                <br>inbound: <code><?php echo esc_html( substr( (string) $row['inbound_message_id'], 0, 18 ) ); ?>…</code>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $row['last_error'] ) ) : ?>
                                        <div class="sa-outbox-err"><?php echo esc_html( self::redact_sensitive_text( (string) $row['last_error'] ) ); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="sa-outbox-copy-wrap">
                                        <textarea id="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>" readonly rows="4" class="sa-outbox-textarea"><?php echo esc_textarea( $manual_txt ); ?></textarea>
                                        <button type="button" class="button button-small sa-copy-draft-btn" data-target="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>">📋 نسخ للواتساب</button>
                                    </div>
                                    <?php if ( ! empty( $products ) ) : ?>
                                        <div class="sa-outbox-products">
                                            <?php foreach ( array_slice( $products, 0, 3 ) as $p ) :
                                                $p_img   = (string) ( $p['image'] ?? '' );
                                                $p_title = (string) ( $p['name'] ?? $p['title'] ?? '' );
                                                $p_price = (string) ( $p['price_formatted'] ?? $p['price'] ?? '' );
                                                $p_url   = (string) ( $p['url'] ?? '' );
                                            ?>
                                                <div class="sa-outbox-product-chip">
                                                    <?php if ( '' !== $p_img ) : ?>
                                                        <img src="<?php echo esc_url( $p_img ); ?>" alt="" class="sa-outbox-product-img">
                                                    <?php endif; ?>
                                                    <div style="font-size:11px; line-height:1.35;">
                                                        <strong><?php echo esc_html( $p_title ); ?></strong>
                                                        <?php if ( '' !== $p_price ) : ?><div><?php echo esc_html( $p_price ); ?></div><?php endif; ?>
                                                        <?php if ( '' !== $p_url ) : ?><a href="<?php echo esc_url( $p_url ); ?>" target="_blank" rel="noopener">عرض المنتج</a><?php endif; ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="sa-outbox-row-btns">
                                        <?php if ( SA_WhatsApp_Outbox::STATUS_DRAFT_READY === $status ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="send_now">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-primary button-small">🚀 إرسال الآن عبر API</button>
                                            </form>
                                        <?php elseif ( SA_WhatsApp_Outbox::STATUS_UNCERTAIN === $status ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="confirm_uncertain_sent">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-primary button-small">✅ تأكيد كمرسلة</button>
                                            </form>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="force_retry_uncertain">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-secondary button-small">⚠️ إعادة الإرسال يدوياً</button>
                                            </form>
                                        <?php elseif ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_FAILED, SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED, SA_WhatsApp_Outbox::STATUS_QUEUED ], true ) ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="retry_now">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-secondary button-small"><?php echo SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED === $status ? '🔁 استكمال البطاقات المتبقية' : '🔁 إعادة المحاولة الآن'; ?></button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_DRAFT_READY, SA_WhatsApp_Outbox::STATUS_QUEUED, SA_WhatsApp_Outbox::STATUS_FAILED, SA_WhatsApp_Outbox::STATUS_PARTIAL_FAILED, SA_WhatsApp_Outbox::STATUS_UNCERTAIN ], true ) ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="mark_closed">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-small">✅ إغلاق / تم الرد يدوياً</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="sa-outbox-card">
            <h2 style="margin-top:0;">🧠 سجل قرارات نواة الوكيل الهجين (آخر 30 قراراً)</h2>
            <p class="description">تُخفى الأرقام والبريد تلقائياً عند العرض، وتُحذف السجلات القديمة تلقائياً بعد <?php echo esc_html( (string) $retention_days ); ?> يوماً.</p>
            <?php if ( empty( $decisions ) ) : ?>
                <p class="description">لم تُسجل قرارات للوكيل الهجين بعد.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Trace</th>
                            <th>النية (Intent)</th>
                            <th>الأداة (Tool)</th>
                            <th>المحرك</th>
                            <th>موافقة العميل</th>
                            <th>النتيجة / الزمن</th>
                            <th>مقتطف الطلب (مُنقّح)</th>
                            <th>الوقت</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $decisions as $d ) : ?>
                            <tr>
                                <td><code style="font-size:11px;"><?php echo esc_html( substr( (string) ( $d['trace_id'] ?? '' ), 0, 14 ) ); ?></code></td>
                                <td><code><?php echo esc_html( (string) ( $d['intent'] ?? '' ) ); ?></code></td>
                                <td><code><?php echo esc_html( (string) ( $d['selected_tool'] ?? '' ) ); ?></code></td>
                                <td>
                                    <?php echo esc_html( (string) ( $d['engine_used'] ?? '' ) ); ?>
                                    <?php if ( ! empty( $d['fallback_triggered'] ) ) : ?>
                                        <span style="color:#996800; font-size:11px;">(احتياطي)</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo ! empty( $d['approval_required'] ) ? '🔐 نعم' : '—'; ?></td>
                                <td><?php echo esc_html( (string) ( $d['outcome'] ?? '' ) ); ?> (<?php echo esc_html( (string) ( $d['latency_ms'] ?? 0 ) ); ?>ms)</td>
                                <td style="max-width:260px;"><?php echo esc_html( self::redact_sensitive_text( (string) ( $d['request_excerpt'] ?? '' ) ) ); ?></td>
                                <td style="font-size:11px;"><?php echo esc_html( (string) ( $d['created_at'] ?? '' ) ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <script>
        (function(){
            document.addEventListener('click', function(e){
                var btn = e.target.closest('.sa-copy-draft-btn');
                if (!btn) return;
                var targetId = btn.getAttribute('data-target');
                var el = targetId ? document.getElementById(targetId) : null;
                if (!el) return;
                var val = el.value || '';
                var done = function(){
                    var prev = btn.textContent;
                    btn.textContent = '✅ تم النسخ!';
                    setTimeout(function(){ btn.textContent = prev; }, 1600);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(val).then(done).catch(function(){
                        el.select();
                        try { document.execCommand('copy'); done(); } catch(err){}
                    });
                } else {
                    el.select();
                    try { document.execCommand('copy'); done(); } catch(err){}
                }
            });
        })();
        </script>
        <?php
    }
}
