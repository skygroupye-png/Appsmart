<?php
/**
 * Smart Advisor - WhatsApp Rich Product Card Builder & Output Guard
 * Version: 7.0.0
 *
 * Converts Smart Advisor replies, WooCommerce product arrays, category cards,
 * and interactive quick-replies into:
 *  1) Native Meta WhatsApp Cloud API payloads (Interactive Image CTA Cards, Reply Buttons, Lists)
 *  2) Clean plain-text + numbered options for Manual / Free Phone delivery (Output Guard)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_WhatsApp_Card_Builder {

    const MAX_PRODUCT_CARDS  = 3;
    const META_BODY_LIMIT    = 1000;
    const META_CAPTION_LIMIT = 1000;
    const META_BTN_LIMIT     = 20;
    const META_ROW_LIMIT     = 24;

    /**
     * Format a single WooCommerce product into a crisp, attractive Arabic WhatsApp card body.
     */
    public static function build_product_card_text( array $p, $include_url = false ) {
        $name      = sanitize_text_field( (string) ( $p['name'] ?? 'منتج' ) );
        $price     = sanitize_text_field( (string) ( $p['price'] ?? '' ) );
        $brand     = sanitize_text_field( (string) ( $p['brand'] ?? '' ) );
        $desc      = sanitize_text_field( (string) ( $p['short_description'] ?? '' ) );
        $rating    = isset( $p['average_rating'] ) ? (float) $p['average_rating'] : 0.0;
        $rating_c  = isset( $p['rating_count'] ) ? (int) $p['rating_count'] : 0;
        $in_stock  = array_key_exists( 'in_stock', $p )
            ? (bool) $p['in_stock']
            : ( ( $p['stock_status'] ?? 'instock' ) !== 'outofstock' );
        $url       = self::clean_public_url( (string) ( $p['url'] ?? '' ) );
        $is_alt    = ! empty( $p['is_alternative'] ) || ! empty( $p['alternative_for'] );

        $lines = [];
        $lines[] = ( $is_alt ? '✨ *بديل مقترح: ' : '🛍️ *' ) . $name . '*';
        if ( '' !== $price ) {
            $lines[] = '💰 السعر: ' . $price;
        }
        $lines[] = $in_stock ? '📦 التوفر: متوفر حالياً' : '⚠️ التوفر: غير متوفر حالياً';

        if ( '' !== $brand ) {
            $lines[] = '🏷️ العلامة: ' . $brand;
        }
        if ( $rating > 0 ) {
            $lines[] = '⭐ التقييم: ' . number_format( $rating, 1 ) . ( $rating_c > 0 ? " ({$rating_c})" : '' );
        }
        if ( ! empty( $p['attributes'] ) && is_array( $p['attributes'] ) ) {
            $attr_parts = [];
            foreach ( array_slice( $p['attributes'], 0, 2 ) as $attr ) {
                if ( is_string( $attr ) && '' !== trim( $attr ) ) {
                    $attr_parts[] = sanitize_text_field( $attr );
                } elseif ( is_array( $attr ) ) {
                    $label = sanitize_text_field( (string) ( $attr['label'] ?? $attr['name'] ?? '' ) );
                    $vals  = array_filter( array_map( 'strval', (array) ( $attr['values'] ?? [] ) ) );
                    if ( '' !== $label && ! empty( $vals ) ) {
                        $attr_parts[] = $label . ': ' . implode( '، ', array_slice( $vals, 0, 3 ) );
                    }
                }
            }
            if ( ! empty( $attr_parts ) ) {
                $lines[] = '📋 المواصفات: ' . implode( ' | ', $attr_parts );
            }
        }
        if ( '' !== $desc ) {
            $short = self::utf8_substr( $desc, 0, 140 );
            if ( self::utf8_len( $desc ) > 140 ) {
                $short .= '...';
            }
            $lines[] = '📝 ' . $short;
        }
        if ( $include_url && '' !== $url ) {
            $lines[] = '🔗 الرابط: ' . $url;
        }

        return self::utf8_substr( implode( "\n", $lines ), 0, self::META_BODY_LIMIT );
    }

    /**
     * Output Guard for Free Manual Phone Mode (DRAFT_READY):
     * Formats text, converts interactive buttons/lists to numbered options,
     * and preserves structured product card details + image URLs cleanly for copy/paste.
     */
    public static function format_for_manual_app( $body_text, $interactive = null, array $products = [], $category_card = null ) {
        $text = preg_replace( '/\*\*(.+?)\*\*/u', '*$1*', trim( (string) $body_text ) );
        $parts = [];
        if ( '' !== $text ) {
            $parts[] = $text;
        }

        // Append visual product card summaries (with image & link) when products exist.
        if ( ! empty( $products ) ) {
            $cards_text = [];
            foreach ( array_slice( $products, 0, self::MAX_PRODUCT_CARDS ) as $p ) {
                if ( ! is_array( $p ) || empty( $p['name'] ) ) {
                    continue;
                }
                $card = self::build_product_card_text( $p, true );
                $img  = self::clean_public_url( (string) ( $p['image'] ?? '' ) );
                if ( '' !== $img ) {
                    $card .= "\n🖼️ الصورة: " . $img;
                }
                $cards_text[] = $card;
            }
            if ( ! empty( $cards_text ) ) {
                $parts[] = implode( "\n\n──────────\n\n", $cards_text );
            }
        }
        if ( is_array( $category_card ) && ! empty( $category_card['title'] ) ) {
            $cat_url = self::clean_public_url( (string) ( $category_card['url'] ?? '' ) );
            if ( '' !== $cat_url && false === strpos( $text, $cat_url ) ) {
                $cat_cta = sanitize_text_field( (string) ( $category_card['cta_label'] ?? 'تصفح التصنيف' ) );
                $parts[] = '📂 *' . sanitize_text_field( (string) $category_card['title'] ) . "*\n" . $cat_cta . ': ' . $cat_url;
            }
        }

        // Convert Cloud API interactive buttons/lists to clean numbered choices (WhatsApp Business app cannot send interactive buttons).
        if ( is_array( $interactive ) ) {
            $opts = [];
            if ( ! empty( $interactive['buttons'] ) && is_array( $interactive['buttons'] ) ) {
                foreach ( $interactive['buttons'] as $btn ) {
                    $title = trim( (string) ( $btn['title'] ?? '' ) );
                    if ( '' !== $title ) {
                        $opts[] = $title;
                    }
                }
            } elseif ( ! empty( $interactive['rows'] ) && is_array( $interactive['rows'] ) ) {
                foreach ( $interactive['rows'] as $row ) {
                    $title = trim( (string) ( $row['title'] ?? '' ) );
                    if ( '' !== $title ) {
                        $opts[] = $title;
                    }
                }
            }
            if ( ! empty( $opts ) && false === strpos( $text, '1.' ) ) {
                $opt_lines = [ '📌 *الخيارات المتاحة:*' ];
                foreach ( $opts as $idx => $title ) {
                    $opt_lines[] = ( $idx + 1 ) . '. ' . $title;
                }
                $parts[] = implode( "\n", $opt_lines );
            }
        }

        return trim( preg_replace( "/\n{3,}/u", "\n\n", implode( "\n\n", $parts ) ) );
    }

    /**
     * Build ordered list of Meta WhatsApp Cloud API Graph message payloads.
     *
     * @param string $recipient
     * @param string $reply_text
     * @param array  $reply_data  Decoded payload from SA_WhatsApp_Reply
     * @param array  $opts        ['store_name' => string, 'send_product_cards' => bool]
     * @return array<int,array>
     */
    public static function build_cloud_api_messages( $recipient, $reply_text, array $reply_data = [], array $opts = [] ) {
        $to                 = preg_replace( '/[^0-9]/', '', (string) $recipient );
        $store_name         = sanitize_text_field( (string) ( $opts['store_name'] ?? $reply_data['store_name'] ?? '' ) );
        $send_product_cards = array_key_exists( 'send_product_cards', $opts ) ? ! empty( $opts['send_product_cards'] ) : true;
        $reply_text         = trim( preg_replace( '/\*\*(.+?)\*\*/u', '*$1*', (string) $reply_text ) );

        $products = [];
        if ( ! empty( $reply_data['products'] ) && is_array( $reply_data['products'] ) ) {
            $products = $reply_data['products'];
        } elseif ( ! empty( $reply_data['alternatives'] ) && is_array( $reply_data['alternatives'] ) ) {
            $products = $reply_data['alternatives'];
        }
        $products = array_values( array_filter( $products, function( $p ) {
            return is_array( $p ) && ! empty( $p['name'] );
        } ) );

        $category_card = is_array( $reply_data['category_card'] ?? null ) ? $reply_data['category_card'] : null;
        $interactive   = is_array( $reply_data['whatsapp_interactive'] ?? null ) ? $reply_data['whatsapp_interactive'] : null;

        $messages = [];

        // 1) Rich Product Image + CTA Cards via Meta Cloud API
        if ( $send_product_cards && ! empty( $products ) ) {
            // Send lead/summary text only if it contains meaningful narrative beyond repeating plain bullets,
            // or if this turn explains unavailability + alternatives ("عذراً... إليك البدائل").
            if ( '' !== $reply_text ) {
                $lead = self::extract_intro_summary( $reply_text, $products );
                if ( '' !== $lead ) {
                    $messages[] = self::text_payload( $to, $lead );
                }
            }

            $product_urls = [];
            foreach ( array_slice( $products, 0, self::MAX_PRODUCT_CARDS ) as $p ) {
                $messages[] = self::build_single_product_card_payload( $to, $p, $store_name );
                $p_u = self::clean_public_url( (string) ( $p['url'] ?? '' ) );
                if ( '' !== $p_u ) {
                    $product_urls[] = $p_u;
                }
            }

            if ( $category_card && ! empty( $category_card['title'] ) ) {
                $cat_url = self::clean_public_url( (string) ( $category_card['url'] ?? '' ) );
                if ( '' !== $cat_url && ! in_array( $cat_url, $product_urls, true ) ) {
                    $cat_img   = self::clean_public_url( (string) ( $category_card['image'] ?? '' ) );
                    $cta_label = sanitize_text_field( (string) ( $category_card['cta_label'] ?? 'تصفح التصنيف' ) );
                    $cat_body  = '📂 *' . sanitize_text_field( (string) $category_card['title'] ) . '*';
                    if ( ! empty( $category_card['subtitle'] ) ) {
                        $cat_body .= "\n" . sanitize_text_field( (string) $category_card['subtitle'] );
                    }
                    if ( ! empty( $category_card['product_count'] ) ) {
                        $cat_body .= "\n🛍️ " . absint( $category_card['product_count'] ) . ' منتج متاح';
                    }
                    $messages[] = self::cta_url_payload(
                        $to,
                        $cat_body,
                        $cat_url,
                        self::utf8_substr( $cta_label ?: 'تصفح التصنيف', 0, self::META_BTN_LIMIT ),
                        $cat_img,
                        $store_name
                    );
                }
            }

            return $messages;
        }

        // 2) Category Card with image & CTA button when browsing categories or exact match missing
        if ( $send_product_cards && $category_card && ! empty( $category_card['title'] ) ) {
            if ( '' !== $reply_text ) {
                $messages[] = self::text_payload( $to, $reply_text );
            }
            $cat_url = self::clean_public_url( (string) ( $category_card['url'] ?? '' ) );
            $cat_img = self::clean_public_url( (string) ( $category_card['image'] ?? '' ) );
            if ( '' !== $cat_url ) {
                $cta_label = sanitize_text_field( (string) ( $category_card['cta_label'] ?? 'عرض التصنيف' ) );
                $cat_body  = '📂 *' . sanitize_text_field( (string) $category_card['title'] ) . '*';
                if ( ! empty( $category_card['subtitle'] ) ) {
                    $cat_body .= "\n" . sanitize_text_field( (string) $category_card['subtitle'] );
                }
                if ( ! empty( $category_card['product_count'] ) ) {
                    $cat_body .= "\n🛍️ " . absint( $category_card['product_count'] ) . ' منتج متاح';
                }
                $messages[] = self::cta_url_payload( $to, $cat_body, $cat_url, self::utf8_substr( $cta_label ?: 'عرض التصنيف', 0, self::META_BTN_LIMIT ), $cat_img, $store_name );
                return $messages;
            }
        }

        // 3) Interactive Question (Buttons <= 3 or List <= 10)
        if ( $interactive && ! empty( $interactive['type'] ) ) {
            $body_for_interactive = trim( (string) ( $interactive['body'] ?? $reply_text ) );
            if ( '' === $body_for_interactive ) {
                $body_for_interactive = $reply_text ?: 'يرجى الاختيار من القائمة التالية:';
            }

            if ( 'button' === $interactive['type'] && ! empty( $interactive['buttons'] ) && is_array( $interactive['buttons'] ) ) {
                $buttons = [];
                foreach ( array_slice( $interactive['buttons'], 0, 3 ) as $idx => $btn ) {
                    $bid   = sanitize_text_field( (string) ( $btn['id'] ?? ( 'opt_' . ( $idx + 1 ) ) ) );
                    $title = self::utf8_substr( sanitize_text_field( (string) ( $btn['title'] ?? '' ) ), 0, self::META_BTN_LIMIT );
                    if ( '' === $title ) {
                        continue;
                    }
                    $buttons[] = [
                        'type'  => 'reply',
                        'reply' => [
                            'id'    => substr( $bid ?: ( 'opt_' . ( $idx + 1 ) ), 0, 256 ),
                            'title' => $title,
                        ],
                    ];
                }
                if ( ! empty( $buttons ) ) {
                    $messages[] = [
                        'messaging_product' => 'whatsapp',
                        'recipient_type'    => 'individual',
                        'to'                => $to,
                        'type'              => 'interactive',
                        'interactive'       => [
                            'type'   => 'button',
                            'body'   => [ 'text' => self::utf8_substr( $body_for_interactive, 0, self::META_BODY_LIMIT ) ],
                            'action' => [ 'buttons' => $buttons ],
                        ],
                    ];
                    return $messages;
                }
            }

            if ( 'list' === $interactive['type'] && ! empty( $interactive['rows'] ) && is_array( $interactive['rows'] ) ) {
                $rows = [];
                foreach ( array_slice( $interactive['rows'], 0, 10 ) as $idx => $r ) {
                    $rid   = sanitize_text_field( (string) ( $r['id'] ?? ( 'row_' . ( $idx + 1 ) ) ) );
                    $title = self::utf8_substr( sanitize_text_field( (string) ( $r['title'] ?? '' ) ), 0, self::META_ROW_LIMIT );
                    if ( '' === $title ) {
                        continue;
                    }
                    $rows[] = [
                        'id'    => substr( $rid ?: ( 'row_' . ( $idx + 1 ) ), 0, 200 ),
                        'title' => $title,
                    ];
                }
                if ( ! empty( $rows ) ) {
                    $messages[] = [
                        'messaging_product' => 'whatsapp',
                        'recipient_type'    => 'individual',
                        'to'                => $to,
                        'type'              => 'interactive',
                        'interactive'       => [
                            'type'   => 'list',
                            'body'   => [ 'text' => self::utf8_substr( $body_for_interactive, 0, self::META_BODY_LIMIT ) ],
                            'action' => [
                                'button'   => 'اختر الخيار',
                                'sections' => [
                                    [
                                        'title' => 'الخيارات المتاحة',
                                        'rows'  => $rows,
                                    ],
                                ],
                            ],
                        ],
                    ];
                    return $messages;
                }
            }
        }

        // 4) Standard Text Fallback (with link preview enabled when URL is present)
        if ( '' !== $reply_text ) {
            $messages[] = self::text_payload( $to, $reply_text );
        }
        return $messages;
    }

    /**
     * Build a single product Cloud API payload:
     *  - Image + URL -> interactive cta_url with image header + "عرض المنتج" button
     *  - Image only  -> image message with rich Arabic caption
     *  - URL only    -> interactive cta_url without image header
     *  - Neither     -> formatted text card
     */
    public static function build_single_product_card_payload( $to, array $p, $store_name = '' ) {
        $image = self::clean_public_url( (string) ( $p['image'] ?? '' ) );
        $url   = self::clean_public_url( (string) ( $p['url'] ?? '' ) );

        if ( '' !== $image && '' !== $url ) {
            $body = self::build_product_card_text( $p, false );
            return self::cta_url_payload( $to, $body, $url, 'عرض المنتج', $image, $store_name );
        }

        if ( '' !== $image ) {
            $caption = self::build_product_card_text( $p, true );
            return [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $to,
                'type'              => 'image',
                'image'             => [
                    'link'    => $image,
                    'caption' => self::utf8_substr( $caption, 0, self::META_CAPTION_LIMIT ),
                ],
            ];
        }

        if ( '' !== $url ) {
            $body = self::build_product_card_text( $p, false );
            return self::cta_url_payload( $to, $body, $url, 'عرض المنتج', '', $store_name );
        }

        return self::text_payload( $to, self::build_product_card_text( $p, false ) );
    }

    /**
     * Build a degraded fallback payload if Meta Graph API rejects media header / CTA interactive card
     * (for instance if an image CDN blocks Meta's media fetcher).
     */
    public static function downgrade_failed_card_payload( array $payload ) {
        $to   = (string) ( $payload['to'] ?? '' );
        $type = (string) ( $payload['type'] ?? '' );

        if ( 'interactive' === $type && 'cta_url' === ( $payload['interactive']['type'] ?? '' ) ) {
            $body_text = (string) ( $payload['interactive']['body']['text'] ?? '' );
            $cta_url   = (string) ( $payload['interactive']['action']['parameters']['url'] ?? '' );

            // First try dropping only the image header if it had one.
            if ( ! empty( $payload['interactive']['header']['image']['link'] ) && '' !== $cta_url ) {
                $copy = $payload;
                unset( $copy['interactive']['header'] );
                return $copy;
            }

            // Otherwise drop to clean text + URL preview.
            $txt = trim( $body_text . ( '' !== $cta_url ? "\n🔗 " . $cta_url : '' ) );
            return '' !== $txt ? self::text_payload( $to, $txt ) : null;
        }

        if ( 'image' === $type ) {
            $caption = trim( (string) ( $payload['image']['caption'] ?? '' ) );
            return '' !== $caption ? self::text_payload( $to, $caption ) : null;
        }

        if ( 'interactive' === $type ) {
            // Convert interactive button/list failure into numbered plain text.
            $body_text = (string) ( $payload['interactive']['body']['text'] ?? '' );
            $opts = [];
            foreach ( (array) ( $payload['interactive']['action']['buttons'] ?? [] ) as $btn ) {
                if ( ! empty( $btn['reply']['title'] ) ) {
                    $opts[] = $btn['reply']['title'];
                }
            }
            foreach ( (array) ( $payload['interactive']['action']['sections'][0]['rows'] ?? [] ) as $row ) {
                if ( ! empty( $row['title'] ) ) {
                    $opts[] = $row['title'];
                }
            }
            if ( ! empty( $opts ) ) {
                $lines = [ $body_text, '' ];
                foreach ( $opts as $i => $t ) {
                    $lines[] = ( $i + 1 ) . '. ' . $t;
                }
                return self::text_payload( $to, implode( "\n", $lines ) );
            }
            return '' !== $body_text ? self::text_payload( $to, $body_text ) : null;
        }

        return null;
    }

    public static function text_payload( $to, $body ) {
        $clean = trim( (string) $body );
        $has_url = ( false !== strpos( $clean, 'https://' ) || false !== strpos( $clean, 'http://' ) );
        return [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'text',
            'text'              => [
                'preview_url' => $has_url,
                'body'        => self::utf8_substr( $clean, 0, 4096 ),
            ],
        ];
    }

    public static function cta_url_payload( $to, $body, $url, $display_text = 'عرض المنتج', $image_url = '', $footer_text = '' ) {
        $interactive = [
            'type'   => 'cta_url',
            'body'   => [
                'text' => self::utf8_substr( trim( (string) $body ), 0, self::META_BODY_LIMIT ),
            ],
            'action' => [
                'name'       => 'cta_url',
                'parameters' => [
                    'display_text' => self::utf8_substr( sanitize_text_field( (string) $display_text ) ?: 'عرض المنتج', 0, self::META_BTN_LIMIT ),
                    'url'          => $url,
                ],
            ],
        ];

        if ( '' !== $image_url ) {
            $interactive['header'] = [
                'type'  => 'image',
                'image' => [ 'link' => $image_url ],
            ];
        }
        if ( '' !== trim( (string) $footer_text ) ) {
            $interactive['footer'] = [
                'text' => self::utf8_substr( sanitize_text_field( (string) $footer_text ), 0, 60 ),
            ];
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'interactive',
            'interactive'       => $interactive,
        ];
    }

    /**
     * Extract only the concise intro/unavailability sentence so visual cards don't repeat bullet lists twice.
     */
    private static function extract_intro_summary( $reply_text, array $products ) {
        $lines = preg_split( "/\r?\n/u", trim( (string) $reply_text ) );
        $intro = [];
        foreach ( (array) $lines as $line ) {
            $t = trim( $line );
            if ( '' === $t ) {
                if ( ! empty( $intro ) ) {
                    break;
                }
                continue;
            }
            if ( preg_match( '/^(?:•|\*|\d+\.)/u', $t ) || 0 === strpos( $t, 'http' ) || false !== strpos( $t, '🔗' ) ) {
                break;
            }
            // Also stop if the line mentions the first product name directly.
            $first_name = trim( (string) ( $products[0]['name'] ?? '' ) );
            $has_first = function_exists( 'mb_strpos' )
                ? mb_strpos( $t, $first_name, 0, 'UTF-8' )
                : strpos( $t, $first_name );
            if ( '' !== $first_name && false !== $has_first ) {
                break;
            }
            $intro[] = $t;
            if ( count( $intro ) >= 2 ) {
                break;
            }
        }
        return trim( implode( "\n", $intro ) );
    }

    public static function clean_public_url( $url ) {
        $url = trim( rawurldecode( (string) $url ) );
        if ( '' === $url ) {
            return '';
        }
        if ( ! preg_match( '#^https?://#i', $url ) ) {
            return '';
        }
        return function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url;
    }

    private static function utf8_substr( $str, $start, $len ) {
        return function_exists( 'mb_substr' )
            ? mb_substr( (string) $str, $start, $len, 'UTF-8' )
            : substr( (string) $str, $start, $len );
    }

    private static function utf8_len( $str ) {
        return function_exists( 'mb_strlen' )
            ? mb_strlen( (string) $str, 'UTF-8' )
            : strlen( (string) $str );
    }
}
