<?php
/**
 * Smart Advisor - QTM Template Simulator (Sandboxed Multi-Turn Diagnostics)
 *
 * Allows admins to test draft or live templates without modifying any customer
 * cart, order, WooCommerce stock, or live session records.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Simulator {

    public static function run_turn( array $input ) {
        $message       = trim( sanitize_text_field( (string) ( $input['message'] ?? '' ) ) );
        $known_answers = is_array( $input['known_answers'] ?? null ) ? $input['known_answers'] : [];
        $conv_state    = class_exists( 'Service_Conversation_Analyzer' )
            ? Service_Conversation_Analyzer::sanitize_conversation_state( $input['conversation_state'] ?? [] )
            : [];
        $history       = is_array( $input['history'] ?? null ) ? $input['history'] : [];
        $draft_tpl     = is_array( $input['draft_template'] ?? null ) ? $input['draft_template'] : null;

        if ( '' === $message ) {
            return [
                'sandbox_mode'    => true,
                'reply_text'      => 'أدخل رسالة عميل للبدء بالمحاكاة.',
                'diagnostics'     => [ 'warnings' => [ 'الرسالة فارغة.' ] ],
                'updated_answers' => $known_answers,
            ];
        }

        // Prevent cart/order mutation inside simulator turns by passing non-mutating context
        $known_context = [
            'type'       => isset( $input['active_type'] ) ? (string) $input['active_type'] : ( $conv_state['sim_type'] ?? null ),
            'known'      => $known_answers,
            'session_id' => 'sim_' . sanitize_key( (string) ( $input['session_id'] ?? 'sandbox' ) ),
            'wc_context' => is_array( $input['wc_context'] ?? null ) ? $input['wc_context'] : [],
        ];

        $analysis = Service_Conversation_Analyzer::analyze( $message, $history, $known_context, $conv_state );

        // Block cart mutation actions in sandbox mode
        $action   = (string) ( $analysis['action'] ?? 'chitchat' );
        $warnings = [];
        if ( in_array( $action, [ 'plan_cart', 'build_cart' ], true ) ) {
            $warnings[] = 'تم إيقاف تنفيذ تعديل السلة الفعلي لأن المحاكاة تعمل في وضع Sandbox المعزول.';
        }

        $type_slug   = $analysis['type'] ?? null;
        $templates   = Service_Conversation_Analyzer::get_templates();
        $type_def    = ( $draft_tpl && isset( $draft_tpl['critical_questions'] ) )
            ? $draft_tpl
            : ( ( $type_slug && isset( $templates['types'][ $type_slug ] ) ) ? $templates['types'][ $type_slug ] : [] );

        $known_out   = is_array( $analysis['known'] ?? null ) ? $analysis['known'] : [];
        $memory_out  = is_array( $analysis['memory'] ?? null ) ? $analysis['memory'] : [];
        $q_meta      = is_array( $analysis['question_meta'] ?? null ) ? $analysis['question_meta'] : null;

        // Compute skipped questions & reasons for diagnostics
        $skipped = [];
        foreach ( (array) ( $type_def['critical_questions'] ?? [] ) as $q ) {
            $qk = (string) ( $q['key'] ?? '' );
            if ( '' === $qk ) continue;
            if ( array_key_exists( 'enabled', $q ) && ! $q['enabled'] ) {
                $skipped[] = [ 'key' => $qk, 'reason' => 'disabled' ];
            } elseif ( in_array( $qk, (array) ( $memory_out['declined_keys'] ?? [] ), true ) ) {
                $skipped[] = [ 'key' => $qk, 'reason' => 'customer_declined' ];
            } elseif ( isset( $known_out[ $qk ] ) && '' !== (string) $known_out[ $qk ] ) {
                $skipped[] = [ 'key' => $qk, 'reason' => 'already_answered (' . ( $memory_out['answers'][ $qk ]['source'] ?? 'inferred' ) . ')' ];
            } elseif ( ! empty( $q['depends_on'] ) && class_exists( 'SA_QTM_Memory_Layer' ) && ! SA_QTM_Memory_Layer::evaluate_depends_on( $q['depends_on'], $known_out ) ) {
                $skipped[] = [ 'key' => $qk, 'reason' => 'depends_on_not_met' ];
            }
        }

        // Gather simulated product matches safely when action === 'search'
        $sim_products = [];
        if ( 'search' === $action && class_exists( 'Service_Smart_Search' ) && class_exists( 'WooCommerce' ) ) {
            $sim_products = array_slice( Service_Smart_Search::find( $type_slug, $known_out, $message, 5 ), 0, 5 );
        } elseif ( 'search' === $action && ! empty( $known_context['wc_context']['products'] ) ) {
            $sim_products = array_slice( (array) $known_context['wc_context']['products'], 0, 5 );
        }

        $used_cats = class_exists( 'SA_QTM_WooCommerce_Reader' )
            ? SA_QTM_WooCommerce_Reader::prefer_leaf_categories( (array) ( $type_def['category_ids'] ?? [] ) )
            : (array) ( $type_def['category_ids'] ?? [] );

        $used_attrs = [];
        foreach ( (array) ( $type_def['critical_questions'] ?? [] ) as $q ) {
            if ( ! empty( $q['filter_by'] ) ) {
                $used_attrs[] = $q['filter_by'];
            }
        }

        $reply_text = '';
        if ( 'ask' === $action ) {
            $reply_text = (string) ( $analysis['question_text'] ?? '' );
        } elseif ( 'search' === $action ) {
            $reply_text = ! empty( $sim_products )
                ? ( 'محاكاة البحث: تم العثور على ' . count( $sim_products ) . ' منتجات مطابقة.' )
                : 'محاكاة البحث: جاهز للبحث بهذه المعايير في المتجر.';
        } else {
            $reply_text = (string) ( $analysis['reply_text'] ?? '' );
        }

        $next_state = is_array( $analysis['conversation_state'] ?? null ) ? $analysis['conversation_state'] : $conv_state;
        $next_state['sim_type'] = $type_slug;

        return [
            'sandbox_mode'       => true,
            'action'             => $action,
            'reply_text'         => $reply_text,
            'question_text'      => $analysis['question_text'] ?? null,
            'question_meta'      => $q_meta,
            'updated_answers'    => $known_out,
            'active_type'        => $type_slug,
            'conversation_state' => $next_state,
            'diagnostics'        => [
                'detected_intent'    => (string) ( $analysis['intent'] ?? $action ),
                'selected_template'  => $type_slug,
                'answers_with_source'=> $memory_out['answers'] ?? [],
                'declined_keys'      => $memory_out['declined_keys'] ?? [],
                'skipped_questions'  => $skipped,
                'next_question'      => $q_meta ? [
                    'key'    => $q_meta['question_key'] ?? '',
                    'source' => ! empty( $q_meta['is_dynamic'] ) ? 'dynamic' : 'template',
                    'reason' => $q_meta['reason'] ?? 'required_template_question',
                ] : null,
                'used_wc_categories' => $used_cats,
                'used_attributes'    => array_values( array_unique( $used_attrs ) ),
                'simulated_products' => $sim_products,
                'warnings'           => $warnings,
            ],
        ];
    }
}
