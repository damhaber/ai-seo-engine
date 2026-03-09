<?php
/**
 * AI SEO Engine — Schema Generator: Product (+ Offer + AggregateRating + Review)
 * Çıkış: geçerli JSON-LD (schema.org/Product)
 */

if (!defined('ABSPATH')) { exit; }

/** ---------------------------------------------------------------------------
 * Yardımcılar
 * --------------------------------------------------------------------------*/
if (!function_exists('aiseo_schema_clean_recursive')) {
    /**
     * null/boş değerleri ve boş dizileri temizler
     */
    function aiseo_schema_clean_recursive($v) {
        if (is_array($v)) {
            foreach ($v as $k => $vv) {
                $v[$k] = aiseo_schema_clean_recursive($vv);
                if ($v[$k] === null || $v[$k] === '' || (is_array($v[$k]) && empty($v[$k]))) {
                    unset($v[$k]);
                }
            }
            return $v;
        }
        return $v;
    }
}

if (!function_exists('aiseo_schema_text')) {
    function aiseo_schema_text($s) {
        return trim(wp_strip_all_tags((string)$s, true));
    }
}

if (!function_exists('aiseo_schema_image_obj')) {
    function aiseo_schema_image_obj($url, $w = 1200, $h = 1200) {
        if (!$url) return null;
        return array(
            '@type'  => 'ImageObject',
            'url'    => esc_url_raw($url),
            'width'  => (int)$w,
            'height' => (int)$h,
        );
    }
}

if (!function_exists('aiseo_wc_review_extract')) {
    /**
     * WooCommerce comments tabanlı son 3 yorumu Review formatına çevirir
     */
    function aiseo_wc_review_extract($post_id, $limit = 3) {
        $reviews = array();
        $args = array(
            'post_id' => $post_id,
            'number'  => $limit,
            'status'  => 'approve',
            'meta_query' => array(
                array(
                    'key'     => 'rating',
                    'compare' => 'EXISTS',
                )
            )
        );
        $comments = get_comments($args);
        if (!$comments) return $reviews;

        foreach ($comments as $c) {
            $rating = get_comment_meta($c->comment_ID, 'rating', true);
            $rating = $rating !== '' ? (float)$rating : null;
            $reviews[] = aiseo_schema_clean_recursive(array(
                '@type'         => 'Review',
                'reviewRating'  => $rating ? array(
                    '@type'       => 'Rating',
                    'ratingValue' => $rating,
                    'bestRating'  => 5,
                    'worstRating' => 1,
                ) : null,
                'author'        => array(
                    '@type' => 'Person',
                    'name'  => aiseo_schema_text($c->comment_author ?: __('Anonim', 'ai-seo-engine')),
                ),
                'datePublished' => mysql2date(DATE_W3C, $c->comment_date_gmt, false),
                'reviewBody'    => aiseo_schema_text($c->comment_content),
            ));
        }
        return $reviews;
    }
}

/** ---------------------------------------------------------------------------
 * WooCommerce var mı? Ürün verisini oku
 * --------------------------------------------------------------------------*/
