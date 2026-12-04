<?php
/**
 * Customer-service AI control center. Settings are isolated from recommendation/project settings.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Customer_Service_Settings {
    const OPTION = 'sa_customer_service_config';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 40 );
        add_action( 'admin_post_sa_save_customer_service', [ __CLASS__, 'save' ] );
        add_action( 'wp_ajax_sa_test_customer_service', [ __CLASS__, 'test' ] );
    }

    public static function defaults() {
        return [
            'enabled' => 1,
            'assistant_name' => 'مساعد المتجر',
            'tone' => 'friendly_professional',
            'verbosity' => 'balanced',
            'language' => 'auto',
            'welcome_message' => 'مرحباً بك! كيف يمكنني مساعدتك اليوم؟',
            'store_context' => '',
            'store_address' => '',
            'store_map_url' => '',
            'store_phone' => '',
            'store_hours' => '',
            'shipping_policy' => '',
            'returns_policy' => '',
            'handoff_message' => 'سأحوّل استفسارك إلى فريق خدمة العملاء لمساعدتك بشكل أدق.',
            'handoff_keywords' => 'شكوى، مشكلة في الطلب، موظف، تحدث مع شخص',
            'skills' => [ 'product_advice' => 1, 'product_search' => 1, 'comparison' => 1, 'cart_guidance' => 1, 'project_advice' => 1, 'order_status' => 0, 'after_sales' => 1, 'complementary_products' => 1, 'project_followup' => 1, 'offers_discounts' => 1 ],
            'permissions' => [ 'add_to_cart' => 1, 'order_lookup' => 0, 'modify_order' => 0, 'issue_coupon' => 0 ],
        ];
    }

    public static function get_config() {
        $saved = get_option( self::OPTION, [] );
        $defaults = self::defaults();
        $saved = is_array( $saved ) ? $saved : [];
        $config = wp_parse_args( $saved, $defaults );
        foreach ( [ 'skills', 'permissions' ] as $group ) {
            $config[ $group ] = wp_parse_args( is_array( $saved[ $group ] ?? null ) ? $saved[ $group ] : [], $defaults[ $group ] );
        }
        return $config;
    }

    public static function menu() {
        add_submenu_page( 'smart-advisor', 'خدمة العملاء بالذكاء الاصطناعي', 'خدمة العملاء AI', 'manage_options', 'sa-customer-service', [ __CLASS__, 'render' ] );
    }

    public static function save() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'غير مصرح لك.' );
        check_admin_referer( 'sa_save_customer_service' );
        $in = isset( $_POST['sa_cs'] ) && is_array( $_POST['sa_cs'] ) ? wp_unslash( $_POST['sa_cs'] ) : [];
        $old = self::get_config();
        $valid_tones = [ 'friendly_professional', 'formal', 'casual', 'concise' ];
        $valid_verbosity = [ 'short', 'balanced', 'detailed' ];
        $valid_languages = [ 'auto', 'ar', 'en' ];
        $raw_map_url = $in['store_map_url'] ?? '';
        $map_url     = class_exists( 'SA_Settings' )
            ? SA_Settings::sanitize_http_url( $raw_map_url, self::OPTION )
            : esc_url_raw( trim( (string) $raw_map_url ), [ 'http', 'https' ] );
        $clean = [
            'enabled' => isset( $in['enabled'] ) ? 1 : 0,
            'assistant_name' => sanitize_text_field( $in['assistant_name'] ?? $old['assistant_name'] ),
            'tone' => in_array( $in['tone'] ?? '', $valid_tones, true ) ? $in['tone'] : $old['tone'],
            'verbosity' => in_array( $in['verbosity'] ?? '', $valid_verbosity, true ) ? $in['verbosity'] : $old['verbosity'],
            'language' => in_array( $in['language'] ?? '', $valid_languages, true ) ? $in['language'] : $old['language'],
            'welcome_message' => sanitize_textarea_field( $in['welcome_message'] ?? '' ),
            'store_context' => sanitize_textarea_field( $in['store_context'] ?? '' ),
            'store_address' => sanitize_textarea_field( $in['store_address'] ?? '' ),
            'store_map_url' => $map_url,
            'store_phone' => sanitize_text_field( $in['store_phone'] ?? '' ),
            'store_hours' => sanitize_text_field( $in['store_hours'] ?? '' ),
            'shipping_policy' => sanitize_textarea_field( $in['shipping_policy'] ?? '' ),
            'returns_policy' => sanitize_textarea_field( $in['returns_policy'] ?? '' ),
            'handoff_message' => sanitize_textarea_field( $in['handoff_message'] ?? '' ),
            'handoff_keywords' => sanitize_text_field( $in['handoff_keywords'] ?? '' ),
            'skills' => [], 'permissions' => [],
        ];
        foreach ( array_keys( self::defaults()['skills'] ) as $key ) $clean['skills'][ $key ] = isset( $in['skills'][ $key ] ) ? 1 : 0;
        foreach ( array_keys( self::defaults()['permissions'] ) as $key ) $clean['permissions'][ $key ] = isset( $in['permissions'][ $key ] ) ? 1 : 0;
        if ( class_exists( 'SA_Customer_Service_Composer' ) && method_exists( 'SA_Customer_Service_Composer', 'reset_cache' ) ) {
            SA_Customer_Service_Composer::reset_cache();
        }
        if ( class_exists( 'SA_Settings' ) ) {
            $clean = SA_Settings::ensure_db_storable( $clean );
        }
        update_option( self::OPTION, $clean, false );
        if ( class_exists( 'SA_Settings' ) ) {
            SA_Settings::clear_option_cache( self::OPTION );
            $persisted = SA_Settings::verify_persisted( self::OPTION, $clean );
        } else {
            $persisted = ( get_option( self::OPTION ) === $clean );
        }
        $status_arg = $persisted ? [ 'updated' => '1' ] : [ 'save_error' => '1' ];
        wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sa-customer-service' ], $status_arg ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function checkbox( $name, $label, $checked, $group = '' ) {
        $field_name = '' !== $group
            ? 'sa_cs[' . $group . '][' . $name . ']'
            : 'sa_cs[' . $name . ']';
        printf(
            '<label class="sa-check-item"><input type="checkbox" name="%1$s" value="1" %2$s><span>%3$s</span></label>',
            esc_attr( $field_name ),
            checked( $checked, 1, false ),
            esc_html( $label )
        );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $c             = self::get_config();
        $enabled       = ! empty( $c['enabled'] );
        $skill_labels  = [
            'product_advice'         => 'استشارات المنتجات',
            'product_search'         => 'البحث الذكي عن المنتجات',
            'comparison'             => 'مقارنة المنتجات',
            'cart_guidance'          => 'المساعدة في السلة',
            'project_advice'         => 'استشارات المشاريع',
            'order_status'           => 'الاستفسار عن حالة الطلب',
            'after_sales'            => 'خدمة ما بعد البيع',
            'complementary_products' => 'اكتشاف المنتجات المكملة',
            'project_followup'       => 'متابعة احتياجات العميل والمشاريع',
            'offers_discounts'       => 'العروض والخصومات',
        ];
        $active_skills = 0;
        foreach ( array_keys( $skill_labels ) as $sk ) {
            if ( ! empty( $c['skills'][ $sk ] ) ) {
                $active_skills++;
            }
        }
        $wa_cfg      = class_exists( 'SA_WhatsApp_Settings' ) ? SA_WhatsApp_Settings::get_config() : [];
        $mem_enabled = ! empty( $wa_cfg['memory_sync_enabled'] );
        $mem_days    = absint( $wa_cfg['memory_retention_days'] ?? 30 );
        $cs_nonce    = wp_create_nonce( 'sa_test_customer_service' );
        $lang_map    = [ 'auto' => 'تلقائي حسب العميل', 'ar' => 'العربية', 'en' => 'الإنجليزية' ];
        ?>
        <div class="wrap sa-admin-wrap" dir="rtl">
            <div class="sa-page-header">
                <div class="sa-page-title-row">
                    <h1 class="sa-page-title">
                        🤖 مركز التحكم في خدمة العملاء والوكيل الذكي
                        <span class="sa-badge <?php echo $enabled ? 'sa-badge--success' : 'sa-badge--warning'; ?>">
                            <?php echo $enabled ? 'مفعّل' : 'معطّل'; ?>
                        </span>
                    </h1>
                    <p class="sa-page-subtitle">إعدادات مستقلة لشخصية المساعد، ومعلومات المتجر، والمهارات، والصلاحيات. لا تغيّر هذه الصفحة إعدادات المشاريع أو محرك التوصيات.</p>
                </div>
                <div class="sa-header-links">
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=smart-advisor' ) ); ?>">⚙️ مزودو الذكاء (Gateway / Ollama / Gemini)</a>
                    <a class="sa-btn sa-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sa-whatsapp&tab=settings' ) ); ?>">🧠 الذاكرة وإعدادات WhatsApp</a>
                </div>
            </div>

            <?php if ( isset( $_GET['save_error'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><strong>تعذر حفظ إعدادات خدمة العملاء في قاعدة البيانات.</strong> تحقق من اتصال قاعدة البيانات أو طبقة التخزين المؤقت.</p></div>
            <?php elseif ( isset( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>✅ تم حفظ إعدادات خدمة العملاء والتحقق من تخزينها بنجاح.</p></div>
            <?php endif; ?>

            <!-- Summary Status Tiles -->
            <div class="sa-status-grid">
                <div class="sa-stat-tile <?php echo $enabled ? 'is-success' : 'is-warning'; ?>">
                    <div class="sa-stat-label">تعليمات خدمة العملاء</div>
                    <div class="sa-stat-val"><?php echo $enabled ? 'نشطة' : 'متوقفة'; ?></div>
                    <div class="sa-stat-meta">الاسم: <?php echo esc_html( (string) $c['assistant_name'] ); ?></div>
                </div>
                <div class="sa-stat-tile is-primary">
                    <div class="sa-stat-label">اللغة والأسلوب</div>
                    <div class="sa-stat-val"><?php echo esc_html( $lang_map[ $c['language'] ] ?? 'تلقائي' ); ?></div>
                    <div class="sa-stat-meta">الأسلوب: <?php echo esc_html( (string) $c['tone'] ); ?> | الطول: <?php echo esc_html( (string) $c['verbosity'] ); ?></div>
                </div>
                <div class="sa-stat-tile is-purple">
                    <div class="sa-stat-label">المهارات المفعّلة</div>
                    <div class="sa-stat-val sa-stat-val--lg"><?php echo (int) $active_skills; ?> / <?php echo count( $skill_labels ); ?></div>
                    <div class="sa-stat-meta">تحديد المهارة يضبط التوجيه ويحظر التجاوز</div>
                </div>
                <div class="sa-stat-tile <?php echo $mem_enabled ? 'is-success' : 'is-warning'; ?>">
                    <div class="sa-stat-label">ذاكرة المحادثات (WhatsApp/Web)</div>
                    <div class="sa-stat-val"><?php echo $mem_enabled ? 'مفعّلة' : 'غير مفعّلة'; ?></div>
                    <div class="sa-stat-meta">الاحتفاظ: <?php echo (int) $mem_days; ?> يوماً (من إعدادات WhatsApp)</div>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="sa_save_customer_service">
                <?php wp_nonce_field( 'sa_save_customer_service' ); ?>

                <div class="sa-two-col">
                    <!-- 1. Persona -->
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">1. شخصية المساعد ونبرة الحديث</h2>
                                <p class="sa-card-desc">هوية المساعد وكيفية صياغته للردود وتفاعله مع العملاء.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <?php self::checkbox( 'enabled', 'تفعيل إعدادات شخصية المساعد وقواعد خدمة العملاء', $c['enabled'] ); ?>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-name">اسم المساعد</label>
                                <input class="regular-text" id="sa-cs-name" name="sa_cs[assistant_name]" value="<?php echo esc_attr( $c['assistant_name'] ); ?>">
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-tone">أسلوب الرد</label>
                                <select id="sa-cs-tone" class="sa-select-full" name="sa_cs[tone]">
                                    <option value="friendly_professional" <?php selected( $c['tone'], 'friendly_professional' ); ?>>ودّي واحترافي</option>
                                    <option value="formal" <?php selected( $c['tone'], 'formal' ); ?>>رسمي</option>
                                    <option value="casual" <?php selected( $c['tone'], 'casual' ); ?>>ودّي وبسيط</option>
                                    <option value="concise" <?php selected( $c['tone'], 'concise' ); ?>>مختصر ومباشر</option>
                                </select>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-verbosity">طول الرد</label>
                                <select id="sa-cs-verbosity" class="sa-select-full" name="sa_cs[verbosity]">
                                    <option value="short" <?php selected( $c['verbosity'], 'short' ); ?>>قصير</option>
                                    <option value="balanced" <?php selected( $c['verbosity'], 'balanced' ); ?>>متوازن</option>
                                    <option value="detailed" <?php selected( $c['verbosity'], 'detailed' ); ?>>تفصيلي</option>
                                </select>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-language">اللغة</label>
                                <select id="sa-cs-language" class="sa-select-full" name="sa_cs[language]">
                                    <option value="auto" <?php selected( $c['language'], 'auto' ); ?>>اكتشاف لغة العميل تلقائياً</option>
                                    <option value="ar" <?php selected( $c['language'], 'ar' ); ?>>العربية</option>
                                    <option value="en" <?php selected( $c['language'], 'en' ); ?>>الإنجليزية</option>
                                </select>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-welcome">رسالة الترحيب</label>
                                <textarea id="sa-cs-welcome" class="large-text" rows="2" name="sa_cs[welcome_message]"><?php echo esc_textarea( $c['welcome_message'] ); ?></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Store Knowledge & Policies -->
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">2. مصادر معرفة المساعد وسياسات المتجر</h2>
                                <p class="sa-card-desc">يُستخدم النص الذي تدخله هنا كمرجع مساعد. بيانات المنتجات والأسعار والمخزون تبقى من WooCommerce مباشرة.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-context">معلومات المتجر</label>
                                <textarea id="sa-cs-context" class="large-text" rows="3" name="sa_cs[store_context]" placeholder="نبذة المتجر، أوقات العمل، وسائل التواصل..."><?php echo esc_textarea( $c['store_context'] ); ?></textarea>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-address">📍 عنوان المتجر</label>
                                <textarea id="sa-cs-address" class="large-text" rows="2" name="sa_cs[store_address]" placeholder="مثال: شارع حدة، أمام مستشفى الثورة، صنعاء"><?php echo esc_textarea( $c['store_address'] ); ?></textarea>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-map">🗺️ رابط الموقع على الخريطة</label>
                                <input id="sa-cs-map" class="large-text" type="url" dir="ltr" name="sa_cs[store_map_url]" placeholder="https://maps.google.com/?q=..." value="<?php echo esc_attr( $c['store_map_url'] ); ?>">
                            </div>
                            <div class="sa-two-col" style="gap:10px;">
                                <div class="sa-field">
                                    <label class="sa-field-label" for="sa-cs-phone">📞 رقم التواصل</label>
                                    <input id="sa-cs-phone" class="regular-text" type="tel" name="sa_cs[store_phone]" placeholder="+967 777 123 456" value="<?php echo esc_attr( $c['store_phone'] ); ?>" dir="ltr">
                                </div>
                                <div class="sa-field">
                                    <label class="sa-field-label" for="sa-cs-hours">🕒 ساعات العمل</label>
                                    <input id="sa-cs-hours" class="regular-text" type="text" name="sa_cs[store_hours]" placeholder="السبت-الخميس: 9ص-9م" value="<?php echo esc_attr( $c['store_hours'] ); ?>">
                                </div>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-shipping">سياسة الشحن والتوصيل</label>
                                <textarea id="sa-cs-shipping" class="large-text" rows="3" name="sa_cs[shipping_policy]"><?php echo esc_textarea( $c['shipping_policy'] ); ?></textarea>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-returns">سياسة الاستبدال والاسترجاع</label>
                                <textarea id="sa-cs-returns" class="large-text" rows="3" name="sa_cs[returns_policy]"><?php echo esc_textarea( $c['returns_policy'] ); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. Skills -->
                <div class="sa-card">
                    <div class="sa-card-head">
                        <div class="sa-card-title-group">
                            <h2 class="sa-card-title">3. مهارات المساعد</h2>
                            <p class="sa-card-desc">تحدد المهارات المسموح للمساعد بتقديمها؛ المهارات التي تحتاج تكاملاً إضافياً لا تُفعّل وظيفياً بمجرد تحديدها.</p>
                        </div>
                        <span class="sa-badge sa-badge--purple"><?php echo (int) $active_skills; ?> مفعّلة</span>
                    </div>
                    <div class="sa-check-grid">
                        <?php
                        foreach ( $skill_labels as $key => $label ) {
                            self::checkbox( $key, $label, $c['skills'][ $key ] ?? 0, 'skills' );
                        }
                        ?>
                    </div>
                    <p class="sa-help" style="margin-top:10px;">المهارات الجديدة لها وظائف REST فعلية: المنتجات المكملة عبر البيع المتقاطع/الترقية والتصنيفات المشتركة، متابعة الاحتياجات غير المكتملة للمشاريع المملوكة للعميل، والعروض المنشورة بأسعار التخفيض في WooCommerce.</p>
                </div>

                <div class="sa-two-col">
                    <!-- 4. Permissions -->
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">4. الصلاحيات التنفيذية</h2>
                                <p class="sa-card-desc">ضوابط الأمان الصارمة لما يُسمح للوكيل بتوجيهه أو تنفيذه.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <?php
                            $permission_labels = [
                                'add_to_cart'  => 'السماح بتوجيه العميل لإضافة المنتجات للسلة',
                                'order_lookup' => 'السماح بالوصول إلى بيانات الطلب بعد التحقق من العميل',
                                'modify_order' => 'السماح بتعديل الطلبات',
                                'issue_coupon' => 'السماح بإنشاء أو إصدار كوبونات',
                            ];
                            foreach ( $permission_labels as $key => $label ) {
                                self::checkbox( $key, $label, $c['permissions'][ $key ] ?? 0, 'permissions' );
                            }
                            ?>
                            <p class="sa-help">العمليات الحساسة مثل تعديل الطلب وإصدار كوبون تظل غير متاحة حتى بناء تكامل آمن ومراجعة صلاحياته.</p>
                        </div>
                    </div>

                    <!-- 5. Human Handoff -->
                    <div class="sa-card">
                        <div class="sa-card-head">
                            <div class="sa-card-title-group">
                                <h2 class="sa-card-title">5. التحويل إلى موظف (Human Handoff)</h2>
                                <p class="sa-card-desc">الكلمات المفتاحية ورسالة التحويل عند طلب العميل تدخلاً بشرياً.</p>
                            </div>
                        </div>
                        <div class="sa-form-stack">
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-handoff-kw">كلمات تدل على طلب المساعدة</label>
                                <input id="sa-cs-handoff-kw" class="large-text" name="sa_cs[handoff_keywords]" value="<?php echo esc_attr( $c['handoff_keywords'] ); ?>">
                                <p class="sa-help">كلمات مفصولة بفواصل. إعداد الكلمات لا ينشئ نظام تحويل فعلياً قبل ربط قناة الموظفين.</p>
                            </div>
                            <div class="sa-field">
                                <label class="sa-field-label" for="sa-cs-handoff-msg">رسالة التحويل</label>
                                <textarea id="sa-cs-handoff-msg" class="large-text" rows="3" name="sa_cs[handoff_message]"><?php echo esc_textarea( $c['handoff_message'] ); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sa-save-bar">
                    <span class="sa-help">يتم حفظ جميع الحقول والتحقق من تخزينها وتحديث ذاكرة التوجيه المؤقتة مباشرة.</span>
                    <?php submit_button( '💾 حفظ إعدادات خدمة العملاء' ); ?>
                </div>
            </form>

            <!-- 6. Non-Destructive Live Persona Test -->
            <div class="sa-card" style="margin-top:16px;">
                <div class="sa-card-head">
                    <div class="sa-card-title-group">
                        <h2 class="sa-card-title">6. 🧪 اختبار شخصية المساعد والردود (معاينة داخلية آمنة)</h2>
                        <p class="sa-card-desc">اختبر رد النموذج باستخدام الإعدادات المحفوظة دون إرسال أي رسالة لعميل أو تسجيل محادثة خارجية.</p>
                    </div>
                    <span class="sa-badge sa-badge--success">بدون إرسال فعلي</span>
                </div>

                <div class="sa-form-stack">
                    <div class="sa-btn-row">
                        <button type="button" class="sa-btn sa-btn--sm sa-cs-quick-q" data-q="هل يمكنكم توضيح سياسة الشحن والتوصيل؟">🚚 سياسة الشحن</button>
                        <button type="button" class="sa-btn sa-btn--sm sa-cs-quick-q" data-q="ما هي شروط الاستبدال والاسترجاع؟">🔁 الاسترجاع</button>
                        <button type="button" class="sa-btn sa-btn--sm sa-cs-quick-q" data-q="أين موقع المتجر وما ساعات العمل؟">📍 الموقع والدوام</button>
                        <button type="button" class="sa-btn sa-btn--sm sa-cs-quick-q" data-q="أريد التحدث مع موظف خدمة العملاء لدي مشكلة في الطلب">👤 تحويل لموظف</button>
                    </div>

                    <textarea id="sa-cs-test-input" class="large-text" rows="2" placeholder="مثال: هل يمكنكم توضيح سياسة التوصيل؟"></textarea>

                    <div class="sa-btn-row">
                        <button type="button" class="sa-btn sa-btn--primary" id="sa-cs-test" data-nonce="<?php echo esc_attr( $cs_nonce ); ?>">🚀 اختبار الرد</button>
                        <span id="sa-cs-test-status" class="sa-help" aria-live="polite"></span>
                    </div>

                    <pre id="sa-cs-test-output" class="sa-modal-pre" style="display:none;max-height:360px;background:#fff;"></pre>
                </div>
            </div>
        </div>
        <?php
    }

    public static function get_prompt_rules() {
        $c = self::get_config();
        if ( empty( $c['enabled'] ) ) return '';
        $tone = [ 'friendly_professional' => 'ودّي واحترافي', 'formal' => 'رسمي ومحترم', 'casual' => 'ودّي وبسيط', 'concise' => 'مختصر ومباشر' ];
        $length = [ 'short' => 'اجعل الرد قصيراً', 'balanced' => 'اجعل الرد متوازناً', 'detailed' => 'قدّم شرحاً تفصيلياً عند الحاجة' ];
        $parts = [ 'اسمك: ' . $c['assistant_name'], 'أسلوبك: ' . ( $tone[ $c['tone'] ] ?? $tone['friendly_professional'] ), $length[ $c['verbosity'] ] ?? $length['balanced'], 'لغة الرد: ' . ( $c['language'] === 'auto' ? 'استخدم لغة العميل' : ( $c['language'] === 'ar' ? 'العربية' : 'الإنجليزية' ) ), 'لا تخترع أسعاراً أو مواصفات أو مخزوناً أو وعود توصيل. عند غياب معلومة مؤكدة، صرّح بذلك بوضوح.' ];
        foreach ( [ 'معلومات المتجر' => 'store_context', 'العنوان' => 'store_address', 'الموقع على الخريطة' => 'store_map_url', 'رقم التواصل' => 'store_phone', 'ساعات العمل' => 'store_hours', 'سياسة الشحن' => 'shipping_policy', 'سياسة الاسترجاع والاستبدال' => 'returns_policy' ] as $label => $key ) if ( trim( $c[ $key ] ) !== '' ) $parts[] = $label . ': ' . $c[ $key ];
        $skill_labels = [ 'product_advice' => 'استشارات المنتجات', 'product_search' => 'البحث عن المنتجات', 'comparison' => 'مقارنة المنتجات', 'cart_guidance' => 'إرشاد العميل للسلة', 'project_advice' => 'استشارات المشاريع', 'order_status' => 'الاستفسار عن الطلبات', 'after_sales' => 'خدمة ما بعد البيع', 'complementary_products' => 'اكتشاف المنتجات المكملة', 'project_followup' => 'متابعة احتياجات العميل والمشاريع', 'offers_discounts' => 'العروض والخصومات' ];
        $enabled_skills = [];
        $disabled_skills = [];
        foreach ( $skill_labels as $key => $label ) {
            if ( ! empty( $c['skills'][ $key ] ) ) $enabled_skills[] = $label;
            else $disabled_skills[] = $label;
        }
        $parts[] = 'المهارات المسموح تقديمها: ' . ( $enabled_skills ? implode( '، ', $enabled_skills ) : 'لا توجد مهارات مفعلة' );
        $parts[] = 'المنتجات المكملة لا تُقترح إلا من روابط البيع المتقاطع/الترقية أو تصنيفات WooCommerce المشتركة، مع استبعاد المنتج الأساسي وما في السلة.';
        $parts[] = 'متابعة المشاريع محصورة في مشاريع العميل نفسه والاحتياجات غير المكتملة المسجلة فعلياً؛ لا تنشئ احتياجات أو مشتريات افتراضية.';
        $parts[] = 'العروض والخصومات تؤخذ حصراً من أسعار التخفيض المنشورة والفعالة في WooCommerce؛ لا تخترع نسبة خصم أو كود كوبون.';
        if ( $disabled_skills ) $parts[] = 'لا تعرض نفسك كمتخصص في المهارات المعطلة: ' . implode( '، ', $disabled_skills );
        if ( trim( $c['handoff_keywords'] ) !== '' ) $parts[] = 'مؤشرات تستدعي طلب دعم بشري أو توضيحاً إضافياً: ' . $c['handoff_keywords'];
        if ( trim( $c['handoff_message'] ) !== '' ) $parts[] = 'صياغة مقترحة عند الحاجة لموظف: ' . $c['handoff_message'];
        $parts[] = 'الصلاحيات التنفيذية: لا تنفذ ولا تدّعِ تنفيذ أي عملية داخل المتجر. أضف للسلة أو اطلع على الطلب أو تعدّل الطلب أو تصدر كوبون فقط إذا كان التكامل البرمجي الآمن متاحاً ومفعلاً فعلياً.';
        return "\n\nتعليمات خدمة العملاء القابلة للضبط:\n- " . implode( "\n- ", $parts );
    }

    public static function test() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( [ 'message' => 'غير مصرح.' ], 403 );
        check_ajax_referer( 'sa_test_customer_service', 'nonce' );
        $message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
        if ( $message === '' ) wp_send_json_error( [ 'message' => 'السؤال فارغ.' ], 400 );
        if ( ! class_exists( 'SA_Customer_Service_Composer' ) ) wp_send_json_error( [ 'message' => 'مكوّن خدمة العملاء غير متاح.' ], 500 );
        $result = SA_Customer_Service_Composer::compose( $message, [], [ 'force_service' => true ], '', [] );
        if ( ! empty( $result['provider_error'] ) ) wp_send_json_error( [ 'message' => 'فشل الاتصال بمزود الذكاء الاصطناعي.' ], 502 );
        wp_send_json_success( [ 'reply' => wp_strip_all_tags( (string) ( $result['reply'] ?? '' ) ), 'path' => $result['path'] ?? 'customer_service' ] );
    }
}
