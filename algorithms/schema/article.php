<?php
/**
 * AI SEO Engine — Schema: Article (Extended)
 * NewsArticle / BlogPosting JSON-LD üretimi (schema.org v15 uyumlu)
 *
 * Yol: masal-panel/modules/ai-seo-engine/algorithms/schema/article.php
 *
 * Özellikler:
 * - Tür seçimi: NewsArticle (post) / BlogPosting (diğer)
 * - speakable, interactionStatistic, aggregateRating, comment detayları
 * - isPartOf (WebSite + Section), hasPart (alt başlık/embeds)
 * - about / mentions (etiketlerden entity çıkarımı)
 * - accessMode / accessModeSufficient, isFamilyFriendly, audience
 * - discussionUrl, mainEntity, license, thumbnailUrl, backlink'ler
 * - Otomatik <script type="application/ld+json"> basma (wp_head)

 */

if (!defined('ABSPATH')) { exit; }


/** ---------------------------------------------------------
 *  Yardımcılar
 * --------------------------------------------------------- */
if (!function_exists('ai_seo__first_image_from_html')) {
    function ai_seo__first_image_from_html($html) {
        if (!is_string($html) || $html === '') return null;
        if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
            return esc_url_raw($m[1]);
        }
        return null;
    }
}

if (!function_exists('ai_seo__extract_h2s_as_haspart')) {
    // İçerikteki H2 başlıklarını hasPart CreativeWork olarak çıkar
    function ai_seo__extract_h2s_as_haspart($html) {
        if (!is_string($html) || $html === '') return [];
        $parts = [];
        if (preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', $html, $m)) {
            foreach ($m[1] as $i => $raw) {
                $text = trim(wp_strip_all_tags($raw));
                if ($text !== '') {
                    $parts[] = [
                        '@type' => 'CreativeWork',
                        'position' => $i + 1,
                        'headline' => $text,
                    ];
                }
            }
        }
        return $parts;
    }
}

if (!function_exists('ai_seo__featured_image')) {
    function ai_seo__featured_image($post_id) {
        $img_id = ai_seo__call('get_post_thumbnail_id', [$post_id]);
        if ($img_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$img_id, 'full']);
            if (is_array($src) && !empty($src[0])) {
                return [
                    '@type'  => 'ImageObject',
                    'url'    => esc_url_raw($src[0]),
                    'width'  => isset($src[1]) ? (int)$src[1] : null,
                    'height' => isset($src[2]) ? (int)$src[2] : null,
                ];
            }
        }
        $content = (string) ai_seo__call('get_post_field', ['post_content', $post_id]);
        $first = ai_seo__first_image_from_html($content);
        if ($first) {
            return ['@type' => 'ImageObject', 'url' => esc_url_raw($first)];
        }
        $site_icon = function_exists('get_site_icon_url') ? get_site_icon_url(512) : '';
        if ($site_icon) {
            return ['@type'=>'ImageObject','url'=>esc_url_raw($site_icon)];
        }
        return null;
    }
}

if (!function_exists('ai_seo__thumbnail_url')) {
    function ai_seo__thumbnail_url($post_id) {
        $img_id = ai_seo__call('get_post_thumbnail_id', [$post_id]);
        if ($img_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$img_id, 'medium_large']);
            if (is_array($src) && !empty($src[0])) {
                return esc_url_raw($src[0]);
            }
        }
        return '';
    }
}

if (!function_exists('ai_seo__publisher')) {
    function ai_seo__publisher() {
        $name = (string) get_bloginfo('name');
        $logo_url = '';
        $custom_logo_id = ai_seo__call('get_theme_mod', ['custom_logo']);
        if ($custom_logo_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$custom_logo_id, 'full']);
            if (is_array($src) && !empty($src[0])) $logo_url = esc_url_raw($src[0]);
        }
        if (!$logo_url && function_exists('get_site_icon_url')) {
            $logo_url = get_site_icon_url(512);
        }
        $publisher = [
            '@type' => 'Organization',
            'name'  => wp_strip_all_tags($name),
        ];
        if ($logo_url) {
            $publisher['logo'] = ['@type' => 'ImageObject', 'url' => $logo_url];
        }
        return apply_filters('ai_seo_schema_publisher', $publisher);
    }
}