if (!function_exists('aiseo_wc_product_payload')) {
    function aiseo_wc_product_payload($post_id) {
        if (!class_exists('WC_Product')) return null;

        $product = function_exists('wc_get_product') ? wc_get_product($post_id) : null;
        if (!$product) return null;

        // Temel
        $name  = aiseo_schema_text($product->get_name());
        $sku   = aiseo_schema_text($product->get_sku());
        $desc  = aiseo_schema_text($product->get_short_description() ?: $product->get_description());
        $url   = get_permalink($post_id);
        $img   = get_the_post_thumbnail_url($post_id, 'full');

        // Fiyat & para
        $price      = $product->get_price();
        $currency   = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : get_option('woocommerce_currency', 'USD');
        $sale_to_ts = (int) get_post_meta($post_id, '_sale_price_dates_to', true);
        $priceValidUntil = $sale_to_ts ? date(DATE_W3C, $sale_to_ts) : null;

        // Stok
        $stock_status = $product->get_stock_status(); // instock|outofstock|onbackorder
        $availability = null;
        if ($stock_status === 'instock')     $availability = 'https://schema.org/InStock';
        elseif ($stock_status === 'outofstock') $availability = 'https://schema.org/OutOfStock';
        elseif ($stock_status === 'onbackorder')$availability = 'https://schema.org/PreOrder';

        // Rating
        $avg   = (float) $product->get_average_rating();
        $count = (int)   $product->get_rating_count();

        // Marka (varsa basit meta)
        $brand = aiseo_schema_text(get_post_meta($post_id, '_brand', true));

        // Reviews
        $reviews = aiseo_wc_review_extract($post_id, 3);

        $payload = array(
            'name'        => $name,
            'description' => $desc,
            'sku'         => $sku ?: null,
            'image'       => aiseo_schema_image_obj($img),
            'url'         => esc_url_raw($url),
            'brand'       => $brand ? array('@type'=>'Brand','name'=>$brand) : null,
            'offers'      => array(
                '@type'           => 'Offer',
                'price'           => $price !== '' ? (float)$price : null,
                'priceCurrency'   => $currency ?: null,
                'availability'    => $availability,
                'url'             => esc_url_raw($url),
                'priceValidUntil' => $priceValidUntil ?: null,
            ),
            'aggregateRating' => ($count > 0) ? array(
                '@type'       => 'AggregateRating',
                'ratingValue' => $avg,
                'reviewCount' => $count,
                'bestRating'  => 5,
                'worstRating' => 1,
            ) : null,
            'review' => !empty($reviews) ? $reviews : null,
        );

        return aiseo_schema_clean_recursive($payload);
    }
}

/** ---------------------------------------------------------------------------
 * WooCommerce yoksa basit ürün şeması (post olarak)
 * --------------------------------------------------------------------------*/
if (!function_exists('aiseo_wp_product_payload')) {
    function aiseo_wp_product_payload($post_id) {
        $post = get_post($post_id);
        if (!$post || $post->post_status !== 'publish') {
            return null;
        }
        $title   = aiseo_schema_text(get_the_title($post));
        $excerpt = has_excerpt($post) ? aiseo_schema_text(get_the_excerpt($post)) : aiseo_schema_text(wp_trim_words(wp_strip_all_tags($post->post_content, true), 35));
        $url     = get_permalink($post);
        $img     = get_the_post_thumbnail_url($post, 'full');

        // Basit fiyat/para bilgisi (eğer özel alan olarak tutuluyorsa)
        $price    = get_post_meta($post_id, '_price', true);
        $currency = get_post_meta($post_id, '_currency', true);

        // Basit stok/sku/brand
        $sku      = get_post_meta($post_id, '_sku', true);
        $brand    = get_post_meta($post_id, '_brand', true);

        $payload = array(
            'name'        => $title,
            'description' => $excerpt,
            'sku'         => $sku ? aiseo_schema_text($sku) : null,
            'image'       => aiseo_schema_image_obj($img),
            'url'         => esc_url_raw($url),
            'brand'       => $brand ? array('@type'=>'Brand','name'=>aiseo_schema_text($brand)) : null,
            'offers'      => ($price !== '') ? array(
                '@type'         => 'Offer',
                'price'         => (float)$price,
                'priceCurrency' => $currency ?: 'USD',
                'url'           => esc_url_raw($url),
            ) : null,
        );

        return aiseo_schema_clean_recursive($payload);
    }
}

/** ---------------------------------------------------------------------------
 * Ana Üretici
 * --------------------------------------------------------------------------*/
if (!function_exists('aiseo_schema_product')) {
    /**
     * @param int $post_id
     * @return array JSON-LD Product
     */
    function aiseo_schema_product(int $post_id): array {
        // Önce WooCommerce dene
        $payload = aiseo_wc_product_payload($post_id);

        // WC yoksa / ürün değilse WP fallback
        if (!$payload) {
            $payload = aiseo_wp_product_payload($post_id);
        }

        if (!$payload) {
            return []; // zarif boş
        }

        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Product',
        ) + $payload;

        return aiseo_schema_clean_recursive($schema);
    }
}
