<?php
/** Admin UI for AI-generated WooCommerce category response templates. */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Category_Response_Templates_Admin {

    const MENU_SLUG = 'sa-category-response-templates';

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'add_menu' ], 27 );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function add_menu() {
        add_submenu_page( 'smart-advisor', 'قوالب ردود التصنيفات', 'قوالب ردود التصنيفات', 'manage_options', self::MENU_SLUG, [ __CLASS__, 'render' ] );
    }

    public static function register_routes() {
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/generate', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'generate' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/save', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'save' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/generate-one', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'generate_one' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates/save-one', [
            'methods' => 'POST', 'callback' => [ __CLASS__, 'save_one' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
        register_rest_route( 'smart-advisor/v1', '/admin/category-response-templates', [
            'methods' => 'GET', 'callback' => [ __CLASS__, 'get_saved' ], 'permission_callback' => [ __CLASS__, 'permission' ],
        ] );
    }

    public static function permission( $request = null ) {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            return new WP_Error( 'sa_category_templates_forbidden', 'ليست لديك صلاحية إدارة القوالب.', [ 'status' => 403 ] );
        }
        $nonce = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-WP-Nonce' ) : '';
        return ( '' !== $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) ? true : new WP_Error( 'sa_category_templates_nonce', 'رمز الحماية غير صالح.', [ 'status' => 403 ] );
    }

    public static function generate( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::generate_preview( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'preview' => $res ], 200 );
    }

    public static function save( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $templates = is_array( $body['templates'] ?? null ) ? $body['templates'] : [];
        $res = SA_Category_Response_Template_Generator::save( $templates );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'saved' => $res ], 200 );
    }

    public static function generate_one( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::generate_category_card( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'card' => $res ], 200 );
    }

    public static function save_one( $request ) {
        $body = json_decode( (string) $request->get_body(), true );
        $res = SA_Category_Response_Template_Generator::save_category_card( is_array( $body ) ? $body : [] );
        return is_wp_error( $res ) ? $res : new WP_REST_Response( [ 'ok' => true, 'card' => $res ], 200 );
    }

    public static function get_saved() {
        return new WP_REST_Response( [ 'ok' => true, 'saved' => SA_Category_Response_Template_Generator::get_saved() ], 200 );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'ليست لديك صلاحية إدارة القوالب.' );
        $root = esc_url_raw( rest_url( 'smart-advisor/v1/admin/category-response-templates' ) );
        $nonce = wp_create_nonce( 'wp_rest' );
        $saved = SA_Category_Response_Template_Generator::get_saved();
        $cards = is_array( $saved['categories'] ?? null ) ? $saved['categories'] : [];
        $categories = SA_Category_Response_Template_Generator::categories();
        ?>
        <div class="wrap" dir="rtl" style="max-width:1100px">
            <h1>قوالب ردود التصنيفات</h1>
            <p class="description">نفس طريقة قوالب المتجر: عدّل الحقول، اضغط «توليد ✨»، راجع النتيجة، ثم اضغط «حفظ 💾» داخل بطاقة التصنيف.</p>
            <div style="background:#fff;border:1px solid #ccd0d4;padding:12px;margin:16px 0;display:flex;gap:8px;align-items:center">
                <input id="sa-category-search" type="search" placeholder="ابحث عن تصنيف..." style="flex:1;min-height:36px">
                <button type="button" class="button" id="sa-category-search-btn">بحث عن تصنيف</button>
                <button type="button" class="button" id="sa-category-search-clear">إظهار الكل</button>
            </div>
            <div id="sa-category-cards">
            <?php foreach ( $categories as $cat ) : $id = (int) $cat['id']; $old = is_array( $cards[ $id ] ?? null ) ? $cards[ $id ] : []; ?>
                <section class="sa-category-card" data-category-id="<?php echo esc_attr( $id ); ?>" data-category-name="<?php echo esc_attr( $cat['name'] ); ?>" style="background:#fff;border:1px solid #ccd0d4;padding:18px;margin:18px 0;box-shadow:0 1px 2px rgba(0,0,0,.05)">
                    <h2 style="margin-top:0;padding-right:<?php echo (int) ( ( $cat['depth'] ?? 0 ) * 24 ); ?>px"><?php echo ( ( $cat['depth'] ?? 0 ) > 0 ? '↳ ' : '📂 ' ); ?><?php echo esc_html( $cat['name'] ); ?></h2>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                        <label>Channel: مثال<input class="sa-cat-channel" type="text" value="<?php echo esc_attr( $old['channel'] ?? 'WhatsApp' ); ?>" placeholder="مثال: Chanel" style="width:100%"></label>
                        <label>الأسلوب<select class="sa-cat-tone" style="width:100%"><option <?php selected( $old['tone'] ?? '', 'احترافية' ); ?>>احترافية</option><option <?php selected( $old['tone'] ?? '', 'ودية' ); ?>>ودية</option><option <?php selected( $old['tone'] ?? '', 'مختصرة' ); ?>>مختصرة</option><option <?php selected( $old['tone'] ?? '', 'فاخرة' ); ?>>فاخرة</option></select></label>
                        <label>الميزانية<input class="sa-cat-budget" type="text" value="<?php echo esc_attr( $old['budget'] ?? '300' ); ?>" placeholder="مثال: 300" style="width:100%"></label>
                        <label style="grid-column:1/-1">وصف مختصر عن نوع المنتجات<textarea class="sa-cat-brief" rows="4" style="width:100%" placeholder="قدم وصفاً موجزاً عن نوع المنتجات مع التركيز على تصميمها وملاءمتها...\n1. اذكر المواد المستخدمة...\n2. ركز على الراحة والدعم..."><?php echo esc_textarea( $old['brief'] ?? '' ); ?></textarea></label>
                        <label style="grid-column:1/-1">الكلمات المفتاحية<input class="sa-cat-keywords" type="text" value="<?php echo esc_attr( $old['keywords'] ?? '' ); ?>" placeholder="كلمة، كلمة أخرى" style="width:100%"></label>
                    </div>
                    <p><button type="button" class="button button-primary sa-cat-generate">توليد ✨</button> <button type="button" class="button sa-cat-save">حفظ 💾</button> <span class="sa-cat-status" aria-live="polite"></span></p>
                    <div class="sa-cat-result" style="display:<?php echo ! empty( $old ) ? 'block' : 'none'; ?>;border-top:1px solid #eee;padding-top:12px">
                        <label>الوصف المولّد<textarea class="sa-cat-description" rows="3" style="width:100%"><?php echo esc_textarea( $old['description'] ?? '' ); ?></textarea></label>
                        <label>أسئلة التصنيف (كل سؤال في سطر)<textarea class="sa-cat-prompts" rows="4" style="width:100%"><?php echo esc_textarea( implode( "\n", (array) ( $old['prompts'] ?? [] ) ) ); ?></textarea></label>
                        <label>قالب الرد النهائي<textarea class="sa-cat-response" rows="5" style="width:100%"><?php echo esc_textarea( $old['response_template'] ?? '' ); ?></textarea></label>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
            <?php if ( empty( $categories ) ) : ?><p>لا توجد تصنيفات WooCommerce لعرضها.</p><?php endif; ?>
        </div>
        <script>
        (function(){
            const root=<?php echo wp_json_encode( $root ); ?>, nonce=<?php echo wp_json_encode( $nonce ); ?>;
            async function call(url,body){const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':nonce},body:JSON.stringify(body)});const d=await r.json();if(!r.ok)throw new Error(d.message||'تعذر تنفيذ العملية');return d;}
            document.querySelectorAll('.sa-category-card').forEach(function(card){
                const q=s=>card.querySelector(s), payload=()=>({category_id:card.dataset.categoryId,channel:q('.sa-cat-channel').value,tone:q('.sa-cat-tone').value,budget:q('.sa-cat-budget').value,brief:q('.sa-cat-brief').value,keywords:q('.sa-cat-keywords').value});
                q('.sa-cat-generate').onclick=async function(){this.disabled=true;q('.sa-cat-status').textContent=' جارٍ التوليد...';try{const d=await call(root+'/generate-one',payload()),c=d.card;q('.sa-cat-keywords').value=c.generated_keywords||q('.sa-cat-keywords').value;q('.sa-cat-description').value=c.description;q('.sa-cat-prompts').value=(c.prompts||[]).join('\n');q('.sa-cat-response').value=c.response_template;q('.sa-cat-result').style.display='block';q('.sa-cat-status').textContent=' تمت المعاينة؛ راجع الكلمات والوصف ثم احفظه.';}catch(e){q('.sa-cat-status').textContent=' خطأ: '+e.message;}finally{this.disabled=false;}};
                q('.sa-cat-save').onclick=async function(){this.disabled=true;q('.sa-cat-status').textContent=' جارٍ الحفظ...';try{const p=payload();p.category_name=card.querySelector('h2').textContent.replace(/^↳\s*/,'');p.description=q('.sa-cat-description').value;p.prompts=q('.sa-cat-prompts').value.split('\n').filter(Boolean);p.response_template=q('.sa-cat-response').value;await call(root+'/save-one',p);q('.sa-cat-status').textContent=' تم الحفظ 💾';}catch(e){q('.sa-cat-status').textContent=' خطأ: '+e.message;}finally{this.disabled=false;}};
            });
            const search=q=>{const term=(q||'').trim().toLocaleLowerCase();document.querySelectorAll('.sa-category-card').forEach(function(card){const name=(card.dataset.categoryName||'').toLocaleLowerCase();card.style.display=(!term||name.indexOf(term)>-1)?'block':'none';});};
            document.getElementById('sa-category-search-btn').onclick=function(){search(document.getElementById('sa-category-search').value);};
            document.getElementById('sa-category-search').onkeydown=function(e){if(e.key==='Enter'){e.preventDefault();search(this.value);}};
            document.getElementById('sa-category-search-clear').onclick=function(){document.getElementById('sa-category-search').value='';search('');};
        })();
        </script>
        <?php
    }

}
