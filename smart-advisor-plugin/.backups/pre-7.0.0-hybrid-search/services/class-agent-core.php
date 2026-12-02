<?php
/**
 * Smart Advisor - Hybrid Agent Core & Safe Prompt Router (v7.0.0)
 *
 * Central orchestrator that executes AFTER noise filtering & Inbox idempotency:
 *  1) Checks active pending approvals (Permission Guard preparation for Cart/Orders)
 *  2) Applies zero-latency deterministic guards for clear intents (Handoff, Offers, Compare, Cart, Orders, Policy)
 *  3) Uses Core_Gemini (NewAPI -> Ollama -> Gemini) with strict JSON Tool Selection & Safe-Reply rules
 *  4) Falls back deterministically to local Arabic heuristics on LLM failure/circuit-open
 *  5) Records structured audit traces in SA_Agent_Store
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Agent_Core {

    const INTENT_PENDING_CONFIRM  = 'pending_confirm';
    const INTENT_PENDING_REJECT   = 'pending_reject';
    const INTENT_PRODUCT_SEARCH   = 'product_search';
    const INTENT_COMPARE_PRODUCTS = 'compare_products';
    const INTENT_OFFERS           = 'offers';
    const INTENT_CUSTOMER_SERVICE = 'customer_service';
    const INTENT_HANDOFF          = 'handoff';
    const INTENT_CART_ADD         = 'cart_add';
    const INTENT_ORDER_LOOKUP     = 'order_lookup';
    const INTENT_GREETING         = 'greeting';
    const INTENT_CLARIFY          = 'clarify';

    const TOOL_NONE             = 'none';
    const TOOL_APPROVAL_GUARD   = 'approval_guard';
    const TOOL_SMART_SEARCH     = 'smart_search';
    const TOOL_CATEGORY_PIPELINE = 'category_pipeline';
    const TOOL_COMPARE_PRODUCTS = 'compare_products';
    const TOOL_OFFERS           = 'offers_tool';
    const TOOL_CUSTOMER_SERVICE = 'customer_service_tool';
    const TOOL_CART             = 'cart_tool';
    const TOOL_ORDER            = 'order_tool';

    public static function allowed_intents() {
        return [
            self::INTENT_PENDING_CONFIRM,
            self::INTENT_PENDING_REJECT,
            self::INTENT_PRODUCT_SEARCH,
            self::INTENT_COMPARE_PRODUCTS,
            self::INTENT_OFFERS,
            self::INTENT_CUSTOMER_SERVICE,
            self::INTENT_HANDOFF,
            self::INTENT_CART_ADD,
            self::INTENT_ORDER_LOOKUP,
            self::INTENT_GREETING,
            self::INTENT_CLARIFY,
        ];
    }

    public static function allowed_tools() {
        return [
            self::TOOL_NONE,
            self::TOOL_APPROVAL_GUARD,
            self::TOOL_SMART_SEARCH,
            self::TOOL_CATEGORY_PIPELINE,
            self::TOOL_COMPARE_PRODUCTS,
            self::TOOL_OFFERS,
            self::TOOL_CUSTOMER_SERVICE,
            self::TOOL_CART,
            self::TOOL_ORDER,
        ];
    }

    /**
     * Plan a single customer turn using Hybrid Routing (Guards -> Core_Gemini JSON -> Local Fallback).
     *
     * @param array $input
     * @return array
     */
    public static function plan_turn( array $input ) {
        $start_ms    = (int) round( microtime( true ) * 1000 );
        $message     = trim( (string) ( $input['message'] ?? '' ) );
        $sender_hash = trim( (string) ( $input['sender_hash'] ?? '' ) );
        $history     = is_array( $input['history'] ?? null ) ? $input['history'] : [];
        $active_ctx  = is_array( $input['active_context'] ?? null ) ? $input['active_context'] : [];
        $known_ctx   = is_array( $input['known_context'] ?? null ) ? $input['known_context'] : [];
        $conv_state  = is_array( $input['conversation_state'] ?? null ) ? $input['conversation_state'] : [];
        $trace_id    = trim( (string) ( $input['trace_id'] ?? '' ) ) ?: self::generate_trace_id();
        $allow_llm   = array_key_exists( 'allow_llm', $input ) ? ! empty( $input['allow_llm'] ) : true;
        $is_group    = ! empty( $input['is_group'] );

        // 1) Active Pending Action Gate (must run before any AI routing)
        if ( '' !== $sender_hash && class_exists( 'SA_Agent_Store' ) ) {
            $pending = SA_Agent_Store::get_active_pending_action( $sender_hash );
            if ( is_array( $pending ) ) {
                $decision = self::detect_pending_decision( $message );
                if ( '' !== $decision ) {
                    $intent = ( 'approve' === $decision ) ? self::INTENT_PENDING_CONFIRM : self::INTENT_PENDING_REJECT;
                    return self::finalize_plan( [
                        'trace_id'          => $trace_id,
                        'intent'            => $intent,
                        'tool'              => self::TOOL_APPROVAL_GUARD,
                        'requires_approval' => true,
                        'pending_action'    => $pending,
                        'pending_decision'  => $decision,
                        'confidence'        => 1.0,
                        'engine_used'       => 'local_guard',
                        'source'            => 'pending_guard',
                    ], $start_ms );
                }
            }
        }

        // 2) Deterministic Fast-Path Rules (zero latency & zero token cost for clear intents)
        $deterministic = self::detect_deterministic_intent( $message, $active_ctx, $known_ctx, $conv_state, $is_group );
        if ( is_array( $deterministic ) ) {
            $deterministic['trace_id'] = $trace_id;
            return self::finalize_plan( $deterministic, $start_ms );
        }

        // 3) Hybrid LLM Router via Core_Gemini (NewAPI -> Ollama -> Gemini)
        if ( $allow_llm && class_exists( 'Core_Gemini' ) ) {
            $system_prompt = self::build_agent_system_prompt( $active_ctx, $known_ctx, $conv_state );
            $llm_messages  = self::build_llm_messages( $history, $message );
            $raw           = Core_Gemini::chat( $llm_messages, $system_prompt );
            $gem_trace     = method_exists( 'Core_Gemini', 'get_last_trace' ) ? Core_Gemini::get_last_trace() : [];

            if ( is_string( $raw ) && ! is_wp_error( $raw ) ) {
                $parsed = self::parse_json_response( $raw );
                if ( is_array( $parsed ) ) {
                    $validated = self::validate_llm_plan( $parsed, $message, $gem_trace, $trace_id, $is_group );
                    if ( is_array( $validated ) ) {
                        return self::finalize_plan( $validated, $start_ms );
                    }
                }
            }

            // LLM failed / circuit open / malformed JSON -> Seamless local fallback
            $fb = self::local_classify_fallback( $message, $active_ctx, $known_ctx, true, $trace_id );
            return self::finalize_plan( $fb, $start_ms );
        }

        // 4) Local-only fallback when LLM router disabled
        $local = self::local_classify_fallback( $message, $active_ctx, $known_ctx, false, $trace_id );
        return self::finalize_plan( $local, $start_ms );
    }

    /**
     * Detect approve/reject confirmation phrases for active pending actions.
     */
    public static function detect_pending_decision( $message ) {
        $norm = self::normalize_ar( $message );
        $len  = self::utf8_len( $norm );
        if ( '' === $norm || $len > 45 ) {
            return '';
        }

        $approve_words = [
            'نعم', 'ايوه', 'ايوا', 'موافق', 'اكيد', 'اكد', 'تاكيد', 'اعتمد', 'نفذ', 'تم', 'ممتاز',
            'yes', 'ok', 'okay', 'confirm', 'approve', '1',
        ];
        foreach ( $approve_words as $w ) {
            if ( $norm === self::normalize_ar( $w ) ) {
                return 'approve';
            }
        }
        if ( preg_match( '/^(?:نعم|ايوه|ايوا|موافق|اكيد|اكد|اعتمد)\s+(?:موافق|اكد|تاكيد|اعتمد|تم|اضف|نفذ|ارسل|اكمل|الطلب|السله|السلة)$/u', $norm ) ) {
            return 'approve';
        }

        $reject_words = [
            'لا', 'لالا', 'الغاء', 'الغي', 'الغيها', 'تراجع', 'ارفض', 'رفض', 'بلاش', 'ما ابغى', 'ما اريد',
            'no', 'cancel', 'reject', 'stop', '2',
        ];
        foreach ( $reject_words as $w ) {
            if ( $norm === self::normalize_ar( $w ) ) {
                return 'reject';
            }
        }
        return '';
    }

    /**
     * Fast deterministic intent classifier for unambiguous requests.
     */
    private static function detect_deterministic_intent( $message, array $active_ctx, array $known_ctx, array $conv_state, $is_group ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return [
                'intent'      => self::INTENT_CLARIFY,
                'tool'        => self::TOOL_NONE,
                'confidence'  => 1.0,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
                'safe_reply'  => 'أهلاً بك! كيف يمكنني مساعدتك اليوم؟ يمكنك كتابة اسم المنتج أو القسم المطلوب.',
            ];
        }

        // Handoff to human support (MSA + Gulf/Egyptian/Levantine/Yemeni dialects)
        if ( preg_match( '/(?:اريد موظف|ابغى موظف|ابغي موظف|ابي موظف|اشتي موظف|بدي موظف|عايز موظف|اكلم موظف|كلمني موظف|تحويل لموظف|حولني لموظف|موظف خدمه|موظف خدمة|تحدث مع شخص|التحدث مع موظف|خدمه العملاء|خدمة العملاء|دعم بشري|مندوب المبيعات|اريد تقديم شكوى|تقديم شكوى|شكوى)/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_HANDOFF,
                'tool'        => self::TOOL_CUSTOMER_SERVICE,
                'confidence'  => 0.98,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Product comparison (MSA + dialects)
        if ( preg_match( '/(?:قارن|مقارنه|مقارنة|الفرق بين|وش الفرق|ايش الفرق|شو الفرق|ايه الفرق|ما الفرق|ايهما افضل|أيهما أفضل|اي واحد افضل|ايهم افضل|ايش الاحسن|وش الاحسن|compare)/u', $norm ) ) {
            return [
                'intent'       => self::INTENT_COMPARE_PRODUCTS,
                'tool'         => self::TOOL_COMPARE_PRODUCTS,
                'search_query' => $message,
                'confidence'   => 0.95,
                'engine_used'  => 'local_guard',
                'source'       => 'deterministic_rule',
            ];
        }

        // Offers & discounts
        if ( preg_match( '/(?:عروض|خصومات|تخفيضات|التخفيض|الخصم|فيه خصم|عندكم خصم|عرض خاص|sale|discount|offers?)/u', $norm )
            || preg_match( '/(?:^|\s)(?:ال)?عرض(?:\s|[؟?!.,]|$)/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_OFFERS,
                'tool'        => self::TOOL_OFFERS,
                'confidence'  => 0.95,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Sensitive Cart Action (requires customer confirmation & blocked in groups)
        if ( preg_match( '/(?:اضف.{0,18}للسله|اضف.{0,18}للسلة|اضف.{0,18}الى السله|اضف.{0,18}الي السلة|حط.{0,14}في السله|حط.{0,14}في السلة|اعمل سله|اعمل سلة|اريد شراء|اريد طلب|اطلب.{0,12}هذا|احجز لي|سله المشتريات|سلة المشتريات|add to cart)/u', $norm ) ) {
            return [
                'intent'            => self::INTENT_CART_ADD,
                'tool'              => self::TOOL_CART,
                'search_query'      => $message,
                'requires_approval' => true,
                'confidence'        => 0.92,
                'engine_used'       => 'local_guard',
                'source'            => 'deterministic_rule',
                'safe_reply'        => $is_group ? 'لحماية حسابك، لا يمكن إدارة السلة داخل المجموعات. تواصل معي في محادثة خاصة.' : '',
            ];
        }

        // Sensitive Order Tracking (requires verified identity)
        if ( preg_match( '/(?:تتبع طلب|تتبع الطلب|حاله طلبي|حالة طلبي|حاله الطلب|حالة الطلب|وين طلبي|اين طلبي|طلبي رقم|order status|track order)/u', $norm ) ) {
            return [
                'intent'            => self::INTENT_ORDER_LOOKUP,
                'tool'              => self::TOOL_ORDER,
                'search_query'      => $message,
                'requires_approval' => true,
                'confidence'        => 0.94,
                'engine_used'       => 'local_guard',
                'source'            => 'deterministic_rule',
                'safe_reply'        => $is_group ? 'لحماية خصوصيتك، لا يمكن عرض تفاصيل الطلبات في المجموعات. راسلني في محادثة خاصة.' : '',
            ];
        }

        // Short greeting (MSA + Arabic dialects, including compound greetings like "هلا والله صباح النور")
        $greet_atom = '(?:السلام عليكم ورحمه الله وبركاته|السلام عليكم ورحمه الله|السلام عليكم|وعليكم السلام|مرحبا بكم|مرحبا|اهلا وسهلا|اهلا|اهلين|مراحب|هلا والله|يا هلا|هلا|حيالله|الله يسعدك|صباح الخير|صباح النور|صبحكم الله بالخير|مساء الخير|مساء النور|مساكم الله بالخير|كيف الحال|كيف حالك|شلونك|ازيك|عامل ايه|هاي|سلام|hi|hello)';
        if ( self::utf8_len( $norm ) <= 50 && preg_match( '/^' . $greet_atom . '(?:\s+' . $greet_atom . ')?$/u', $norm ) ) {
            return [
                'intent'      => self::INTENT_GREETING,
                'tool'        => self::TOOL_NONE,
                'confidence'  => 0.98,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        // Customer Service policies (shipping, returns, currency, store address)
        if ( class_exists( 'SA_Customer_Service_Composer' ) && SA_Customer_Service_Composer::is_service_turn( $message ) ) {
            return [
                'intent'      => self::INTENT_CUSTOMER_SERVICE,
                'tool'        => self::TOOL_CUSTOMER_SERVICE,
                'confidence'  => 0.92,
                'engine_used' => 'local_guard',
                'source'      => 'deterministic_rule',
            ];
        }

        return null;
    }

    /**
     * Build strict JSON prompt for Hybrid Agent Tool Routing.
     */
    public static function build_agent_system_prompt( array $active_ctx = [], array $known_ctx = [], array $conv_state = [] ) {
        $store_name = function_exists( 'get_bloginfo' ) ? sanitize_text_field( (string) get_bloginfo( 'name' ) ) : 'المتجر';
        $currency   = function_exists( 'get_woocommerce_currency' ) ? trim( (string) get_woocommerce_currency() ) : '';
        $ctx_type   = sanitize_text_field( (string) ( $active_ctx['product_type'] ?? $known_ctx['type'] ?? '' ) );
        $has_last   = ! empty( $active_ctx['last_product_ids'] ) || ! empty( $conv_state['last_product_ids'] );

        $ctx_hint = "اسم المتجر: {$store_name}";
        if ( '' !== $currency ) {
            $ctx_hint .= " | العملة المعتمدة: {$currency}";
        }
        if ( '' !== $ctx_type ) {
            $ctx_hint .= " | سياق التصنيف الحالي: {$ctx_type}";
        }
        if ( $has_last ) {
            $ctx_hint .= " | يوجد منتجات معروضة سابقاً في المحادثة";
        }

        return <<<PROMPT
أنت نواة التوجيه الذكي (Agent Core) لمتجر WooCommerce عربي. مهمتك فهم نية العميل واختيار الأداة المناسبة بدقة بدون اختلاق أي معلومات.

سياق المتجر والجلسة:
{$ctx_hint}

الأدوات المتاحة:
- smart_search: البحث عن منتجات في المتجر حسب الاسم أو الحاجة أو المواصفات أو الميزانية.
- category_pipeline: تصفح أقسام/تصنيفات المتجر أو التصفية داخل قسم.
- compare_products: مقارنة المنتجات المعروضة أو منتجات محددة.
- offers_tool: عرض التخفيضات والعروض الحقيقية المتاحة.
- customer_service_tool: سياسات الشحن، التوصيل، الاسترجاع، الفروع، وطرق الدفع أو تحويل لموظف.
- cart_tool: طلب إضافة منتج للسلة أو تجهيز سلة شراء (يتطلب موافقة العميل).
- order_tool: الاستعلام عن حالة طلب مسجل (يتطلب تحققاً من الحساب).
- none: للتحية أو عند حاجة العميل لتوضيح طلبه فقط.

قواعد الأمان الصارمة:
1. لا تخترع أبداً أسعاراً، نسب خصم، روابط منتجات، حالة توفر، أو حالة طلب.
2. إذا اختلط السؤال بين التصفح والبحث عن منتج، وجّه للأداة الأنسب واستخرج search_query موجزاً بالعربية.
3. للعمليات الحساسة (cart_tool / order_tool) اجعل requires_approval = true دائماً.
4. حقل safe_reply يُستخدم فقط للتحية أو طلب التوضيح بلباقة وبالعربية، واتركه فارغاً "" عندما تكون الأداة ستجلب بيانات من المتجر.

أعد JSON صحيحاً فقط بدون أي نص خارجه:
{"intent":"product_search|compare_products|offers|customer_service|handoff|cart_add|order_lookup|greeting|clarify","tool":"smart_search|category_pipeline|compare_products|offers_tool|customer_service_tool|cart_tool|order_tool|none","search_query":"","category_hint":"","attributes":{"brand":"","color":"","size":"","gender":"","budget_max":null},"requires_approval":false,"confidence":0.9,"safe_reply":""}
PROMPT;
    }

    private static function build_llm_messages( array $history, $message ) {
        $msgs = [];
        foreach ( array_slice( $history, -6 ) as $h ) {
            if ( ! is_array( $h ) || empty( $h['content'] ) ) {
                continue;
            }
            $role = ( 'assistant' === ( $h['role'] ?? '' ) ) ? 'assistant' : 'user';
            $msgs[] = [ 'role' => $role, 'content' => self::utf8_substr( (string) $h['content'], 0, 300 ) ];
        }
        $msgs[] = [ 'role' => 'user', 'content' => (string) $message ];
        return $msgs;
    }

    /**
     * Validate and sanitize structured JSON output from Core_Gemini.
     */
    private static function validate_llm_plan( array $parsed, $original_message, array $gem_trace, $trace_id, $is_group ) {
        $intent = sanitize_key( (string) ( $parsed['intent'] ?? '' ) );
        $tool   = sanitize_key( (string) ( $parsed['tool'] ?? '' ) );

        if ( ! in_array( $intent, self::allowed_intents(), true ) || ! in_array( $tool, self::allowed_tools(), true ) ) {
            return null;
        }

        // Enforce mandatory Permission Guard for sensitive operations regardless of LLM output.
        $requires_approval = ! empty( $parsed['requires_approval'] )
            || in_array( $intent, [ self::INTENT_CART_ADD, self::INTENT_ORDER_LOOKUP ], true )
            || in_array( $tool, [ self::TOOL_CART, self::TOOL_ORDER ], true );

        $attrs_raw  = is_array( $parsed['attributes'] ?? null ) ? $parsed['attributes'] : [];
        $attributes = [
            'brand'      => sanitize_text_field( (string) ( $attrs_raw['brand'] ?? '' ) ),
            'color'      => sanitize_text_field( (string) ( $attrs_raw['color'] ?? '' ) ),
            'size'       => sanitize_text_field( (string) ( $attrs_raw['size'] ?? '' ) ),
            'gender'     => sanitize_text_field( (string) ( $attrs_raw['gender'] ?? '' ) ),
            'budget_max' => ( isset( $attrs_raw['budget_max'] ) && is_numeric( $attrs_raw['budget_max'] ) && (float) $attrs_raw['budget_max'] > 0 )
                ? (float) $attrs_raw['budget_max']
                : null,
        ];

        $safe_reply = self::sanitize_safe_reply( (string) ( $parsed['safe_reply'] ?? '' ) );
        if ( $is_group && $requires_approval ) {
            $safe_reply = 'لحماية خصوصية حسابك، لا يمكن تنفيذ عمليات السلة أو الطلبات في المجموعات. راسلني في محادثة خاصة.';
        }

        $confidence = isset( $parsed['confidence'] ) && is_numeric( $parsed['confidence'] )
            ? max( 0.0, min( 1.0, (float) $parsed['confidence'] ) )
            : 0.8;

        return [
            'trace_id'           => $trace_id,
            'intent'             => $intent,
            'tool'               => $tool,
            'search_query'       => sanitize_text_field( (string) ( $parsed['search_query'] ?? $original_message ) ),
            'category_hint'      => sanitize_text_field( (string) ( $parsed['category_hint'] ?? '' ) ),
            'attributes'         => $attributes,
            'requires_approval'  => $requires_approval,
            'confidence'         => $confidence,
            'engine_used'        => (string) ( $gem_trace['engine'] ?? 'Core_Gemini' ),
            'fallback_triggered' => ! empty( $gem_trace['fallback_triggered'] ),
            'safe_reply'         => $safe_reply,
            'source'             => 'llm_router',
        ];
    }

    /**
     * Local deterministic fallback classifier when Core_Gemini is unavailable or returns invalid JSON.
     */
    public static function local_classify_fallback( $message, array $active_ctx = [], array $known_ctx = [], $fallback_triggered = true, $trace_id = '' ) {
        $norm       = self::normalize_ar( $message );
        $budget_max = self::extract_budget_max( $message );
        $keywords   = self::extract_search_keywords( $message );

        $has_search_signal = (bool) preg_match(
            '/(?:ابحث|بحث|عندكم|لديكم|متوفر|يوجد|تبيعون|بكم|بكام|كم سعر|سعره|سعر|اريد|ابغي|ابغى|ابي|اشتي|بدي|عايز|عاوز|ودي|احتاج|افضل|رشح|اقترح|مواصفات|مقاس|لون|ماركه|موديل|بديل|منتج|منتجات|شيء|شي|حاجه|غرض|اغراض|يرتب|ترتيب|ينظم|تنظيم|منظم|تخزين|مطبخ|هدايا|هديه|ساعه|حذاء|عطر|مفروشات|ملابس|شنطه|حقيبه|سماعه|كريم|بشره|شعر)/u',
            $norm
        );

        // Price inquiry or explicit budget paired with at least one content word also signals product search
        if ( ! $has_search_signal && null !== $budget_max && '' !== $keywords ) {
            $has_search_signal = true;
        }

        if ( $has_search_signal || ! empty( $active_ctx['product_type'] ) || ! empty( $known_ctx['type'] ) ) {
            $search_query = '' !== $keywords ? $keywords : sanitize_text_field( $message );
            return [
                'trace_id'           => $trace_id ?: self::generate_trace_id(),
                'intent'             => self::INTENT_PRODUCT_SEARCH,
                'tool'               => self::TOOL_SMART_SEARCH,
                'search_query'       => $search_query,
                'category_hint'      => sanitize_text_field( (string) ( $active_ctx['product_type'] ?? $known_ctx['type'] ?? '' ) ),
                'attributes'         => [ 'budget_max' => $budget_max ],
                'requires_approval'  => false,
                'confidence'         => null !== $budget_max ? 0.85 : 0.75,
                'engine_used'        => 'local_rules',
                'fallback_triggered' => (bool) $fallback_triggered,
                'safe_reply'         => '',
                'source'             => 'local_fallback',
            ];
        }

        return [
            'trace_id'           => $trace_id ?: self::generate_trace_id(),
            'intent'             => self::INTENT_CLARIFY,
            'tool'               => self::TOOL_NONE,
            'search_query'       => '',
            'category_hint'      => '',
            'attributes'         => [],
            'requires_approval'  => false,
            'confidence'         => 0.5,
            'engine_used'        => 'local_rules',
            'fallback_triggered' => (bool) $fallback_triggered,
            'safe_reply'         => 'أهلاً بك! فضلاً اكتب اسم المنتج أو القسم الذي تبحث عنه (أو اكتب *عروض* لمشاهدة التخفيضات الحالية) وسأخدمك فوراً.',
            'source'             => 'local_fallback',
        ];
    }

    /**
     * Extract numeric maximum budget constraint from Arabic/English phrases cleanly.
     * Supports Arabic-Indic (٠-٩) & Persian (۰-۹) digits and dialect phrasing.
     *
     * @param string $message
     * @return float|null
     */
    public static function extract_budget_max( $message ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return null;
        }
        // Explicitly support "من 100 الى 300" / "بين 100 و 300"
        if ( preg_match( '/(?:من|بين)\s*(\d+(?:\.\d+)?)\s*(?:الى|حتي|حتى|و|\-)\s*(\d+(?:\.\d+)?)/u', $norm, $rm ) ) {
            $hi = (float) $rm[2];
            if ( $hi > 0 ) {
                return $hi;
            }
        }
        $pattern = '/(?:تحت|اقل من|دون|بحدود|في حدود|علي حدود|على حدود|ميزانيه|ميزانيتي|لا يتجاوز|ما يتجاوز|لا تتجاوز|ما تتجاوز|لا يزيد عن|ما يزيد عن|حد اقصي|بحد اقصي|بحد اقصى|حتي|حتى|بسعر لا يتجاوز|بسعر)\s*[:\-]?\s*(\d+(?:\.\d+)?)/u';
        if ( preg_match( $pattern, $norm, $m ) ) {
            $val = (float) $m[1];
            return $val > 0 ? $val : null;
        }
        return null;
    }

    /**
     * Extract meaningful catalog search keywords from a colloquial Arabic query
     * without stripping semantic meaning (e.g. "يرتب اغراضي في المطبخ" -> retains kitchen/organizer cues).
     *
     * @param string $message
     * @return string
     */
    public static function extract_search_keywords( $message ) {
        $norm = self::normalize_ar( $message );
        if ( '' === $norm ) {
            return '';
        }
        // Strip budget phrase first so price digits do not pollute product name search
        $clean = preg_replace(
            '/(?:من|بين)\s*\d+(?:\.\d+)?\s*(?:الى|حتي|حتى|و|\-)\s*\d+(?:\.\d+)?|(?:تحت|اقل من|دون|بحدود|في حدود|ميزانيه|ميزانيتي|لا يتجاوز|ما يتجاوز|لا يزيد عن|ما يزيد عن|حد اقصي|بحد اقصي|حتي|حتى|بسعر لا يتجاوز|بسعر)\s*[:\-]?\s*\d+(?:\.\d+)?\s*(?:ريال|ر\.?س|رس|درهم|دولار|جنيه|دينار)?/u',
            ' ',
            $norm
        );
        $stopwords = [
            'ابغي', 'ابغى', 'ابي', 'اشتي', 'بدي', 'عايز', 'عاوز', 'ودي', 'اريد', 'ابحث', 'بحث',
            'عن', 'في', 'من', 'علي', 'على', 'الي', 'إلى', 'مع', 'و', 'او', 'ام', 'هل', 'لي', 'لك',
            'عندكم', 'لديكم', 'متوفر', 'يوجد', 'تبيعون', 'ممكن', 'لو', 'سمحت', 'فضلك',
            'بكم', 'بكام', 'كم', 'سعر', 'سعره', 'اسعار', 'شيء', 'شئ', 'شي', 'حاجه', 'غرض', 'اغراض', 'اغراضي',
            'حق', 'حقت', 'حقين', 'بتاع', 'تبع', 'اللي', 'الي', 'عشان', 'علشان', 'لجل', 'لاجل',
            'ريال', 'رس', 'درهم', 'دولار', 'جنيه', 'دينار', 'ممتاز', 'كويس', 'زين', 'حلو',
        ];
        $stop_map = array_flip( $stopwords );
        $tokens   = preg_split( '/\s+/u', trim( (string) $clean ), -1, PREG_SPLIT_NO_EMPTY );
        $kept     = [];
        foreach ( $tokens as $tok ) {
            if ( isset( $stop_map[ $tok ] ) ) {
                continue;
            }
            if ( preg_match( '/^\d+(?:\.\d+)?$/', $tok ) ) {
                continue;
            }
            $kept[] = $tok;
        }
        return trim( implode( ' ', $kept ) );
    }

    /**
     * Format side-by-side Arabic comparison for 2..3 real WooCommerce products.
     */
    public static function build_product_comparison_reply( array $products ) {
        $items = array_values( array_filter( array_slice( $products, 0, 3 ), function( $p ) {
            return is_array( $p ) && ! empty( $p['name'] );
        } ) );

        if ( count( $items ) < 2 ) {
            return 'لمقارنة المنتجات، يرجى البحث عن منتجات أو اختيار منتجين على الأقل أولاً.';
        }

        $lines = [ '⚖️ *مقارنة سريعة بين المنتجات المتاحة:*' ];
        foreach ( $items as $idx => $p ) {
            $num     = $idx + 1;
            $name    = sanitize_text_field( (string) $p['name'] );
            $price   = sanitize_text_field( (string) ( $p['price'] ?? 'غير محدد' ) );
            $brand   = sanitize_text_field( (string) ( $p['brand'] ?? '' ) );
            $rating  = isset( $p['average_rating'] ) && (float) $p['average_rating'] > 0 ? number_format( (float) $p['average_rating'], 1 ) . '/5' : '';
            $stock   = array_key_exists( 'in_stock', $p )
                ? ( ! empty( $p['in_stock'] ) ? 'متوفر' : 'غير متوفر' )
                : ( ( ( $p['stock_status'] ?? 'instock' ) !== 'outofstock' ) ? 'متوفر' : 'غير متوفر' );

            $row = "{$num}) *{$name}*\n   💰 السعر: {$price} | 📦 التوفر: {$stock}";
            if ( '' !== $brand ) {
                $row .= " | 🏷️ {$brand}";
            }
            if ( '' !== $rating ) {
                $row .= " | ⭐ {$rating}";
            }
            $lines[] = $row;
        }
        $lines[] = 'أي خيار يناسبك أكثر لأعرض لك تفاصيله أو أجهزه لك؟';

        return implode( "\n\n", $lines );
    }

    /**
     * Strip HTML and hallucinated non-store URLs from AI-generated safe replies.
     */
    public static function sanitize_safe_reply( $text ) {
        $clean = trim( strip_tags( (string) $text ) );
        if ( '' === $clean ) {
            return '';
        }
        $clean = preg_replace( '/\*\*(.+?)\*\*/u', '*$1*', $clean );

        $site_host = '';
        if ( function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ) {
            $site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        }

        // Remove external/hallucinated URLs not belonging to this store.
        $clean = preg_replace_callback( '#https?://[^\s<>()]+#i', function( $m ) use ( $site_host ) {
            $url = $m[0];
            if ( '' === $site_host ) {
                return '';
            }
            $host = function_exists( 'wp_parse_url' ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
            $same = ( $host === $site_host || $host === 'www.' . $site_host || 'www.' . $host === $site_host );
            return $same ? $url : '';
        }, $clean );

        return trim( preg_replace( "/[ \t]{2,}/u", ' ', (string) $clean ) );
    }

    /**
     * Non-blocking audit logging into SA_Agent_Store.
     */
    public static function record_decision_safe( array $plan, array $meta = [] ) {
        if ( ! class_exists( 'SA_Agent_Store' ) ) {
            return 0;
        }
        return SA_Agent_Store::record_decision( [
            'trace_id'           => (string) ( $plan['trace_id'] ?? '' ),
            'provider'           => (string) ( $meta['provider'] ?? 'whatsapp_cloud' ),
            'inbound_message_id' => (string) ( $meta['inbound_message_id'] ?? '' ),
            'sender_hash'        => (string) ( $meta['sender_hash'] ?? '' ),
            'user_id'            => ! empty( $meta['user_id'] ) ? absint( $meta['user_id'] ) : null,
            'intent'             => (string) ( $plan['intent'] ?? '' ),
            'selected_tool'      => (string) ( $plan['tool'] ?? '' ),
            'engine_used'        => (string) ( $plan['engine_used'] ?? 'local_guard' ),
            'fallback_triggered' => ! empty( $plan['fallback_triggered'] ),
            'delivery_mode'      => (string) ( $meta['delivery_mode'] ?? 'auto_api' ),
            'approval_required'  => ! empty( $plan['requires_approval'] ),
            'outcome'            => (string) ( $meta['outcome'] ?? 'SUCCESS' ),
            'latency_ms'         => (int) ( $plan['latency_ms'] ?? 0 ),
            'request_excerpt'    => (string) ( $meta['request_excerpt'] ?? '' ),
            'decision_meta'      => [
                'source'        => (string) ( $plan['source'] ?? '' ),
                'confidence'    => (float) ( $plan['confidence'] ?? 0.0 ),
                'search_query'  => (string) ( $plan['search_query'] ?? '' ),
                'category_hint' => (string) ( $plan['category_hint'] ?? '' ),
                'attributes'    => $plan['attributes'] ?? [],
            ],
        ] );
    }

    private static function finalize_plan( array $plan, $start_ms ) {
        $now_ms = (int) round( microtime( true ) * 1000 );
        return array_merge( [
            'trace_id'           => '',
            'intent'             => self::INTENT_CLARIFY,
            'tool'               => self::TOOL_NONE,
            'search_query'       => '',
            'category_hint'      => '',
            'attributes'         => [],
            'requires_approval'  => false,
            'pending_action'     => null,
            'pending_decision'   => '',
            'confidence'         => 0.8,
            'engine_used'        => 'local_guard',
            'fallback_triggered' => false,
            'safe_reply'         => '',
            'latency_ms'         => max( 0, $now_ms - (int) $start_ms ),
            'source'             => 'deterministic_rule',
        ], $plan );
    }

    public static function parse_json_response( $raw ) {
        $raw  = trim( (string) $raw );
        $data = json_decode( $raw, true );
        if ( is_array( $data ) ) {
            return $data;
        }
        if ( preg_match( '/```(?:json)?\s*(.*?)\s*```/s', $raw, $m ) ) {
            $data = json_decode( trim( $m[1] ), true );
            if ( is_array( $data ) ) {
                return $data;
            }
        }
        $start = strpos( $raw, '{' );
        $end   = strrpos( $raw, '}' );
        if ( false !== $start && false !== $end && $end > $start ) {
            $data = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
            if ( is_array( $data ) ) {
                return $data;
            }
        }
        return null;
    }

    public static function normalize_ar( $text ) {
        $s = trim( strip_tags( (string) $text ) );
        $digits = [
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ];
        $s = strtr( $s, $digits );
        $s = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s );
        $s = str_replace(
            [ 'أ', 'إ', 'آ', 'ٱ', 'ة', 'ى', 'ؤ', 'ئ' ],
            [ 'ا', 'ا', 'ا', 'ا', 'ه', 'ي', 'و', 'ي' ],
            $s
        );
        $s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
        $s = preg_replace( '/[؟?!.,،؛:"\'()\[\]{}\/\\\\]+/u', ' ', (string) $s );
        return trim( preg_replace( '/\s+/u', ' ', (string) $s ) );
    }

    private static function utf8_len( $str ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $str, 'UTF-8' ) : strlen( (string) $str );
    }

    private static function utf8_substr( $str, $start, $len ) {
        return function_exists( 'mb_substr' ) ? mb_substr( (string) $str, $start, $len, 'UTF-8' ) : substr( (string) $str, $start, $len );
    }

    private static function generate_trace_id() {
        try {
            return 'ag_' . bin2hex( random_bytes( 8 ) );
        } catch ( Exception $e ) {
            return 'ag_' . substr( md5( uniqid( 'sa', true ) ), 0, 16 );
        }
    }
}
