<?php
/**
 * Smart Advisor - WhatsApp Outbox & Hybrid Agent Decisions Admin UI (v7.0.0 - Phase 5)
 *
 * Provides plugin-only quick delivery-mode buttons (Auto API / Free Draft / Hybrid Schedule),
 * rich Outbox draft inspection with product card previews & 1-click WhatsApp copy,
 * manual Send Now / Retry / Close controls, and Agent Decision audit log viewer.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Outbox_Admin {

    const NONCE_ACTION = 'sa_outbox_admin_action';
    const NONCE_FIELD  = 'sa_outbox_nonce';

    public static function init() {
        // Admin tab is mounted inside SA_WhatsApp_Settings (page=sa-whatsapp&tab=outbox_agent).
    }

    /**
     * Handle POST admin actions for Outbox rows, retry runner, and quick hybrid mode switches.
     *
     * @param array|null $post Optional test override for $_POST.
     * @return array|null
     */
    public static function handle_actions( $post = null ) {
        $is_test_input = is_array( $post );
        if ( ! $is_test_input ) {
            if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
                return null;
            }
            $post = $_POST;
        } else {
            if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
                return [ 'ok' => false, 'message' => 'صلاحيات غير كافية.' ];
            }
        }

        if ( empty( $post['sa_outbox_action'] ) ) {
            return null;
        }

        if ( ! $is_test_input && function_exists( 'check_admin_referer' ) ) {
            check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );
        }

        $action    = sanitize_key( (string) ( $is_test_input ? $post['sa_outbox_action'] : wp_unslash( $post['sa_outbox_action'] ) ) );
        $outbox_id = absint( $is_test_input ? ( $post['outbox_id'] ?? 0 ) : wp_unslash( $post['outbox_id'] ?? 0 ) );

        if ( 'set_delivery_mode' === $action ) {
            $mode = sanitize_key( (string) ( $is_test_input ? ( $post['target_mode'] ?? 'auto_api' ) : wp_unslash( $post['target_mode'] ?? 'auto_api' ) ) );
            if ( ! in_array( $mode, [ 'auto_api', 'draft_only', 'schedule_hybrid' ], true ) ) {
                return [ 'ok' => false, 'message' => 'وضع تسليم غير صالح.' ];
            }
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                $cfg = SA_WhatsApp_Settings::get_config();
                $cfg['meta_delivery_mode'] = $mode;
                update_option( SA_WhatsApp_Settings::OPTION, SA_WhatsApp_Settings::sanitize( $cfg ), false );
            }
            $labels = [
                'auto_api'        => 'آلي فوري عبر Cloud API',
                'draft_only'      => 'مسودة مجانية فقط (نسخ من الهاتف)',
                'schedule_hybrid' => 'هجين مجدول (مسودة نهاراً + آلي ليلاً)',
            ];
            return [ 'ok' => true, 'message' => '✅ تم تغيير وضع الرد إلى: ' . ( $labels[ $mode ] ?? $mode ) ];
        }

        if ( 'toggle_meta_webhook' === $action ) {
            $enable = ! empty( $post['target_enabled'] ) ? 1 : 0;
            if ( class_exists( 'SA_WhatsApp_Settings' ) ) {
                $cfg = SA_WhatsApp_Settings::get_config();
                $cfg['meta_webhook_enabled'] = $enable;
                update_option( SA_WhatsApp_Settings::OPTION, SA_WhatsApp_Settings::sanitize( $cfg ), false );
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
                    '🔄 تمت معالجة الطابور: %d عنصر (%d أُرسل، %d فشل، %d مؤجل بسبب رد الهاتف).',
                    (int) $res['dispatched'],
                    (int) $res['sent'],
                    (int) $res['failed'],
                    (int) $res['paused_by_echo']
                ),
            ];
        }

        if ( 'send_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة Outbox غير متوفرة.' ];
            }
            SA_WhatsApp_Outbox::promote_draft_to_queued( $outbox_id );
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => '🚀 تم إرسال المسودة #' . $outbox_id . ' عبر Meta Cloud API بنجاح.' ];
            }
            return [ 'ok' => false, 'message' => '❌ تعذر إرسال #' . $outbox_id . ': ' . (string) ( $res['error'] ?? 'خطأ غير معروف' ) ];
        }

        if ( 'retry_now' === $action ) {
            if ( ! $outbox_id || ! class_exists( 'SA_WhatsApp_Outbox' ) || ! class_exists( 'SA_Meta_WhatsApp_Webhook' ) ) {
                return [ 'ok' => false, 'message' => 'معرف الرسالة أو خدمة Outbox غير متوفرة.' ];
            }
            $ok = SA_WhatsApp_Outbox::requeue_failed( $outbox_id );
            if ( ! $ok ) {
                return [ 'ok' => false, 'message' => 'هذه الرسالة ليست بحالة قابلة لإعادة المحاولة.' ];
            }
            $res = SA_Meta_WhatsApp_Webhook::dispatch_outbox_row( $outbox_id );
            if ( ! empty( $res['ok'] ) ) {
                return [ 'ok' => true, 'message' => '✅ نجحت إعادة إرسال #' . $outbox_id . ' عبر Cloud API.' ];
            }
            return [ 'ok' => false, 'message' => '❌ فشلت إعادة المحاولة لـ #' . $outbox_id . ': ' . (string) ( $res['error'] ?? 'خطأ غير معروف' ) ];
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
        if ( $len <= 4 ) {
            return '' === $digits ? '—' : $digits;
        }
        return substr( $digits, 0, min( 5, $len - 3 ) ) . str_repeat( '*', max( 2, $len - 8 ) ) . substr( $digits, -3 );
    }

    public static function render_tab( $notice = null ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $cfg            = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $configured     = (string) ( $cfg['meta_delivery_mode'] ?? 'auto_api' );
        $effective      = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $cfg ) : 'auto_api';
        $meta_enabled   = ! empty( $cfg['meta_webhook_enabled'] );
        $filter_status  = isset( $_GET['outbox_status'] ) ? strtoupper( sanitize_key( (string) wp_unslash( $_GET['outbox_status'] ) ) ) : '';
        if ( 'ALL' === $filter_status ) {
            $filter_status = '';
        }

        $stats     = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::get_stats() : [];
        $rows      = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::list_recent( 40, $filter_status ) : [];
        $decisions = class_exists( 'SA_Agent_Store' ) ? SA_Agent_Store::list_recent_decisions( 30 ) : [];

        $form_url = admin_url( 'admin.php?page=sa-whatsapp&tab=outbox_agent' . ( '' !== $filter_status ? '&outbox_status=' . rawurlencode( $filter_status ) : '' ) );

        $cnt_drafts = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DRAFT_READY ] ?? 0 );
        $cnt_queued = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_QUEUED ] ?? 0 );
        $cnt_sent   = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_DELIVERED ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_READ ] ?? 0 );
        $cnt_echo   = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO ] ?? 0 )
            + (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_SUPERSEDED_BY_PHONE ] ?? 0 );
        $cnt_failed = (int) ( $stats[ SA_WhatsApp_Outbox::STATUS_FAILED ] ?? 0 );

        $secrets_status = [
            'Token'        => defined( 'SA_META_WA_ACCESS_TOKEN' ) && '' !== trim( (string) SA_META_WA_ACCESS_TOKEN ),
            'Phone ID'     => defined( 'SA_META_WA_PHONE_NUMBER_ID' ) && '' !== trim( (string) SA_META_WA_PHONE_NUMBER_ID ),
            'App Secret'   => defined( 'SA_META_WA_APP_SECRET' ) && '' !== trim( (string) SA_META_WA_APP_SECRET ),
            'Verify Token' => defined( 'SA_META_WA_VERIFY_TOKEN' ) && '' !== trim( (string) SA_META_WA_VERIFY_TOKEN ),
        ];
        ?>
        <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
            <div class="notice <?php echo ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                <p><?php echo esc_html( (string) $notice['message'] ); ?></p>
            </div>
        <?php endif; ?>

        <!-- Quick Hybrid Mode Switcher (Plugin-Only Controls) -->
        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:16px; margin-bottom:18px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <h2 style="margin:0 0 6px 0;">🎛️ التحكم السريع في وضع الرد وبوابة Meta Cloud API</h2>
                    <p class="description" style="margin:0;">
                        الوضع المجدول: <strong><?php echo esc_html( $configured ); ?></strong> |
                        الوضع الفعّال الآن:
                        <span style="display:inline-block; padding:2px 8px; border-radius:4px; font-weight:700; background:<?php echo 'draft_only' === $effective ? '#fff8e5' : '#edfaef'; ?>; color:<?php echo 'draft_only' === $effective ? '#996800' : '#007017'; ?>;">
                            <?php echo 'draft_only' === $effective ? '📋 مسودة مجانية للنسخ' : '⚡ آلي عبر Cloud API'; ?>
                        </span>
                        <?php if ( 'schedule_hybrid' === $configured ) : ?>
                            (نافذة النهار: <?php echo esc_html( (string) ( $cfg['hybrid_day_start'] ?? '09:00' ) . ' – ' . ( $cfg['hybrid_day_end'] ?? '21:00' ) ); ?>)
                        <?php endif; ?>
                    </p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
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

            <div style="margin-top:12px; padding-top:10px; border-top:1px solid #f0f0f1; display:flex; gap:14px; flex-wrap:wrap; font-size:12px; color:#50575e;">
                <span><strong>حالة مفاتيح Meta (wp-config.php):</strong></span>
                <?php foreach ( $secrets_status as $s_name => $s_ok ) : ?>
                    <span><?php echo $s_ok ? '✅' : '❌'; ?> <?php echo esc_html( $s_name ); ?></span>
                <?php endforeach; ?>
                <span>| رابط Webhook: <code><?php echo esc_html( rest_url( 'smart-advisor/v1/meta-whatsapp/webhook' ) ); ?></code></span>
            </div>
        </div>

        <!-- Live Outbox Summary Stats -->
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(155px, 1fr)); gap:12px; margin-bottom:18px;">
            <div style="background:#fff; border:1px solid #ccd0d4; border-right:4px solid #dba617; padding:12px; border-radius:6px;">
                <div style="font-size:12px; color:#646970;">مسودات جاهزة للنسخ (مجاني)</div>
                <div style="font-size:22px; font-weight:700; color:#996800;"><?php echo esc_html( (string) $cnt_drafts ); ?></div>
            </div>
            <div style="background:#fff; border:1px solid #ccd0d4; border-right:4px solid #2271b1; padding:12px; border-radius:6px;">
                <div style="font-size:12px; color:#646970;">في طابور الإرسال (QUEUED)</div>
                <div style="font-size:22px; font-weight:700; color:#2271b1;"><?php echo esc_html( (string) $cnt_queued ); ?></div>
            </div>
            <div style="background:#fff; border:1px solid #ccd0d4; border-right:4px solid #00a32a; padding:12px; border-radius:6px;">
                <div style="font-size:12px; color:#646970;">تم الإرسال / الاستلام / القراءة</div>
                <div style="font-size:22px; font-weight:700; color:#007017;"><?php echo esc_html( (string) $cnt_sent ); ?></div>
            </div>
            <div style="background:#fff; border:1px solid #ccd0d4; border-right:4px solid #135e96; padding:12px; border-radius:6px;">
                <div style="font-size:12px; color:#646970;">أُغلقت برد الهاتف (Echo)</div>
                <div style="font-size:22px; font-weight:700; color:#135e96;"><?php echo esc_html( (string) $cnt_echo ); ?></div>
            </div>
            <div style="background:#fff; border:1px solid #ccd0d4; border-right:4px solid #d63638; padding:12px; border-radius:6px;">
                <div style="font-size:12px; color:#646970;">فشل الإرسال (للمحاولة)</div>
                <div style="font-size:22px; font-weight:700; color:#d63638;"><?php echo esc_html( (string) $cnt_failed ); ?></div>
            </div>
        </div>

        <!-- Outbox Table & Filters -->
        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:16px; margin-bottom:22px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                <div>
                    <h2 style="margin:0 0 6px 0;">📬 صندوق الردود الصادرة والمسودات (WhatsApp Outbox)</h2>
                    <div style="display:flex; gap:8px; flex-wrap:wrap; font-size:13px;">
                        <?php
                        $filters = [
                            ''                     => 'الكل',
                            'DRAFT_READY'          => 'المسودات الجاهزة (' . $cnt_drafts . ')',
                            'QUEUED'               => 'قيد الانتظار (' . $cnt_queued . ')',
                            'FAILED'               => 'الفاشلة (' . $cnt_failed . ')',
                            'SENT'                 => 'المرسلة',
                            'SENT_VIA_PHONE_ECHO'  => 'ردود الهاتف',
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
                            <th style="width:150px;">الحالة والوضع</th>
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
                                    <?php if ( ! empty( $row['last_error'] ) ) : ?>
                                        <div style="font-size:11px; color:#d63638; margin-top:4px;"><?php echo esc_html( (string) $row['last_error'] ); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex; gap:8px; align-items:flex-start; flex-wrap:wrap;">
                                        <textarea id="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>" readonly rows="4" style="width:100%; max-width:460px; font-size:12px; background:#f9f9f9;"><?php echo esc_textarea( $manual_txt ); ?></textarea>
                                        <button type="button" class="button button-small sa-copy-draft-btn" data-target="sa-outbox-copy-<?php echo esc_attr( (string) $oid ); ?>">📋 نسخ للواتساب</button>
                                    </div>
                                    <?php if ( ! empty( $products ) ) : ?>
                                        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:8px;">
                                            <?php foreach ( array_slice( $products, 0, 3 ) as $p ) :
                                                $p_img   = (string) ( $p['image'] ?? '' );
                                                $p_title = (string) ( $p['name'] ?? $p['title'] ?? '' );
                                                $p_price = (string) ( $p['price_formatted'] ?? $p['price'] ?? '' );
                                                $p_url   = (string) ( $p['url'] ?? '' );
                                            ?>
                                                <div style="display:flex; align-items:center; gap:6px; border:1px solid #e2e4e7; border-radius:6px; padding:4px 8px; background:#fff; max-width:240px;">
                                                    <?php if ( '' !== $p_img ) : ?>
                                                        <img src="<?php echo esc_url( $p_img ); ?>" alt="" style="width:36px; height:36px; object-fit:cover; border-radius:4px;">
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
                                    <div style="display:flex; flex-direction:column; gap:6px;">
                                        <?php if ( SA_WhatsApp_Outbox::STATUS_DRAFT_READY === $status ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="send_now">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-primary button-small">🚀 إرسال الآن عبر API</button>
                                            </form>
                                        <?php elseif ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_FAILED, SA_WhatsApp_Outbox::STATUS_QUEUED ], true ) ) : ?>
                                            <form method="post" action="<?php echo esc_url( $form_url ); ?>" style="margin:0;">
                                                <?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
                                                <input type="hidden" name="sa_outbox_action" value="retry_now">
                                                <input type="hidden" name="outbox_id" value="<?php echo esc_attr( (string) $oid ); ?>">
                                                <button type="submit" class="button button-secondary button-small">🔁 إعادة المحاولة الآن</button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if ( in_array( $status, [ SA_WhatsApp_Outbox::STATUS_DRAFT_READY, SA_WhatsApp_Outbox::STATUS_QUEUED, SA_WhatsApp_Outbox::STATUS_FAILED ], true ) ) : ?>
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

        <!-- Recent Hybrid Agent Decision Logs -->
        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:16px;">
            <h2 style="margin-top:0;">🧠 سجل قرارات نواة الوكيل الهجين (آخر 30 قراراً)</h2>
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
                            <th>مقتطف الطلب</th>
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
                                <td style="max-width:260px;"><?php echo esc_html( (string) ( $d['request_excerpt'] ?? '' ) ); ?></td>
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
