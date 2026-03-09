<?php
/**
 * AI SEO Engine — Schema: HowTo (Extended, schema.org v15)
 *
 * Yol: masal-panel/modules/ai-seo-engine/algorithms/schema/howto.php
 * Amaç: HowTo JSON-LD üretir; adım adım işlemleri, süre, araç, malzeme, görsel ve talimatları içerir.
 *
 * Desteklenen alanlar:
 *  - name, description, totalTime (ISO 8601), estimatedCost, supply, tool, step[]
 *  - image, thumbnailUrl, video (VideoObject bağlantısı), author, publisher, isPartOf
 *  - keywords, category, difficulty, inLanguage
 *  - speakable, potentialAction (ReadAction/FollowAction)
 *  - wp_head'e otomatik ekleme (isteğe bağlı AMP sadeleştirme)
 */

if (!defined('ABSPATH')) { exit; }



if (!function_exists('ai_seo__featured_image_obj')) {
    function ai_seo__featured_image_obj($post_id) {
        $img_id = ai_seo__call('get_post_thumbnail_id', [$post_id]);
        if ($img_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$img_id, 'full']);
            if (is_array($src) && !empty($src[0])) {
                return [ '@type'=>'ImageObject','url'=>esc_url_raw($src[0]),'width'=>(int)$src[1],'height'=>(int)$src[2] ];
            }
        }
        return null;
    }
}

if (!function_exists('ai_seo__publisher_org')) {
    function ai_seo__publisher_org() {
        $name = (string) get_bloginfo('name');
        $logo_url = '';
        $custom_logo_id = ai_seo__call('get_theme_mod', ['custom_logo']);
        if ($custom_logo_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$custom_logo_id, 'full']);
            if (is_array($src) && !empty($src[0])) $logo_url = esc_url_raw($src[0]);
        }
        if (!$logo_url && function_exists('get_site_icon_url')) $logo_url = get_site_icon_url(512);
        $org = ['@type'=>'Organization','name'=>wp_strip_all_tags($name)];
        if ($logo_url) $org['logo'] = ['@type'=>'ImageObject','url'=>$logo_url];
        return apply_filters('ai_seo_schema_howto_publisher', $org);
    }
}

/** ---------------------------------------------------------
 *  ISO8601 Süre üretimi (saat, dakika, saniye)
 * --------------------------------------------------------- */
if (!function_exists('ai_seo__iso8601_duration')) {
    function ai_seo__iso8601_duration($minutes) {
        if (!$minutes) return '';
        $minutes = (int) $minutes;
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        $out = 'PT';
        if ($h > 0) $out .= $h.'H';
        if ($m > 0) $out .= $m.'M';
        if ($h==0 && $m==0) $out .= '1M';
        return $out;
    }
}

