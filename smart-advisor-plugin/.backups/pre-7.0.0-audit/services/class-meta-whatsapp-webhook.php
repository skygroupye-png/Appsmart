<?php
/**
 * Smart Advisor - Direct Meta WhatsApp Cloud API bridge (v7.0.0)
 *
 * Features:
 *  - Verified GET challenge & HMAC-SHA256 POST signature verification
 *  - Global & channel-specific plugin kill switches
 *  - Idempotency-Replayed header & independent SA_WhatsApp_Outbox deduplication
 *  - Rich Product Image + CTA Cards, Interactive Buttons/Lists & auto-downgrade fallback
 *  - Hybrid Coexistence delivery: Day Draft / Night Auto + smb_message_echoes tracking
 *  - Delivery status receipt handling (sent -> delivered -> read / failed)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Meta_WhatsApp_Webhook {
    const REST_NAMESPACE = 'smart-advisor/v1';
    const REST_ROUTE     = '/meta-whatsapp/webhook';

    const CRON_HOOK      = 'sa_meta_outbox_retry_cron';

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_schedule' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'cron_dispatch_due_outbox' ] );
        if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 120, 'sa_every_two_minutes', self::CRON_HOOK );
        }
    }

    public static function register_cron_schedule( $schedules ) {
        if ( ! is_array( $schedules ) ) {
            $schedules = [];
        }
        if ( ! isset( $schedules['sa_every_two_minutes'] ) ) {
            $schedules['sa_every_two_minutes'] = [
                'interval' => 120,
                'display'  => 'Every 2 Minutes (Smart Advisor Outbox)',
            ];
        }
        return $schedules;
    }

    public static function cron_dispatch_due_outbox() {
        return self::dispatch_due_outbox( 15 );
    }

    /**
     * Process due QUEUED and retry-eligible FAILED rows from Outbox safely.
     */
    public static function dispatch_due_outbox( $limit = 15 ) {
        if ( ! self::is_webhook_enabled() ) {
            return [
                'skipped'        => true,
                'reason'         => 'webhook_disabled',
                'dispatched'     => 0,
                'sent'           => 0,
                'failed'         => 0,
                'paused_by_echo' => 0,
            ];
        }
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return [
                'skipped'        => true,
                'reason'         => 'outbox_unavailable',
                'dispatched'     => 0,
                'sent'           => 0,
                'failed'         => 0,
                'paused_by_echo' => 0,
            ];
        }

        $rows           = SA_WhatsApp_Outbox::get_due_queued( $limit );
        $dispatched     = 0;
        $sent           = 0;
        $failed         = 0;
        $paused_by_echo = 0;

        foreach ( $rows as $row ) {
            $id        = absint( $row['id'] ?? 0 );
            $recipient = (string) ( $row['recipient_phone'] ?? '' );
            if ( ! $id ) {
                continue;
            }
            if ( '' !== $recipient && SA_WhatsApp_Outbox::is_phone_echo_active( $recipient ) ) {
                $paused_by_echo++;
                continue;
            }
            $dispatched++;
            $res = self::dispatch_outbox_row( $id );
            if ( ! empty( $res['ok'] ) ) {
                $sent++;
            } else {
                $failed++;
            }
        }

        return [
            'skipped'        => false,
            'dispatched'     => $dispatched,
            'sent'           => $sent,
            'failed'         => $failed,
            'paused_by_echo' => $paused_by_echo,
        ];
    }

    public static function register_routes() {
        register_rest_route( self::REST_NAMESPACE, self::REST_ROUTE, [
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'verify' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'receive' ],
                'permission_callback' => '__return_true',
            ],
        ] );
    }

    private static function constant( $name, $default = '' ) {
        return defined( $name ) ? trim( (string) constant( $name ) ) : $default;
    }

    /**
     * Enforce plugin kill-switches so admin toggles immediately govern Cloud API auto-replies.
     */
    public static function is_webhook_enabled() {
        $wa_cfg = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [ 'enabled' => 1, 'meta_webhook_enabled' => 1 ];
        if ( empty( $wa_cfg['enabled'] ) || empty( $wa_cfg['meta_webhook_enabled'] ) ) {
            return false;
        }
        if ( class_exists( 'SA_Customer_Service_Settings' ) ) {
            $cs_cfg = SA_Customer_Service_Settings::get_config();
            if ( empty( $cs_cfg['enabled'] ) ) {
                return false;
            }
        }
        return true;
    }

    public static function verify( $request ) {
        $expected  = self::constant( 'SA_META_WA_VERIFY_TOKEN' );
        $mode      = (string) $request->get_param( 'hub_mode' );
        $token     = (string) $request->get_param( 'hub_verify_token' );
        $challenge = (string) $request->get_param( 'hub_challenge' );
        // WordPress may normalize dotted query keys differently; support Meta's literal names too.
        if ( '' === $mode ) $mode = (string) $request->get_param( 'hub.mode' );
        if ( '' === $token ) $token = (string) $request->get_param( 'hub.verify_token' );
        if ( '' === $challenge ) $challenge = (string) $request->get_param( 'hub.challenge' );

        if ( '' === $expected || 'subscribe' !== $mode || '' === $challenge || ! hash_equals( $expected, $token ) ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Webhook verification failed.' ], 403 );
        }
        return new WP_REST_Response( $challenge, 200, [ 'Content-Type' => 'text/plain; charset=utf-8' ] );
    }

    public static function receive( $request ) {
        $app_secret = self::constant( 'SA_META_WA_APP_SECRET' );
        if ( '' === $app_secret ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Webhook secret is not configured.' ], 503 );
        }
        $raw                = (string) $request->get_body();
        $signature          = (string) $request->get_header( 'X-Hub-Signature-256' );
        $expected_signature = 'sha256=' . hash_hmac( 'sha256', $raw, $app_secret );
        if ( '' === $signature || ! hash_equals( $expected_signature, $signature ) ) {
            return new WP_REST_Response( [ 'ok' => false, 'error' => 'Invalid webhook signature.' ], 403 );
        }

        $payload = json_decode( $raw, true );
        if ( ! is_array( $payload ) || 'whatsapp_business_account' !== ( $payload['object'] ?? '' ) ) {
            return new WP_REST_Response( [ 'ok' => true, 'ignored' => true ], 200 );
        }

        $processed        = 0;
        $statuses_updated = 0;
        $echoes_recorded  = 0;
        $wa_cfg           = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $webhook_enabled  = self::is_webhook_enabled();

        foreach ( (array) ( $payload['entry'] ?? [] ) as $entry ) {
            foreach ( (array) ( $entry['changes'] ?? [] ) as $change ) {
                $value = is_array( $change['value'] ?? null ) ? $change['value'] : [];

                // 1) Process delivery status receipts (sent -> delivered -> read / failed).
                foreach ( (array) ( $value['statuses'] ?? [] ) as $st ) {
                    if ( is_array( $st ) && self::process_status_receipt( $st ) ) {
                        $statuses_updated++;
                    }
                }

                // 2) Process Coexistence phone echoes (merchant sent reply from WhatsApp Business app).
                foreach ( (array) ( $value['smb_message_echoes'] ?? [] ) as $echo ) {
                    if ( is_array( $echo ) && self::process_phone_echo( $echo, $wa_cfg ) ) {
                        $echoes_recorded++;
                    }
                }

                // 3) Process inbound customer messages (only when plugin kill-switches allow).
                if ( ! $webhook_enabled ) {
                    continue;
                }
                foreach ( (array) ( $value['messages'] ?? [] ) as $message ) {
                    if ( ! is_array( $message ) ) {
                        continue;
                    }
                    $result = self::process_message( $message, $value, $wa_cfg );
                    if ( is_wp_error( $result ) ) {
                        return new WP_REST_Response( [ 'ok' => false, 'error' => $result->get_error_code() ], 500 );
                    }
                    $processed++;
                }
            }
        }

        return new WP_REST_Response( [
            'ok'               => true,
            'disabled'         => ! $webhook_enabled,
            'processed'        => $processed,
            'statuses_updated' => $statuses_updated,
            'echoes_recorded'  => $echoes_recorded,
        ], 200 );
    }

    private static function process_status_receipt( array $st ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return false;
        }
        $wamid  = sanitize_text_field( (string) ( $st['id'] ?? '' ) );
        $status = sanitize_key( (string) ( $st['status'] ?? '' ) );
        $ts     = isset( $st['timestamp'] ) ? $st['timestamp'] : null;
        if ( '' === $wamid || '' === $status ) {
            return false;
        }
        $err_summary = '';
        if ( ! empty( $st['errors'][0] ) && is_array( $st['errors'][0] ) ) {
            $ecode = $st['errors'][0]['code'] ?? '';
            $emsg  = $st['errors'][0]['title'] ?? $st['errors'][0]['message'] ?? '';
            $err_summary = trim( ( '' !== (string) $ecode ? "[{$ecode}] " : '' ) . (string) $emsg );
        }
        return SA_WhatsApp_Outbox::apply_status_webhook( $wamid, $status, $ts, $err_summary );
    }

    private static function process_phone_echo( array $echo, array $wa_cfg ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return false;
        }
        $recipient = preg_replace( '/[^0-9]/', '', (string) ( $echo['to'] ?? $echo['recipient'] ?? '' ) );
        $echo_id   = sanitize_text_field( (string) ( $echo['id'] ?? '' ) );
        if ( '' === $recipient ) {
            return false;
        }
        $cooldown_min = max( 1, min( 120, absint( $wa_cfg['meta_phone_echo_cooldown_min'] ?? 15 ) ) );
        $res = SA_WhatsApp_Outbox::mark_phone_echo( $recipient, $echo_id, 30, $cooldown_min * 60 );

        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_phone_echo',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'coexistence_echo',
                'error_code'        => '',
                'short_description' => 'تم رصد رد التاجر من الهاتف وإغلاق ' . (int) $res['closed_count'] . ' مسودة تلقائياً',
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'smb_message_echoes', 'outbox_closed_' . (int) $res['closed_count'] ],
            ] );
        }
        return true;
    }

    private static function process_message( array $message, array $value, array $wa_cfg ) {
        $id   = sanitize_text_field( (string) ( $message['id'] ?? '' ) );
        $from = preg_replace( '/[^0-9]/', '', (string) ( $message['from'] ?? '' ) );
        $type = sanitize_key( (string) ( $message['type'] ?? '' ) );
        if ( '' === $id || '' === $from ) {
            return new WP_Error( 'sa_meta_missing_identity' );
        }

        // Extra echo guard: never reply if inbound sender matches configured business phone.
        $biz_phone = preg_replace( '/[^0-9]/', '', (string) ( $wa_cfg['whatsapp_number'] ?? '' ) );
        if ( '' !== $biz_phone && $from === $biz_phone ) {
            return true;
        }

        // Track 24-hour customer service window timestamp.
        self::touch_customer_window( $from );

        $interactive_reply_id = '';
        $body = '';
        if ( 'text' === $type ) {
            $body = (string) ( $message['text']['body'] ?? '' );
        } elseif ( 'button' === $type ) {
            $body = (string) ( $message['button']['text'] ?? '' );
        } elseif ( 'interactive' === $type ) {
            $interactive = is_array( $message['interactive'] ?? null ) ? $message['interactive'] : [];
            if ( ! empty( $interactive['button_reply'] ) ) {
                $body = (string) ( $interactive['button_reply']['title'] ?? $interactive['button_reply']['id'] ?? '' );
                $interactive_reply_id = sanitize_text_field( (string) ( $interactive['button_reply']['id'] ?? '' ) );
            } elseif ( ! empty( $interactive['list_reply'] ) ) {
                $body = (string) ( $interactive['list_reply']['title'] ?? $interactive['list_reply']['id'] ?? '' );
                $interactive_reply_id = sanitize_text_field( (string) ( $interactive['list_reply']['id'] ?? '' ) );
            }
        } elseif ( in_array( $type, [ 'image', 'document', 'video', 'audio' ], true ) ) {
            $body = trim( (string) ( $message[ $type ]['caption'] ?? '' ) );
            if ( '' === $body ) {
                return self::handle_captionless_media( $id, $from, $type, $wa_cfg );
            }
        } else {
            return true;
        }

        if ( '' === trim( $body ) ) {
            return true;
        }

        $internal = new WP_REST_Request( 'POST', '/' . self::REST_NAMESPACE . '/whatsapp/reply' );
        $internal->set_param( 'provider', 'whatsapp_cloud' );
        $internal->set_param( 'message_id', $id );
        $internal->set_param( 'sender', $from );
        $internal->set_param( 'phone', $from );
        $internal->set_param( 'message', $body );
        $internal->set_param( 'channel', 'whatsapp' );
        if ( '' !== $interactive_reply_id ) {
            $internal->set_param( 'interactive_reply_id', $interactive_reply_id );
        }

        $reply_response = SA_WhatsApp_Reply::handle( $internal );
        if ( is_wp_error( $reply_response ) ) {
            return $reply_response;
        }

        // Strict replay guard: inspect Idempotency-Replayed header even if body had legacy fields.
        if ( self::is_replayed_response( $reply_response ) ) {
            return true;
        }

        $data = is_object( $reply_response ) && method_exists( $reply_response, 'get_data' ) ? $reply_response->get_data() : [];
        if ( ! is_array( $data ) ) {
            return new WP_Error( 'sa_meta_invalid_reply_payload' );
        }
        if ( ! empty( $data['skip_reply'] ) || ! empty( $data['skip_resend'] ) ) {
            return true;
        }

        $reply = (string) ( $data['reply'] ?? '' );
        if ( '' === trim( $reply ) ) {
            $reply = (string) ( $data['suggested_reply'] ?? '' );
        }
        $products      = ! empty( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : ( ! empty( $data['alternatives'] ) && is_array( $data['alternatives'] ) ? $data['alternatives'] : [] );
        $category_card = is_array( $data['category_card'] ?? null ) ? $data['category_card'] : null;

        if ( '' === trim( $reply ) && empty( $products ) && empty( $category_card ) ) {
            return true;
        }

        return self::queue_and_maybe_deliver( $id, $from, $reply, $data, $wa_cfg );
    }

    /**
     * Handle customer sending an image/document/audio without caption instead of dropping silently.
     */
    private static function handle_captionless_media( $msg_id, $from, $media_type, array $wa_cfg ) {
        $sender_hash  = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $from ) : hash( 'sha256', $from );
        $throttle_key = 'sa_wa_media_ack_' . substr( $sender_hash, 0, 32 );
        if ( function_exists( 'get_transient' ) && get_transient( $throttle_key ) ) {
            return true;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( $throttle_key, 1, 90 );
        }

        if ( class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_media_inbound',
                'method'            => 'POST',
                'path'              => '/wp-json/smart-advisor/v1/meta-whatsapp/webhook',
                'http_status'       => 200,
                'auth_state'        => 'HMAC_VERIFIED',
                'stage'             => 'captionless_media',
                'error_code'        => 'media_without_caption',
                'short_description' => 'استلام مرفق (' . $media_type . ') بدون نص وإرسال طلب توضيح لطيف',
                'outcome'           => 'SUCCESS',
                'steps'             => [ 'media_' . $media_type, 'clarification_queued' ],
            ] );
        }

        $clarify = 'أهلاً بك! استلمنا المرفق بنجاح. فضلاً اكتب اسم المنتج أو التفاصيل التي تبحث عنها لنزودك بالسعر والخيارات المتاحة فوراً.';
        return self::queue_and_maybe_deliver( $msg_id, $from, $clarify, [ 'intent' => 'MEDIA_CLARIFICATION' ], $wa_cfg );
    }

    /**
     * Build both Cloud API rich payloads & Manual Phone Output Guard text, enqueue in Outbox, and dispatch if mode is auto_api.
     */
    private static function queue_and_maybe_deliver( $inbound_id, $from, $reply, array $data, array $wa_cfg ) {
        $effective_mode = class_exists( 'SA_WhatsApp_Settings' )
            ? SA_WhatsApp_Settings::resolve_effective_delivery_mode( $wa_cfg )
            : 'auto_api';

        // If merchant replied manually from phone recently, pause auto-send and save as FREE DRAFT instead.
        $echo_paused = class_exists( 'SA_WhatsApp_Outbox' ) && SA_WhatsApp_Outbox::is_phone_echo_active( $from );
        if ( $echo_paused ) {
            $effective_mode = SA_WhatsApp_Outbox::MODE_DRAFT_ONLY;
        }

        $products           = ! empty( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : ( ! empty( $data['alternatives'] ) && is_array( $data['alternatives'] ) ? $data['alternatives'] : [] );
        $category_card      = is_array( $data['category_card'] ?? null ) ? $data['category_card'] : null;
        $interactive        = is_array( $data['whatsapp_interactive'] ?? null ) ? $data['whatsapp_interactive'] : null;
        $send_product_cards = array_key_exists( 'meta_send_product_cards', $wa_cfg ) ? ! empty( $wa_cfg['meta_send_product_cards'] ) : true;
        $store_name         = (string) ( $data['store_name'] ?? ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '' ) );

        $cloud_messages = class_exists( 'SA_WhatsApp_Card_Builder' )
            ? SA_WhatsApp_Card_Builder::build_cloud_api_messages( $from, $reply, $data, [
                'store_name'         => $store_name,
                'send_product_cards' => $send_product_cards,
            ] )
            : [ [ 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $from, 'type' => 'text', 'text' => [ 'preview_url' => true, 'body' => $reply ] ] ];

        $manual_text = class_exists( 'SA_WhatsApp_Card_Builder' )
            ? SA_WhatsApp_Card_Builder::format_for_manual_app( $reply, $interactive, $products, $category_card )
            : $reply;

        $primary_type = (string) ( $cloud_messages[0]['type'] ?? 'text' );
        if ( ! empty( $products ) && $send_product_cards ) {
            $primary_type = 'product_cards';
        } elseif ( $category_card && $send_product_cards ) {
            $primary_type = 'category_card';
        }

        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            // Emergency fallback if Outbox service is unavailable.
            if ( 'draft_only' === $effective_mode ) {
                return true;
            }
            $dispatch = self::send_graph_messages( $cloud_messages );
            return ! empty( $dispatch['ok'] ) ? true : new WP_Error( 'sa_meta_graph_rejected', (string) ( $dispatch['error'] ?? 'Meta Graph API rejected the message.' ) );
        }

        $is_draft = ( SA_WhatsApp_Outbox::MODE_DRAFT_ONLY === $effective_mode );
        $enq = SA_WhatsApp_Outbox::enqueue( [
            'provider'           => 'whatsapp_cloud',
            'inbound_message_id' => $inbound_id,
            'recipient_phone'    => $from,
            'delivery_mode'      => $effective_mode,
            'message_type'       => $primary_type,
            'reply_text'         => $manual_text,
            'status'             => $is_draft ? SA_WhatsApp_Outbox::STATUS_DRAFT_READY : SA_WhatsApp_Outbox::STATUS_QUEUED,
            'payload'            => [
                'cloud_messages' => $cloud_messages,
                'manual_text'    => $manual_text,
                'raw_reply'      => $reply,
                'products'       => array_slice( $products, 0, 3 ),
                'category_card'  => $category_card,
                'intent'         => (string) ( $data['intent'] ?? '' ),
                'echo_paused'    => $echo_paused,
            ],
        ] );

        if ( 'db_error' === $enq['outcome'] || empty( $enq['id'] ) ) {
            return new WP_Error( 'sa_outbox_db_error' );
        }

        if ( 'existing' === $enq['outcome'] ) {
            $cur_status = (string) ( $enq['row']['status'] ?? '' );
            if ( in_array( $cur_status, [
                SA_WhatsApp_Outbox::STATUS_SENT,
                SA_WhatsApp_Outbox::STATUS_DELIVERED,
                SA_WhatsApp_Outbox::STATUS_READ,
                SA_WhatsApp_Outbox::STATUS_SENDING,
                SA_WhatsApp_Outbox::STATUS_SENT_VIA_PHONE_ECHO,
                SA_WhatsApp_Outbox::STATUS_SUPERSEDED_BY_PHONE,
                SA_WhatsApp_Outbox::STATUS_DRAFT_READY,
            ], true ) ) {
                return true;
            }
        }

        if ( $is_draft ) {
            return true;
        }

        $send_res = self::dispatch_outbox_row( (int) $enq['id'] );
        // Outbox owns retries once queued safely; return true to Meta so batch webhooks don't replay other messages.
        if ( empty( $send_res['ok'] ) && class_exists( 'SA_Diagnostic_Logger' ) ) {
            SA_Diagnostic_Logger::log_event( [
                'operation'         => 'wp_meta_outbox_send',
                'method'            => 'POST',
                'path'              => 'graph.facebook.com/messages',
                'http_status'       => (int) ( $send_res['http_status'] ?? 500 ),
                'auth_state'        => 'BEARER_TOKEN',
                'stage'             => 'outbox_dispatch',
                'error_code'        => (string) ( $send_res['error_code'] ?? 'graph_send_failed' ),
                'short_description' => (string) ( $send_res['error'] ?? 'فشل إرسال الرد عبر Meta Cloud API' ),
                'outcome'           => 'FAILED',
                'steps'             => [ 'outbox_claimed', 'graph_api_failed' ],
            ] );
        }
        return true;
    }

    /**
     * Claim and deliver a single Outbox row via Meta Cloud API (also callable from Admin "Send Now" or cron retry).
     *
     * @param int  $outbox_id
     * @param bool $allow_draft True ONLY for explicit Admin "Send Now" to transition DRAFT_READY -> SENDING atomically.
     */
    public static function dispatch_outbox_row( $outbox_id, $allow_draft = false ) {
        if ( ! class_exists( 'SA_WhatsApp_Outbox' ) ) {
            return [ 'ok' => false, 'error_code' => 'outbox_unavailable', 'error' => 'Outbox service unavailable.' ];
        }
        $claim = SA_WhatsApp_Outbox::claim_for_send( $outbox_id, (bool) $allow_draft );
        if ( empty( $claim['claimed'] ) || empty( $claim['row'] ) ) {
            return [ 'ok' => false, 'error_code' => (string) ( $claim['reason'] ?? 'not_claimed' ), 'error' => 'الرسالة قيد الإرسال بالفعل أو تمت معالجتها مسبقاً.' ];
        }

        $row          = $claim['row'];
        $owner_token  = (string) $claim['owner_token'];
        $decoded      = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
        $cloud_msgs   = is_array( $decoded['cloud_messages'] ?? null ) ? $decoded['cloud_messages'] : [];
        $recipient    = (string) ( $row['recipient_phone'] ?? '' );

        if ( empty( $cloud_msgs ) && '' !== trim( (string) ( $row['reply_text'] ?? '' ) ) ) {
            $cloud_msgs = [
                class_exists( 'SA_WhatsApp_Card_Builder' )
                    ? SA_WhatsApp_Card_Builder::text_payload( $recipient, (string) $row['reply_text'] )
                    : [ 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $recipient, 'type' => 'text', 'text' => [ 'preview_url' => true, 'body' => (string) $row['reply_text'] ] ],
            ];
        }

        $res = self::send_graph_messages( $cloud_msgs );
        if ( ! empty( $res['ok'] ) ) {
            SA_WhatsApp_Outbox::mark_sent( (int) $row['id'], $owner_token, (string) ( $res['primary_wamid'] ?? '' ), (int) ( $res['http_status'] ?? 200 ) );
            return $res;
        }

        $attempt = max( 1, (int) ( $row['attempt_count'] ?? 1 ) );
        $backoff = min( 900, 60 * (int) pow( 2, min( 4, $attempt - 1 ) ) );
        SA_WhatsApp_Outbox::mark_failed(
            (int) $row['id'],
            $owner_token,
            (string) ( $res['error'] ?? 'Graph API send failed' ),
            isset( $res['http_status'] ) ? (int) $res['http_status'] : null,
            $backoff
        );
        return $res;
    }

    /**
     * Post one or more Graph API message payloads with automatic media/card fallback on rejection.
     */
    private static function send_graph_messages( array $messages ) {
        if ( empty( $messages ) ) {
            return [ 'ok' => false, 'http_status' => 400, 'error_code' => 'empty_messages', 'error' => 'No messages to send.' ];
        }

        $wamids      = [];
        $last_status = 200;
        foreach ( $messages as $msg_payload ) {
            $res = self::post_graph_message( $msg_payload );
            $last_status = (int) ( $res['http_status'] ?? 500 );

            // If Meta rejects an image header / interactive card (e.g. unreachable image URL), gracefully downgrade to text/link.
            if ( empty( $res['ok'] ) && class_exists( 'SA_WhatsApp_Card_Builder' ) ) {
                $downgraded = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $msg_payload );
                if ( is_array( $downgraded ) ) {
                    $retry_res = self::post_graph_message( $downgraded );
                    // One second step downgrade if removing image header wasn't enough.
                    if ( empty( $retry_res['ok'] ) && 'text' !== ( $downgraded['type'] ?? '' ) ) {
                        $plain_downgraded = SA_WhatsApp_Card_Builder::downgrade_failed_card_payload( $downgraded );
                        if ( is_array( $plain_downgraded ) ) {
                            $retry_res = self::post_graph_message( $plain_downgraded );
                        }
                    }
                    if ( ! empty( $retry_res['ok'] ) ) {
                        $res = $retry_res;
                        $last_status = (int) ( $retry_res['http_status'] ?? 200 );
                    }
                }
            }

            if ( empty( $res['ok'] ) ) {
                // Only fail the whole dispatch if no messages have succeeded yet.
                if ( empty( $wamids ) ) {
                    return $res;
                }
                break;
            }
            if ( ! empty( $res['wamid'] ) ) {
                $wamids[] = (string) $res['wamid'];
            }
        }

        return [
            'ok'            => true,
            'http_status'   => $last_status,
            'primary_wamid' => $wamids[0] ?? '',
            'wamids'        => $wamids,
        ];
    }

    private static function post_graph_message( array $body_payload ) {
        $token    = self::constant( 'SA_META_WA_ACCESS_TOKEN' );
        $phone_id = self::constant( 'SA_META_WA_PHONE_NUMBER_ID' );
        $version  = self::constant( 'SA_META_WA_GRAPH_VERSION', 'v23.0' );
        if ( '' === $token || '' === $phone_id || ! preg_match( '/^v[0-9]+\.[0-9]+$/', $version ) ) {
            return [ 'ok' => false, 'http_status' => 503, 'error_code' => 'sa_meta_send_not_configured', 'error' => 'Meta API constants not configured.' ];
        }

        $url = 'https://graph.facebook.com/' . $version . '/' . rawurlencode( $phone_id ) . '/messages';
        $response = wp_remote_post( $url, [
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $body_payload ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [
                'ok'          => false,
                'http_status' => 502,
                'error_code'  => 'sa_meta_graph_transport_error',
                'error'       => $response->get_error_message(),
            ];
        }

        $status   = (int) wp_remote_retrieve_response_code( $response );
        $raw_body = (string) wp_remote_retrieve_body( $response );
        $decoded  = json_decode( $raw_body, true );

        if ( $status < 200 || $status >= 300 ) {
            $g_code = $decoded['error']['code'] ?? $status;
            $g_sub  = $decoded['error']['error_subcode'] ?? '';
            $g_msg  = $decoded['error']['message'] ?? 'Meta Graph API rejected the message.';
            $full_err = trim( "Graph {$g_code}" . ( '' !== (string) $g_sub ? ".{$g_sub}" : '' ) . ": {$g_msg}" );
            return [
                'ok'          => false,
                'http_status' => $status,
                'error_code'  => 'sa_meta_graph_rejected_' . sanitize_key( (string) $g_code ),
                'error'       => $full_err,
            ];
        }

        $wamid = '';
        if ( ! empty( $decoded['messages'][0]['id'] ) ) {
            $wamid = sanitize_text_field( (string) $decoded['messages'][0]['id'] );
        }

        return [
            'ok'          => true,
            'http_status' => $status,
            'wamid'       => $wamid,
        ];
    }

    private static function is_replayed_response( $reply_response ) {
        if ( ! is_object( $reply_response ) || ! method_exists( $reply_response, 'get_headers' ) ) {
            return false;
        }
        $headers = (array) $reply_response->get_headers();
        foreach ( $headers as $k => $v ) {
            if ( 'idempotency-replayed' === strtolower( (string) $k ) && 'true' === strtolower( trim( (string) $v ) ) ) {
                return true;
            }
        }
        return false;
    }

    private static function touch_customer_window( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        if ( '' === $digits || ! function_exists( 'set_transient' ) ) {
            return;
        }
        $hash = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $digits ) : hash( 'sha256', $digits );
        set_transient( 'sa_wa_last_inbound_' . substr( $hash, 0, 32 ), time(), 48 * 3600 );
    }

    public static function is_within_24h_window( $phone ) {
        $digits = preg_replace( '/[^0-9]/', '', (string) $phone );
        if ( '' === $digits || ! function_exists( 'get_transient' ) ) {
            return false;
        }
        $hash = class_exists( 'SA_WhatsApp_Outbox' ) ? SA_WhatsApp_Outbox::hash_sender( $digits ) : hash( 'sha256', $digits );
        $ts   = get_transient( 'sa_wa_last_inbound_' . substr( $hash, 0, 32 ) );
        return is_numeric( $ts ) && ( time() - (int) $ts ) <= 86400;
    }
}