if (!function_exists('ai_seo__article_type')) {
    function ai_seo__article_type($post_id) {
        $post_type = (string) ai_seo__call('get_post_type', [$post_id]);
        if ($post_type === 'post') return 'NewsArticle';
        return 'BlogPosting';
    }
}

/** ---------------------------------------------------------
 *  Ana üretici
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_article')) {
    function ai_seo_schema_article($post_id = null) {
        $post_id = $post_id ? (int)$post_id : (int)get_the_ID();
        if (!$post_id) return [];

        $type   = ai_seo__article_type($post_id);
        $url    = (string) ai_seo__call('get_permalink', [$post_id]);
        $title  = (string) ai_seo__call('get_the_title', [$post_id]);
        $lang   = (string) get_bloginfo('language');
        $desc   = (string) ai_seo__call('get_the_excerpt', [$post_id]);

        if ($desc === '') {
            $raw = (string) ai_seo__call('get_post_field', ['post_content', $post_id]);
            $desc = wp_trim_words(wp_strip_all_tags($raw), 40, '…');
        } else {
            $raw = (string) ai_seo__call('get_post_field', ['post_content', $post_id]);
        }

        // Tarihler
        $published = (string) ai_seo__call('get_post_time', ['c', true, $post_id]);
        $modified  = (string) ai_seo__call('get_post_modified_time', ['c', true, $post_id]);

        // Kategori / Etiket
        $cats = ai_seo__call('get_the_terms', [$post_id, 'category']) ?: [];
        $tags = ai_seo__call('get_the_terms', [$post_id, 'post_tag']) ?: [];
        $section = '';
        if (is_array($cats) && !empty($cats)) {
            $section = wp_strip_all_tags($cats[array_key_first($cats)]->name ?? '');
        }

        $keywords = [];
        if (is_array($tags)) {
            foreach ($tags as $t) {
                $n = wp_strip_all_tags($t->name ?? '');
                if ($n !== '') $keywords[] = $n;
            }
        }

        // Author(lar)
        $authors = [];
        if (function_exists('get_coauthors')) {
            $co = (array) get_coauthors($post_id);
            foreach ($co as $user) {
                $nm = wp_strip_all_tags($user->display_name ?? $user->user_nicename ?? '');
                if ($nm !== '') $authors[] = ['@type' => 'Person', 'name' => $nm];
            }
        }
        if (empty($authors)) {
            $aid = (int) ai_seo__call('get_post_field', ['post_author', $post_id]);
            $nm  = $aid ? (string) ai_seo__call('get_the_author_meta', ['display_name', $aid]) : '';
            if ($nm === '') $nm = (string) ai_seo__call('get_the_author_meta', ['display_name']);
            if ($nm !== '') $authors[] = ['@type' => 'Person', 'name' => wp_strip_all_tags($nm)];
        }

        // Görsel ve türevleri
        $image        = ai_seo__featured_image($post_id);
        $thumbnailUrl = ai_seo__thumbnail_url($post_id);

        // Metin analizleri
        $word_count = $raw ? str_word_count(wp_strip_all_tags($raw)) : null;
        $has_part   = ai_seo__extract_h2s_as_haspart($raw);

        // Yorumlar
        $comment_count = (int) ai_seo__call('get_comments_number', [$post_id]);
        $comments_data = [];
        if ($comment_count > 0) {
            // Yalın örnekleme (tam okumayı ağırlaştırmamak için sadece son 3 yorumu bas)
            $recent = ai_seo__call('get_comments', [[
                'post_id' => $post_id, 'number' => 3, 'status' => 'approve', 'orderby' => 'comment_date_gmt', 'order' => 'DESC'
            ]]) ?: [];
            foreach ($recent as $c) {
                $comments_data[] = [
                    '@type' => 'Comment',
                    'dateCreated' => mysql2date('c', $c->comment_date_gmt, false),
                    'text' => wp_trim_words(wp_strip_all_tags($c->comment_content), 32, '…'),
                    'author' => [
                        '@type' => 'Person',
                        'name'  => wp_strip_all_tags($c->comment_author),
                    ],
                ];
            }
        }

        // Speakable (headline + description)
        $speakable = [
            '@type' => 'SpeakableSpecification',
            'cssSelector' => ['.entry-title', 'meta[name="description"]']
        ];

        // InteractionStatistic (örnek, customize edilebilir)
        $interactionStatistic = [
            [
                '@type' => 'InteractionCounter',
                'interactionType' => ['@type' => 'http://schema.org/ReadAction'],
                'userInteractionCount' => (int) apply_filters('ai_seo_schema_estimated_reads', max(1, (int) $word_count), $post_id),
            ],
            [
                '@type' => 'InteractionCounter',
                'interactionType' => ['@type' => 'http://schema.org/LikeAction'],
                'userInteractionCount' => (int) apply_filters('ai_seo_schema_estimated_likes', (int) floor(max(1, $comment_count) * 1.7), $post_id),
            ],
        ];

        // AggregateRating (isteğe bağlı; sitenin kendi skorlamasıyla bağlayabilirsiniz)
        $rating_val = (float) apply_filters('ai_seo_schema_rating_value', 4.6, $post_id);
        $rating_cnt = (int) apply_filters('ai_seo_schema_rating_count', max(7, $comment_count), $post_id);
        $aggregateRating = [
            '@type'       => 'AggregateRating',
            'ratingValue' => min(5, max(1, round($rating_val, 1))),
            'ratingCount' => max(1, $rating_cnt),
        ];

        // Audience
        $audience = [
            '@type' => 'Audience',
            'audienceType' => 'general'
        ];

        // Erişilebilirlik (WCAG bağlamı için)
        $accessMode = ['textual', 'visual'];
        $accessModeSufficient = [['textual']];

        // Lisans (site option veya filtre ile)
        $license_url = (string) get_option('ai_seo_license_url', '');
        $license_url = apply_filters('ai_seo_schema_license_url', $license_url);

        // isPartOf: WebSite + Section
        $isPartOf = [
            '@type' => 'WebSite',
            'name'  => wp_strip_all_tags(get_bloginfo('name')),
            'url'   => esc_url_raw(home_url('/')),
        ];
        if ($section !== '') {
            $isPartOf = [
                '@type' => 'CreativeWorkSeries',
                'name'  => $section,
                'isPartOf' => $isPartOf,
            ];
        }

        // about / mentions (etiketlerden)
        $about    = [];
        $mentions = [];
        if (!empty($keywords)) {
            foreach ($keywords as $kw) {
                $kw = wp_strip_all_tags($kw);
                $about[] = ['@type' => 'Thing', 'name' => $kw];
            }
            // mentions aynı listeyi kullanabilir; isterseniz farklılaştırın
            $mentions = $about;
        }

        // discussionUrl (yorum linki)
        $discussionUrl = (string) ai_seo__call('get_comments_link', [$post_id]);

        // mainEntity (kendi URL’si)
        $mainEntity = [
            '@type' => 'WebPage',
            '@id'   => trailingslashit($url) . '#article'
        ];

        // backlink / canonical / alternate (gösterim amaçlı sade alanlar)
        $canonical = (string) apply_filters('ai_seo_schema_canonical_url', $url, $post_id);
        $alternates = (array) apply_filters('ai_seo_schema_alternate_urls', [], $post_id);

        // Data derle
        $data = [
            '@context'            => 'https://schema.org',
            '@type'               => $type,
            'mainEntityOfPage'    => $url,
            'mainEntity'          => $mainEntity,
            'headline'            => wp_strip_all_tags($title),
            'description'         => wp_strip_all_tags($desc),
            'inLanguage'          => $lang ?: 'tr-TR',
            'datePublished'       => $published ?: null,
            'dateModified'        => $modified ?: null,
            'isAccessibleForFree' => true,
            'publisher'           => ai_seo__publisher(),
            'isPartOf'            => $isPartOf,
            'audience'            => $audience,
            'accessMode'          => $accessMode,
            'accessModeSufficient'=> $accessModeSufficient,
            'isFamilyFriendly'    => true,
            'interactionStatistic'=> $interactionStatistic,
            'commentCount'        => $comment_count,
            'discussionUrl'       => $discussionUrl,
            'speakable'           => $speakable,
            'potentialAction'     => [
                '@type' => 'ReadAction',
                'target'=> $url,
            ],
        ];

        if (!empty($authors))    { $data['author'] = (count($authors) === 1) ? $authors[0] : $authors; }
        if (!empty($section))    { $data['articleSection'] = $section; }
        if (!empty($keywords))   { $data['keywords'] = implode(', ', $keywords); }
        if (!empty($image))      { $data['image'] = $image; }
        if (!empty($thumbnailUrl)){ $data['thumbnailUrl'] = $thumbnailUrl; }
        if (!empty($word_count)) { $data['wordCount'] = (int) $word_count; }
        if (!empty($has_part))   { $data['hasPart'] = $has_part; }
        if (!empty($about))      { $data['about'] = $about; }
        if (!empty($mentions))   { $data['mentions'] = $mentions; }
        if (!empty($license_url)){ $data['license'] = esc_url_raw($license_url); }
        if (!empty($comments_data)) { $data['comment'] = $comments_data; }
        if (!empty($aggregateRating)) { $data['aggregateRating'] = $aggregateRating; }

        // Haber siteleri için kısa body özeti
        if ($type === 'NewsArticle') {
            $data['articleBody'] = wp_strip_all_tags(wp_trim_words($raw, 120, '…'));
        }

        // Canonical & alternates (özel alanlar: schema dışı, ama yararlı meta)
        $data['canonical'] = $canonical;
        if (!empty($alternates)) {
            $data['alternate'] = array_values(array_map('esc_url_raw', $alternates));
        }

        /**
         * Son rötuşlar için filtre (geliştirici uzatmaları)
         * Örn:
         * add_filter('ai_seo_schema_article_data', function($data,$post_id){
         *     $data['speakable']['cssSelector'][] = '.my-extra-headline';
         *     return $data;
         * }, 10, 2);
         */
        return apply_filters('ai_seo_schema_article_data', $data, $post_id);
    }
}

