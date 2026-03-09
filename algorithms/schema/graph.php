<?php
/**
 * AI SEO Engine — Schema: Graph (Extended, schema.org v15)
 *
 * Yol: masal-panel/modules/ai-seo-engine/algorithms/schema/graph.php
 * Amaç: Tüm şema üreticilerini tek bir @graph içinde birleştirir ve wp_head'e basar.
 * Dahil edilebilir düğümler: Article, Product, Video, HowTo, FAQ, Organization (WebSite içerir).
 */

if (!defined('ABSPATH')) { exit; }



/** ---------------------------------------------------------
 *  Yardımcı: Boş mu?
 * --------------------------------------------------------- */
if (!function_exists('ai_seo__empty_schema')) {
    function ai_seo__empty_schema($node) {
        if (!$node || !is_array($node)) return true;
        // En azından @type olmalı
        return empty($node['@type']);
    }
}

/** ---------------------------------------------------------
 *  Yardımcı: Dedupe (içerik hash'i ile tekilleştirme)
 * --------------------------------------------------------- */
if (!function_exists('ai_seo__unique_graph')) {
    function ai_seo__unique_graph(array $nodes) {
        $out = []; $seen = [];
        foreach ($nodes as $n) {
            if (!is_array($n) || empty($n)) continue;
            // @id varsa id üzerinden, yoksa json hash üzerinden tekilleştir
            $key = isset($n['@id']) ? (string)$n['@id'] : md5(wp_json_encode($n));
            if (isset($seen[$key])) continue;
            $seen[$key] = true; $out[] = $n;
        }
        return $out;
    }
}

/** ---------------------------------------------------------
 *  Dahil edilecek şemaları topla
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_graph_collect')) {
    function ai_seo_schema_graph_collect($post_id = null) {
        $post_id = $post_id ? (int)$post_id : (int)get_the_ID();

        $graph = [];

        // Organization (site geneli)
        if (function_exists('ai_seo_schema_organization')) {
            $org = ai_seo_schema_organization();
            if (!ai_seo__empty_schema($org)) $graph[] = $org;
        }

        // Article
        if (function_exists('ai_seo_schema_article') && (is_singular() || $post_id)) {
            $art = ai_seo_schema_article($post_id ?: null);
            if (!ai_seo__empty_schema($art)) $graph[] = $art;
        }

        // Product
        if (function_exists('ai_seo_schema_product') && ( (function_exists('is_product') && is_product()) || is_singular('product') )) {
            $prd = ai_seo_schema_product($post_id ?: null);
            if (!ai_seo__empty_schema($prd)) $graph[] = $prd;
        }

        // Video
        if (function_exists('ai_seo_schema_video') && (is_singular() || $post_id)) {
            $vid = ai_seo_schema_video($post_id ?: null);
            if (!ai_seo__empty_schema($vid)) $graph[] = $vid;
        }

        // HowTo
        if (function_exists('ai_seo_schema_howto') && (is_singular() || $post_id)) {
            $how = ai_seo_schema_howto($post_id ?: null);
            if (!ai_seo__empty_schema($how)) $graph[] = $how;
        }

        // FAQ
        if (function_exists('ai_seo_schema_faq') && (is_singular() || $post_id)) {
            $faq = ai_seo_schema_faq($post_id ?: null);
            if (!ai_seo__empty_schema($faq)) $graph[] = $faq;
        }

        /**
         * Filtre: dışarıdan custom düğüm eklemek/çıkarmak için
         * add_filter('ai_seo_schema_graph_nodes', function($graph, $post_id){ ... return $graph; }, 10, 2);
         */
        $graph = apply_filters('ai_seo_schema_graph_nodes', $graph, $post_id);

        return ai_seo__unique_graph($graph);
    }
}

/** ---------------------------------------------------------
 *  Ana üretici: @graph çıktısı
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_graph')) {
    function ai_seo_schema_graph($post_id = null) {
        $nodes = ai_seo_schema_graph_collect($post_id);
        if (empty($nodes)) return [];
        $payload = [ '@context' => 'https://schema.org', '@graph' => $nodes ];
        return apply_filters('ai_seo_schema_graph_payload', $payload, $post_id);
    }
}

/** ---------------------------------------------------------
 *  Yazdırma helper
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_graph_print')) {
    function ai_seo_schema_graph_print($post_id = null) {
        $data = ai_seo_schema_graph($post_id);
        if (empty($data)) return;
        echo "\n<script type=\"application/ld+json\">",
            wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        "</script>\n";
    }
}

/** ---------------------------------------------------------
 *  Otomatik ekleme (wp_head)
 *  Kapatmak için: add_filter('ai_seo_schema_graph_auto_enable','__return_false');
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_graph_auto')) {
    function ai_seo_schema_graph_auto() {
        $enable = apply_filters('ai_seo_schema_graph_auto_enable', true);
        if (!$enable) return;

        // AMP için sadeleştirme (düğümler kendi dosyalarında da sadeleşiyor olabilir)
        $is_amp = function_exists('is_amp_endpoint') ? is_amp_endpoint() : false;
        if ($is_amp) {
            add_filter('ai_seo_schema_graph_nodes', function($nodes){
                // Video ve Article üzerinde ağır istatistik alanlarını temizleyelim
                foreach ($nodes as &$n) {
                    if (!is_array($n) || empty($n['@type'])) continue;
                    if (in_array($n['@type'], ['VideoObject','NewsArticle','BlogPosting'], true)) {
                        unset($n['interactionStatistic']);
                    }
                }
                return $nodes;
            }, 9);
        }

        ai_seo_schema_graph_print();
    }
    // Graph en sonda bassın (alt düğümler kendi başına basıyorsa, çakışmayı önlemek için onları filtreyle kapatabilirsiniz)
    add_action('wp_head', 'ai_seo_schema_graph_auto', 99);
}

// İpucu: Alt dosyaların otomatik çıktısını kapatıp sadece graph kullanmak için, functions.php'de şunları ekleyin:
// add_filter('ai_seo_schema_article_auto_enable','__return_false');
// add_filter('ai_seo_schema_product_auto_enable','__return_false');
// add_filter('ai_seo_schema_video_auto_enable','__return_false');
// add_filter('ai_seo_schema_howto_auto_enable','__return_false');
// add_filter('ai_seo_schema_faq_auto_enable','__return_false');
// add_filter('ai_seo_schema_organization_auto_enable','__return_false');
