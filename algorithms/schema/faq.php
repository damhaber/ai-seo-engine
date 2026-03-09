<?php
/**
 * AI SEO Engine — Schema: FAQ (Extended, schema.org v15)
 *
 * Yol: masal-panel/modules/ai-seo-engine/algorithms/schema/faq.php
 * Amaç: FAQPage JSON-LD üretir; Question/Answer çiftlerini otomatik çıkarır veya meta üzerinden okur.
 *
 * Destekler:
 *  - name, description, inLanguage, mainEntity (Question/Answer dizisi)
 *  - JSON meta (_faq_data) veya içerikteki <h2> + <p> deseninden otomatik tespit
 *  - author, publisher, isPartOf, speakable, potentialAction
 *  - Otomatik wp_head ekleme (AMP sadeleştirme dahil)
 */

if (!defined('ABSPATH')) { exit; }



if (!function_exists('ai_seo__publisher_org')) {
    function ai_seo__publisher_org() {
        $name = (string)get_bloginfo('name');
        $logo_url = '';
        $custom_logo_id = ai_seo__call('get_theme_mod', ['custom_logo']);
        if ($custom_logo_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$custom_logo_id, 'full']);
            if (is_array($src) && !empty($src[0])) $logo_url = esc_url_raw($src[0]);
        }
        if (!$logo_url && function_exists('get_site_icon_url')) $logo_url = get_site_icon_url(512);
        $org = ['@type'=>'Organization','name'=>wp_strip_all_tags($name)];
        if ($logo_url) $org['logo']=['@type'=>'ImageObject','url'=>$logo_url];
        return apply_filters('ai_seo_schema_faq_publisher', $org);
    }
}

/** ---------------------------------------------------------
 *  Ana üretici
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_faq')) {
    function ai_seo_schema_faq($post_id = null) {
        $post_id = $post_id ? (int)$post_id : (int)get_the_ID();
        if (!$post_id) return [];

        $url   = (string)ai_seo__call('get_permalink', [$post_id]);
        $title = (string)ai_seo__call('get_the_title', [$post_id]);
        $lang  = (string)get_bloginfo('language') ?: 'tr-TR';
        $desc  = (string)ai_seo__call('get_the_excerpt', [$post_id]);
        $raw   = (string)ai_seo__call('get_post_field', ['post_content', $post_id]);
        if ($desc==='') $desc = wp_trim_words(wp_strip_all_tags($raw), 40, '…');

        // Meta tabanlı soru-cevap
        $faq_meta = get_post_meta($post_id, '_faq_data', true);
        $mainEntity = [];

        if (is_array($faq_meta) && !empty($faq_meta)) {
            foreach ($faq_meta as $i => $item) {
                $q = wp_strip_all_tags($item['question'] ?? '');
                $a = wp_strip_all_tags($item['answer'] ?? '');
                if ($q && $a) {
                    $mainEntity[] = [
                        '@type' => 'Question',
                        'name' => $q,
                        'acceptedAnswer' => [ '@type'=>'Answer','text'=>$a ],
                    ];
                }
            }
        } else {
            // İçerikten otomatik çıkarım: <h2>Soru</h2><p>Cevap</p>
            if (preg_match_all('/<h2[^>]*>(.*?)<\/h2>\s*<p[^>]*>(.*?)<\/p>/is', $raw, $m, PREG_SET_ORDER)) {
                foreach ($m as $pair) {
                    $q = wp_strip_all_tags($pair[1] ?? '');
                    $a = wp_strip_all_tags($pair[2] ?? '');
                    if ($q && $a) {
                        $mainEntity[] = [
                            '@type'=>'Question','name'=>$q,
                            'acceptedAnswer'=>['@type'=>'Answer','text'=>$a],
                        ];
                    }
                }
            }
        }

        // Author
        $aid = (int)ai_seo__call('get_post_field', ['post_author', $post_id]);
        $aname = $aid ? (string)ai_seo__call('get_the_author_meta', ['display_name', $aid]) : '';
        $author = ['@type'=>'Person','name'=>wp_strip_all_tags($aname ?: 'Yazar')];

        $publisher = ai_seo__publisher_org();

        // speakable ve action
        $speakable = [ '@type'=>'SpeakableSpecification','cssSelector'=>['.entry-title','meta[name="description"]'] ];
        $potentialAction = [ '@type'=>'ReadAction','target'=>$url ];

        $data = [
            '@context'        => 'https://schema.org',
            '@type'           => 'FAQPage',
            'name'            => wp_strip_all_tags($title),
            'description'     => wp_strip_all_tags($desc),
            'inLanguage'      => $lang,
            'author'          => $author,
            'publisher'       => $publisher,
            'mainEntity'      => $mainEntity,
            'isPartOf'        => [ '@type'=>'WebSite','name'=>wp_strip_all_tags(get_bloginfo('name')),'url'=>esc_url_raw(home_url('/')) ],
            'mainEntityOfPage'=> $url,
            'speakable'       => $speakable,
            'potentialAction' => $potentialAction,
        ];

        return apply_filters('ai_seo_schema_faq_data', $data, $post_id);
    }
}

/** ---------------------------------------------------------
 *  Yazdırma helper
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_faq_print')) {
    function ai_seo_schema_faq_print($post_id = null) {
        $data = ai_seo_schema_faq($post_id);
        if (empty($data)) return;
        echo "\n<script type=\"application/ld+json\">",
            wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        "</script>\n";
    }
}

/** ---------------------------------------------------------
 *  Otomatik ekleme (wp_head)
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_faq_auto')) {
    function ai_seo_schema_faq_auto() {
        $enable = apply_filters('ai_seo_schema_faq_auto_enable', is_singular() );
        if (!$enable) return;
        ai_seo_schema_faq_print();
    }
    add_action('wp_head', 'ai_seo_schema_faq_auto', 35);
}

// Örnek meta:
// update_post_meta($id,'_faq_data',[ ['question'=>'S1','answer'=>'C1'], ['question'=>'S2','answer'=>'C2'] ]);