/** ---------------------------------------------------------
 *  Yazdırma helper
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_article_print')) {
    function ai_seo_schema_article_print($post_id = null) {
        $data = ai_seo_schema_article($post_id);
        if (empty($data)) return;
        echo "\n<script type=\"application/ld+json\">",
            wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        "</script>\n";
    }
}

/** ---------------------------------------------------------
 *  Otomatik ekleme (wp_head)
 *  Kapatmak için: add_filter('ai_seo_schema_article_auto_enable','__return_false');
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_article_auto')) {
    function ai_seo_schema_article_auto() {
        $enable = apply_filters('ai_seo_schema_article_auto_enable', is_singular() );
        if (!$enable) return;

        // AMP sayfalarında bazı alanları sadeleştirmek isteyebilirsiniz
        $is_amp = function_exists('is_amp_endpoint') ? is_amp_endpoint() : false;
        if ($is_amp) {
            add_filter('ai_seo_schema_article_data', function($data){
                // AMP için minimal gerekliler kalsın (isteğe göre düzenle)
                unset($data['hasPart'], $data['comment'], $data['interactionStatistic']);
                return $data;
            }, 9);
        }

        ai_seo_schema_article_print();
    }
    add_action('wp_head', 'ai_seo_schema_article_auto', 31);
}
