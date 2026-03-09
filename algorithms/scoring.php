<?php
/**
 * AI SEO Engine — Content Scoring (100'lik sistem)
 * - PHP 7.4–8.3 uyumlu, fatal/notice vermez.
 * - WP fonksiyonları varsa kullanır, yoksa zarif fallback.
 * - Metin ve HTML üzerinde temel SEO denetimleri yapar.
 * - Sonuç: toplam puan ve alt kırılımlar.
 */

if (!defined('ABSPATH')) { /* WP dışında da çalışsın */ }

//
// ─── Yardımcılar ───────────────────────────────────────────────────────────────
//

if (!function_exists('aiseo_str')) {
    function aiseo_str($v): string { return is_string($v) ? $v : (is_scalar($v) ? (string)$v : ''); }
}
if (!function_exists('aiseo_mb_strlen')) {
    function aiseo_mb_strlen(string $s): int {
        if (function_exists('mb_strlen')) return mb_strlen($s, 'UTF-8');
        return strlen($s);
    }
}
if (!function_exists('aiseo_mb_substr')) {
    function aiseo_mb_substr(string $s, int $start, ?int $len=null): string {
        if (function_exists('mb_substr')) return mb_substr($s, $start, $len, 'UTF-8');
        return ($len === null) ? substr($s, $start) : substr($s, $start, $len);
    }
}
if (!function_exists('aiseo_strip_tags')) {
    function aiseo_strip_tags(string $html): string {
        // WordPress varsa wp_strip_all_tags kullan
        if (function_exists('wp_strip_all_tags')) return wp_strip_all_tags($html, true);
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#si', '', $html);
        return trim(strip_tags($html));
    }
}
if (!function_exists('aiseo_normalize_ws')) {
    function aiseo_normalize_ws(string $s): string {
        $s = preg_replace('/[ \t]+/u', ' ', $s);
        $s = preg_replace('/\s{2,}/u', ' ', $s);
        return trim($s);
    }
}
if (!function_exists('aiseo_word_count')) {
    function aiseo_word_count(string $s): int {
        $t = aiseo_strip_tags($s);
        // Çok dilli basit kelime sayımı
        $t = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);
        $parts = preg_split('/\s+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY);
        return $parts ? count($parts) : 0;
    }
}
if (!function_exists('aiseo_sentence_count')) {
    function aiseo_sentence_count(string $s): int {
        $t = aiseo_strip_tags($s);
        $parts = preg_split('/[\.!\?]+[\s]+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY);
        return $parts ? count($parts) : 0;
    }
}
if (!function_exists('aiseo_syllable_count')) {
    // Çok kabaca hece tahmini (Latin diller için), Türkçe'de de fena değil
    function aiseo_syllable_count(string $s): int {
        $t = mb_strtolower(aiseo_strip_tags($s), 'UTF-8');
        $t = preg_replace('/[^a-zA-ZğüşöçıİıĞÜŞÖÇâîûÀ-ÿ]+/u', ' ', $t);
        preg_match_all('/[aeiouyöüıiâîûáàâäéèêëíìîïóòôöúùûüAEIOUYÖÜIİÁÀÂÄÉÈÊËÍÌÎÏÓÒÔÖÚÙÛÜ]+/u', $t, $m);
        return isset($m[0]) ? max(1, count($m[0])) : 1;
    }
}
if (!function_exists('aiseo_flesch_reading_ease')) {
    function aiseo_flesch_reading_ease(string $s): float {
        $w = max(1, aiseo_word_count($s));
        $sent = max(1, aiseo_sentence_count($s));
        $sy = max(1, aiseo_syllable_count($s));
        // İngilizce katsayı — çok dillide gösterge olarak kullanıyoruz
        $score = 206.835 - (1.015 * ($w / $sent)) - (84.6 * ($sy / $w));
        return max(0.0, min(100.0, (float)$score));
    }
}
if (!function_exists('aiseo_html_dom_create')) {
    function aiseo_html_dom_create(string $html): DOMDocument {
        $dom = new DOMDocument();
        // libxml uyarılarını bastır
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING|LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $dom;
    }
}

//
// ─── Çekirdek Denetimler ─────────────────────────────────────────────────────
//

if (!function_exists('aiseo_score_title')) {
    function aiseo_score_title(string $title): array {
        $len = aiseo_mb_strlen(aiseo_normalize_ws($title));
        // 50–60 ideal kabul
        if ($len === 0) return [0, 'Boş başlık'];
        $score = 0;
        if ($len >= 40 && $len <= 70)      { $score = 10; $note='Uzunluk iyi'; }
        elseif ($len >= 30 && $len <= 80)  { $score = 8;  $note='Biraz sapma'; }
        else                               { $score = 5;  $note='Çok kısa/uzun'; }
        // Anahtar kelime varsa +2 (heuristic)
        if (preg_match('/\b(seo|ai|chatgpt|yapay zeka|ürün|fiyat)\b/ui', $title)) $score += 2;
        return [min(12, $score), $note . " (".$len." karakter)"];
    }
}

if (!function_exists('aiseo_score_meta_desc')) {
    function aiseo_score_meta_desc(string $desc): array {
        $len = aiseo_mb_strlen(aiseo_normalize_ws($desc));
        if ($len === 0) return [0, 'Meta description yok'];
        // 120–160 ideal
        if ($len >= 110 && $len <= 170) { return [10, "Uzunluk iyi ($len)"]; }
        if ($len >= 90  && $len <= 190) { return [8,  "Biraz sapma ($len)"]; }
        return [5, "Çok kısa/uzun ($len)"];
    }
}

if (!function_exists('aiseo_score_headings')) {
    function aiseo_score_headings(string $html): array {
        $dom = aiseo_html_dom_create($html);
        $h1 = $dom->getElementsByTagName('h1')->length;
        $h2 = $dom->getElementsByTagName('h2')->length;
        $h3 = $dom->getElementsByTagName('h3')->length;

        if ($h1 === 0) { return [0, 'H1 yok']; }
        if ($h1 > 1)   { return [6, 'Birden fazla H1']; }

        $score = 8;
        if ($h2 >= 2) $score += 2;
        if ($h3 >= 2) $score += 1;
        return [min(12, $score), "H1:$h1 H2:$h2 H3:$h3"];
    }
}

if (!function_exists('aiseo_score_images')) {
    function aiseo_score_images(string $html): array {
        $dom = aiseo_html_dom_create($html);
        $imgs = $dom->getElementsByTagName('img');
        $count = $imgs->length;
        if ($count === 0) return [5, 'Görsel yok'];
        $withAlt = 0;
        foreach ($imgs as $img) {
            /** @var DOMElement $img */
            $alt = $img->getAttribute('alt');
            if (trim($alt) !== '') $withAlt++;
        }
        $ratio = ($count > 0) ? $withAlt / $count : 0;
        $score = (int)round(10 * $ratio);
        // 1–2 görsel için alt oranı 100 olsa da üst sınırı 10
        return [min(10, max(6, $score)), "Görsel:$count ALT:$withAlt"];
    }
}

if (!function_exists('aiseo_score_links')) {
    function aiseo_score_links(string $html): array {
        $dom = aiseo_html_dom_create($html);
        $links = $dom->getElementsByTagName('a');
        $internal = 0; $external = 0; $nofollow = 0;
        foreach ($links as $a) {
            /** @var DOMElement $a */
            $href = $a->getAttribute('href');
            if (!$href) continue;
            if (preg_match('#^https?://#i', $href)) $external++; else $internal++;
            if (stripos($a->getAttribute('rel'), 'nofollow') !== false) $nofollow++;
        }
        $total = $internal + $external;
        if ($total === 0) return [6, 'Bağlantı yok'];
        $score = 8;
        if ($internal >= 2) $score += 2;
        if ($external >= 1) $score += 1;
        if ($nofollow > 0)  $score += 0; // bilgilendirici, puan değiştirme
        return [min(11, $score), "İç:$internal Dış:$external NF:$nofollow"];
    }
}

if (!function_exists('aiseo_score_length')) {
    function aiseo_score_length(string $html_or_text): array {
        $wc = aiseo_word_count($html_or_text);
        // 600+ kelime iyi; 300 altı zayıf
        if ($wc >= 1200) return [15, "Kelime:$wc (çok iyi)"];
        if ($wc >= 800)  return [13, "Kelime:$wc (iyi)"];
        if ($wc >= 600)  return [12, "Kelime:$wc (yeterli)"];
        if ($wc >= 400)  return [10, "Kelime:$wc (orta)"];
        if ($wc >= 250)  return [8,  "Kelime:$wc (düşük)"];
        return [5, "Kelime:$wc (çok düşük)"];
    }
}

if (!function_exists('aiseo_score_readability')) {
    function aiseo_score_readability(string $text): array {
        $fre = aiseo_flesch_reading_ease($text); // 0–100
        // Haritayı yumuşat: 60+ iyi, 40–60 orta, 20–40 zor
        if ($fre >= 70) return [10, "Okunabilirlik yüksek ($fre)"];
        if ($fre >= 55) return [9,  "Okunabilirlik iyi ($fre)"];
        if ($fre >= 40) return [8,  "Okunabilirlik orta ($fre)"];
        if ($fre >= 25) return [7,  "Okunabilirlik düşük ($fre)"];
        return [5, "Okunabilirlik zor ($fre)"];
    }
}

if (!function_exists('aiseo_score_keywords')) {
    function aiseo_score_keywords(string $text, string $focus=''): array {
        $text = mb_strtolower(aiseo_strip_tags($text), 'UTF-8');
        $focus = mb_strtolower(trim($focus), 'UTF-8');
        if ($focus === '') return [7, 'Odak anahtar kelime yok'];
        $count = preg_match_all('/\b'.preg_quote($focus,'/').'\b/u', $text);
        if ($count >= 4) return [10, "Odak '$focus' ($count)"];
        if ($count >= 2) return [9,  "Odak '$focus' ($count)"];
        if ($count === 1) return [8, "Odak '$focus' (1)"];
        return [6, "Odak '$focus' (0)"];
    }
}

//
// ─── Ana Değerlendirici ──────────────────────────────────────────────────────
//

if (!function_exists('aiseo_content_score')) {
    /**
     * Serbest içerik puanlayıcı (WP dışı da çalışır)
     * @param array $args ['title','meta','html','text','focus']
     * @return array{total:int, items:array<string,array{score:int,note:string,weight:int}>, max:int}
     */
    function aiseo_content_score(array $args): array {
        $title = aiseo_str($args['title'] ?? '');
        $meta  = aiseo_str($args['meta']  ?? '');
        $html  = aiseo_str($args['html']  ?? '');
        $text  = $html ? aiseo_strip_tags($html) : aiseo_str($args['text'] ?? '');
        $focus = aiseo_str($args['focus'] ?? '');

        // Ağırlıklar (toplam 100)
        $weights = [
            'title'       => 12,
            'meta'        => 10,
            'headings'    => 12,
            'images'      => 10,
            'links'       => 11,
            'length'      => 15,
            'readability' => 10,
            'keywords'    => 20,
        ];

        // Her kriter 0–(kendi maksimumu) normalize edilir sonra weight ile ölçeklenir.
        $items = [];

        [$s,$n] = aiseo_score_title($title);
        $items['title'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['title']];

        [$s,$n] = aiseo_score_meta_desc($meta);
        $items['meta'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['meta']];

        [$s,$n] = aiseo_score_headings($html);
        $items['headings'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['headings']];

        [$s,$n] = aiseo_score_images($html);
        $items['images'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['images']];

        [$s,$n] = aiseo_score_links($html);
        $items['links'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['links']];

        [$s,$n] = aiseo_score_length($html ?: $text);
        $items['length'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['length']];

        [$s,$n] = aiseo_score_readability($text ?: $html);
        $items['readability'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['readability']];

        [$s,$n] = aiseo_score_keywords($text ?: $html, $focus);
        $items['keywords'] = ['score'=>$s, 'note'=>$n, 'weight'=>$weights['keywords']];

        // Normalize → 100 üzerinden
        $max_sum = array_sum(array_column($items, 'score')); // ham skor toplamı
        // Her kriterin teorik maksimumu (burada her fonksiyonun ceiling'ini biliyoruz)
        $ceilings = [
            'title' => 12, 'meta'=>10, 'headings'=>12, 'images'=>10,
            'links'=>11, 'length'=>15, 'readability'=>10, 'keywords'=>10
        ];
        $max = array_sum($ceilings);

        $total = 0;
        foreach ($items as $k => &$it) {
            $norm = ($ceilings[$k] > 0) ? ($it['score'] / $ceilings[$k]) : 0;
            $it['score'] = (int) round($norm * $it['weight']);
            $total += $it['score'];
        }
        unset($it);

        return [
            'total' => (int) max(0, min(100, $total)),
            'items' => $items,
            'max'   => 100,
        ];
    }
}

//
// ─── WordPress Post Puanlayıcı ───────────────────────────────────────────────
//

if (!function_exists('aiseo_scoring_analyze')) {
    /**
     * WP yazısını puanlar (yoksa boş döner)
     * @param int $post_id
     * @param string $focus odak anahtar kelime (opsiyonel)
     * @return array
     */
    function aiseo_scoring_analyze(int $post_id, string $focus=''): array {
        if (!function_exists('get_post')) return [];

        $post = get_post($post_id);
        if (!$post || $post->post_status !== 'publish') return [];

        $title = function_exists('get_the_title') ? get_the_title($post) : ($post->post_title ?? '');
        $meta  = '';
        if (function_exists('get_post_meta')) {
            // Yoast/RankMath meta description fallback
            $meta = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
            if (!$meta) $meta = get_post_meta($post_id, 'rank_math_description', true);
            if (!$meta && function_exists('has_excerpt') && has_excerpt($post)) {
                $meta = get_the_excerpt($post);
            }
        }
        $html  = $post->post_content ?? '';
        $text  = aiseo_strip_tags($html);

        return aiseo_content_score([
            'title' => aiseo_str($title),
            'meta'  => aiseo_str($meta),
            'html'  => aiseo_str($html),
            'text'  => aiseo_str($text),
            'focus' => aiseo_str($focus),
        ]);
    }
}
