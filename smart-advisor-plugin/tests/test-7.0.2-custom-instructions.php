<?php
/**
 * Lightweight regression test suite for Smart Advisor 7.0.2 Custom Instructions.
 */
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

if ( ! function_exists( 'get_option' ) ) {
    $GLOBALS['sa_test_options'] = [];
    function get_option( $key, $default = false ) {
        return $GLOBALS['sa_test_options'][ $key ] ?? $default;
    }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $key, $val, $autoload = null ) {
        $GLOBALS['sa_test_options'][ $key ] = $val;
        return true;
    }
}
if ( ! function_exists( 'wp_parse_args' ) ) {
    function wp_parse_args( $args, $defaults = [] ) {
        return array_merge( $defaults, (array) $args );
    }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $str ) {
        return trim( strip_tags( (string) $str ) );
    }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $str ) {
        return trim( preg_replace( '/[\r\n]+/', ' ', strip_tags( (string) $str ) ) );
    }
}

require_once __DIR__ . '/../core/class-customer-service-settings.php';

function sa_ci_assert( $condition, $message ) {
    echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $message . "\n";
    if ( ! $condition ) {
        $GLOBALS['sa_ci_failed'] = true;
    }
}

// 1. Default preset exists and is structured around store safety.
$defaults = SA_Customer_Service_Settings::get_config();
sa_ci_assert(
    isset( $defaults['custom_instructions'] ) && false !== strpos( $defaults['custom_instructions'], 'تحقق وافهم قبل الإجابة' ),
    '1. Default custom_instructions store preset is included in defaults'
);

// 2. Sanitization strips HTML tags, normalizes newlines, and enforces 4000 char cap.
$long_dirty = str_repeat( "س", 4500 ) . "\r\n<script>alert(1)</script>";
$sanitized  = SA_Customer_Service_Settings::sanitize_custom_instructions( $long_dirty );
$len        = function_exists( 'mb_strlen' ) ? mb_strlen( $sanitized, 'UTF-8' ) : strlen( $sanitized );
sa_ci_assert(
    4000 === $len && false === strpos( $sanitized, '<script>' ),
    '2. sanitize_custom_instructions enforces 4000 char cap and strips HTML tags'
);

// 3. Saved custom_instructions are appended into get_prompt_rules() safely.
$GLOBALS['sa_test_options'][ SA_Customer_Service_Settings::OPTION ] = [
    'enabled'             => 1,
    'custom_instructions' => "## قاعدة المتجر\n- رحب بالعميل باختصار دائماً.",
];
$rules = SA_Customer_Service_Settings::get_prompt_rules();
sa_ci_assert(
    false !== strpos( $rules, 'تعليمات المتجر المخصصة' )
    && false !== strpos( $rules, 'رحب بالعميل باختصار دائماً' )
    && false !== strpos( $rules, 'لا تخترع أسعاراً' ),
    '3. get_prompt_rules() appends custom_instructions after core safety rules'
);

// 4. Empty custom_instructions does not emit an empty custom section.
$GLOBALS['sa_test_options'][ SA_Customer_Service_Settings::OPTION ] = [
    'enabled'             => 1,
    'custom_instructions' => '',
];
$rules_empty = SA_Customer_Service_Settings::get_prompt_rules();
sa_ci_assert(
    false === strpos( $rules_empty, 'تعليمات المتجر المخصصة' ),
    '4. Empty custom_instructions omits custom section cleanly'
);

if ( ! empty( $GLOBALS['sa_ci_failed'] ) ) {
    exit( 1 );
}
echo "All Custom Instructions checks passed\n";
