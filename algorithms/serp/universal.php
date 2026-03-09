<?php
/**
 * AI SEO Engine — SERP Universal (anahtarsız fallback)
 * - Site içi arama: post & page
 * - Güvenli: fatal vermez, boş dönse bile JSON düzgün
 * - Çıktı formatı driver ile uyumlu: title, url, snippet, rank, source
 */

if (!defined('ABSPATH')) { exit; }

/**
 * İçerikten kısa özet üret (etiketsiz + kelime sınırı)
 */
if (!function_exists('aiseo_text_excerpt')) {
    function aiseo_text_excerpt($text, $words = 32) {
        $plain = wp_strip_all_tags((string)$text, true);
        if ($plain === '') return '';
        $parts = preg_split('/\s+/', $plain, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) return '';
        if (count($parts) <= $words) {
            return trim(implode(' ', $parts));
        }
        $slice = array_slice($parts, 0, $words);
        return trim(implode(' ', $slice)) . '…';
    }
}

/**
 * Basit skorlayıcı (başlıkta ve içerikte geçme ağırlığı)
 */
if (!function_exists('aiseo_match_score')) {
    function aiseo_match_score($query, $title, $content) {
        $q = mb_strtolower(trim((string)$query));
        if ($q === '') return 0;
        $t = mb_strtolower((string)$title);
        $c = mb_strtolower((string)$content);
        $score = 0;
        if (mb_strpos($t, $q) !== false) $score += 5;
        if (mb_strpos($c, $q) !== false) $score += 2;
        // kısa sorgulara min ceza
        if (mb_strlen($q) <= 3) $score = max(1, $score - 1);
        return $score;
    }
}

/**
 * Ana fonksiyon
 * @param string $q
 * @param array  $opts ['site'=>home_url('/')]
 * @return array<int, array{title:string,url:string,snippet:string,rank:int,source:string}>
 */
if (!function_exists('aiseo_serp_universal')) {
    function aiseo_serp_universal($q, $opts = array()) {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        // WP_Query üzerinden site içi arama (10 sonuç)
        $args = array(
            's'               => $q,
            'post_type'       => array('post', 'page'),
            'posts_per_page'  => 10,
            'no_found_rows'   => true,
            'ignore_sticky_posts' => true,
            'orderby'         => 'date',
            'order'           => 'DESC',
        );

        // Güvenli sorgu (hata kapama)
        $posts = array();
        try {
            $posts = get_posts($args);
        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error', 'universal_query_error', array('msg' => $e->getMessage()));
            }
            return array();
        }

        if (empty($posts)) return array();

        $items = array();
        foreach ($posts as $p) {
            $title = get_the_title($p);
            $url   = get_permalink($p);
            // içerik özeti
            $content = isset($p->post_content) ? (string)$p->post_content : '';
            $snippet = aiseo_text_excerpt($content, 32);
            $score   = aiseo_match_score($q, $title, $content);

            $items[] = array(
                'title'   => $title ? $title : esc_html__('(Başlıksız)', 'ai-seo-engine'),
                'url'     => $url,
                'snippet' => $snippet,
                'rank'    => $score, // driver tarafı rank>0 olanları öne alır
                'source'  => 'universal',
            );
        }

        // Skora göre (yüksekten düşüğe), sonra tarihe göre zaten WP Query sıralı
        usort($items, function($a, $b){
            $ra = (int)($a['rank'] ?? 0);
            $rb = (int)($b['rank'] ?? 0);
            if ($ra === $rb) return 0;
            return ($ra > $rb) ? -1 : 1;
        });

        // 1’den başlayan stabıl sıra
        $rank = 1;
        foreach ($items as &$it) { $it['rank'] = $rank++; }

        return $items;
    }
}