/** ---------------------------------------------------------
 *  Ana üretici
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_howto')) {
    function ai_seo_schema_howto($post_id = null) {
        $post_id = $post_id ? (int)$post_id : (int) get_the_ID();
        if (!$post_id) return [];

        $url   = (string) ai_seo__call('get_permalink', [$post_id]);
        $title = (string) ai_seo__call('get_the_title', [$post_id]);
        $lang  = (string) get_bloginfo('language') ?: 'tr-TR';
        $desc  = (string) ai_seo__call('get_the_excerpt', [$post_id]);
        $raw   = (string) ai_seo__call('get_post_field', ['post_content', $post_id]);
        if ($desc === '') $desc = wp_trim_words(wp_strip_all_tags($raw), 40, '…');

        // Görsel
        $image = ai_seo__featured_image_obj($post_id);

        // Meta veriler
        $difficulty = get_post_meta($post_id, '_howto_difficulty', true) ?: 'Medium';
        $time_min   = get_post_meta($post_id, '_howto_time_minutes', true);
        $cost_val   = get_post_meta($post_id, '_howto_cost_value', true);
        $cost_cur   = get_post_meta($post_id, '_howto_cost_currency', true) ?: 'TRY';

        $supplies   = (array) get_post_meta($post_id, '_howto_supplies', true);
        $tools      = (array) get_post_meta($post_id, '_howto_tools', true);

        // Steps (gövde içi <h2> veya JSON meta _howto_steps)
        $steps_meta = get_post_meta($post_id, '_howto_steps', true);
        $steps = [];
        if (is_array($steps_meta) && !empty($steps_meta)) {
            foreach ($steps_meta as $i=>$s) {
                $steps[] = [
                    '@type' => 'HowToStep',
                    'position' => $i+1,
                    'name' => wp_strip_all_tags($s['name'] ?? 'Adım '.($i+1)),
                    'text' => wp_strip_all_tags($s['text'] ?? ''),
                ];
            }
        } else {
            if (preg_match_all('/<h2[^>]*>(.*?)<\/h2>/is', $raw, $m)) {
                foreach ($m[1] as $i=>$t) {
                    $steps[] = [ '@type'=>'HowToStep','position'=>$i+1,'name'=>wp_strip_all_tags($t) ];
                }
            }
        }

        // supply/tool JSON-LD
        $supplyList = [];
        foreach ($supplies as $s) {
            $supplyList[] = [ '@type'=>'HowToSupply', 'name'=>wp_strip_all_tags($s) ];
        }
        $toolList = [];
        foreach ($tools as $t) {
            $toolList[] = [ '@type'=>'HowToTool', 'name'=>wp_strip_all_tags($t) ];
        }

        // Author
        $aid = (int) ai_seo__call('get_post_field', ['post_author', $post_id]);
        $aname = $aid ? (string) ai_seo__call('get_the_author_meta', ['display_name', $aid]) : '';
        $author = ['@type'=>'Person','name'=>wp_strip_all_tags($aname ?: 'Yazar')];

        // Publisher
        $publisher = ai_seo__publisher_org();

        // Keywords / Category
        $cats = ai_seo__call('get_the_terms', [$post_id, 'category']) ?: [];
        $genre = '';
        if (is_array($cats) && !empty($cats)) $genre = wp_strip_all_tags($cats[array_key_first($cats)]->name ?? '');
        $tags = ai_seo__call('get_the_terms', [$post_id, 'post_tag']) ?: [];
        $keywords = [];
        foreach ($tags as $t) {
            $kw = wp_strip_all_tags($t->name ?? '');
            if ($kw!=='') $keywords[] = $kw;
        }

        // speakable
        $speakable = [ '@type'=>'SpeakableSpecification','cssSelector'=>['.entry-title','meta[name="description"]'] ];

        // potentialAction
        $potentialAction = [ '@type'=>'ReadAction','target'=>$url ];

        // totalTime / estimatedCost
        $totalTime = ai_seo__iso8601_duration($time_min);
        $estimatedCost = !empty($cost_val) ? [ '@type'=>'MonetaryAmount','currency'=>$cost_cur,'value'=>(float)$cost_val ] : null;

        // Derle
        $data = [
            '@context'        => 'https://schema.org',
            '@type'           => 'HowTo',
            'name'            => wp_strip_all_tags($title),
            'description'     => wp_strip_all_tags($desc),
            'inLanguage'      => $lang,
            'difficulty'      => $difficulty,
            'totalTime'       => $totalTime,
            'publisher'       => $publisher,
            'author'          => $author,
            'isFamilyFriendly'=> true,
            'isPartOf'        => [ '@type'=>'WebSite','name'=>wp_strip_all_tags(get_bloginfo('name')),'url'=>esc_url_raw(home_url('/')) ],
            'mainEntityOfPage'=> $url,
            'speakable'       => $speakable,
            'potentialAction' => $potentialAction,
        ];

        if ($image) $data['image'] = $image;
        if (!empty($genre)) $data['category'] = $genre;
        if (!empty($keywords)) $data['keywords'] = implode(', ', $keywords);
        if (!empty($supplyList)) $data['supply'] = $supplyList;
        if (!empty($toolList)) $data['tool'] = $toolList;
        if (!empty($steps)) $data['step'] = $steps;
        if (!empty($estimatedCost)) $data['estimatedCost'] = $estimatedCost;

        // AMP sadeleştirme
        $is_amp = function_exists('is_amp_endpoint') ? is_amp_endpoint() : false;
        if ($is_amp) unset($data['speakable']);

        return apply_filters('ai_seo_schema_howto_data', $data, $post_id);
    }
}

/** ---------------------------------------------------------
 *  Yazdırma helper
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_howto_print')) {
    function ai_seo_schema_howto_print($post_id = null) {
        $data = ai_seo_schema_howto($post_id);
        if (empty($data)) return;
        echo "\n<script type=\"application/ld+json\">",
            wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        "</script>\n";
    }
}

/** ---------------------------------------------------------
 *  Otomatik ekleme (wp_head)
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_howto_auto')) {
    function ai_seo_schema_howto_auto() {
        $enable = apply_filters('ai_seo_schema_howto_auto_enable', is_singular() );
        if (!$enable) return;
        ai_seo_schema_howto_print();
    }
    add_action('wp_head', 'ai_seo_schema_howto_auto', 34);
}

// Örnek meta kayıt:
// update_post_meta($id,'_howto_supplies',['Kablo','Adaptör']);
// update_post_meta($id,'_howto_tools',['Tornavida','Multimetre']);
// update_post_meta($id,'_howto_time_minutes',45);
// update_post_meta($id,'_howto_cost_value',120);
