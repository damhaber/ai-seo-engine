<?php
/**
 * AI SEO Engine — Algorithms: readability.php
 * ---------------------------------------------------------
 * Okunabilirlik metrikleri (Flesch Reading Ease, Flesch-Kincaid Grade,
 * Gunning Fog) + basit ton (tone) analizi ve öneriler.
 *
 * @package   masal-panel/modules/ai-seo-engine
 * @author    Yokno
 * @license   Proprietary
 * @since     1.0.0
 *
 * AI-META:
 *   module: ai-seo-engine
 *   file: algorithms/readability.php
 *   title: Readability Engine
 *   version: 1.0.0
 *   status: stable
 *   paths:
 *     logs: logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/** =========================================================
 *  Yardımcılar: Temizleme, Bölümleme, Hece Sayımı
 * ======================================================= */

/** HTML/URL temizliği, boşluk sadeleştirme */
if (!function_exists('ai_read_clean_text')) {
    function ai_read_clean_text(string $text): string {
        $text = wp_strip_all_tags($text);
        $text = preg_replace('/https?:\/\/\S+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }
}

/** Cümle böl (., !, ?, …) — kaba yaklaşım */
if (!function_exists('ai_read_split_sentences')) {
    function ai_read_split_sentences(string $text): array {
        $text = preg_replace('/([\.!?…])\s+/u', "$1|", $text);
        $parts = explode('|', $text);
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') $out[] = $p;
        }
        return $out;
    }
}

/** Kelime böl (harf/rakam dizileri) */
if (!function_exists('ai_read_split_words')) {
    function ai_read_split_words(string $text): array {
        preg_match_all('/[\p{L}\p{N}\']+/u', mb_strtolower($text, 'UTF-8'), $m);
        $w = array_values(array_filter($m[0] ?? [], fn($x) => $x !== ''));
        return $w;
    }
}

/**
 * Hece sayımı (approx):
 * - EN/TR karışık metin için ünlü kümelerini sayar.
 * - Bazı istisnalar için kaba düzeltmeler.
 */
if (!function_exists('ai_read_count_syllables')) {
    function ai_read_count_syllables(string $word): int {
        $w = mb_strtolower($word, 'UTF-8');
        // Türkçe ünlüler + İngilizce ünlüler
        $vowels = 'aeıioöuüAEIİOÖUÜ';
        // Latince genişletilmiş ünlüler de yakalansın diye regex
        $groups = preg_split('/[^aeıioöuüAEIİOÖUÜ]+/u', $w);
        $count = 0;
        foreach ($groups as $g) {
            if ($g === '') continue;
            // ardışık ünlüler tek küme → 1 hece
            $count += 1;
        }
        // İngilizce -e sessiz sonu için küçük düzeltme
        if (preg_match('/[a-z]e$/u', $w) && !preg_match('/[aeiou]le$/u', $w)) {
            $count = max(1, $count - 1);
        }
        return max(1, $count);
    }
}

/** Ortalama hece/kısa-uzun kelime analizleri */
if (!function_exists('ai_read_stats')) {
    function ai_read_stats(string $text): array {
        $sents = ai_read_split_sentences($text);
        $words = ai_read_split_words($text);

        $S = max(1, count($sents));
        $W = max(1, count($words));
        $syll = 0; $longWords = 0; // 3+ heceli kelime sayısı (Fog için)
        foreach ($words as $w) {
            $c = ai_read_count_syllables($w);
            $syll += $c;
            if ($c >= 3) $longWords++;
        }
        return [
            'sentences'   => $S,
            'words'       => $W,
            'syllables'   => $syll,
            'long_words'  => $longWords,
            'avg_wps'     => $W / $S,
            'avg_syll_pw' => $syll / $W,
        ];
    }
}

/** =========================================================
 *  Metrikler: Flesch, FKGL, Gunning Fog
 * ======================================================= */

/** Flesch Reading Ease (EN formülü; TR için yaklaşık) */
if (!function_exists('ai_read_flesch')) {
    function ai_read_flesch(int $S, int $W, int $syll): float {
        // 206.835 − 1.015*(W/S) − 84.6*(syll/W)
        $score = 206.835 - 1.015 * ($W / max(1, $S)) - 84.6 * ($syll / max(1, $W));
        return round($score, 2);
    }
}

/** Flesch-Kincaid Grade Level */
if (!function_exists('ai_read_fkgl')) {
    function ai_read_fkgl(int $S, int $W, int $syll): float {
        // 0.39*(W/S) + 11.8*(syll/W) − 15.59
        $grade = 0.39 * ($W / max(1, $S)) + 11.8 * ($syll / max(1, $W)) - 15.59;
        return round($grade, 2);
    }
}

/** Gunning Fog Index */
if (!function_exists('ai_read_fog')) {
    function ai_read_fog(int $S, int $W, int $longWords): float {
        // 0.4 * ( (W/S) + 100 * (longWords/W) )
        $fog = 0.4 * (($W / max(1, $S)) + 100.0 * ($longWords / max(1.0, $W)));
        return round($fog, 2);
    }
}

/** =========================================================
 *  Ton/Tutum (Heuristik): bilgilendirici, haber, promosyonel, listicle vb.
 * ======================================================= */

if (!function_exists('ai_read_tone_guess')) {
    function ai_read_tone_guess(string $text): array {
        $t = mb_strtolower($text, 'UTF-8');

        $signals = [
            'promotional' => ['satın al','indirim','kampanya','fırsat','hemen al','kupon','%','bedava','free','discount','deal','sale'],
            'howto'       => ['nasıl yapılır','adım','adımlar','talimat','how to','step-by-step','step by step'],
            'news'        => ['son dakika','açıklama yaptı','duyuruldu','haberi','gündem','breaking','announced','reports'],
            'listicle'    => ['en iyi','top 10','10 öneri','liste','maddeler','tips','tricks'],
            'opinion'     => ['yorum','kanaat','düşünüyorum','bence','görüşüm','opinion','i think'],
            'educational' => ['rehber','kılavuz','tutorial','öğren','temel bilgiler','basics'],
        ];

        $scores = array_fill_keys(array_keys($signals), 0);
        foreach ($signals as $label => $keys) {
            foreach ($keys as $kw) {
                if (mb_strpos($t, $kw) !== false) $scores[$label] += 1;
            }
        }

        arsort($scores);
        $primary = key($scores);
        $secondary = [];
        foreach ($scores as $k => $v) {
            if ($k !== $primary && $v > 0) $secondary[] = $k;
        }

        return [
            'primary'   => $primary ?: 'informational',
            'secondary' => $secondary,
            'signals'   => $scores,
        ];
    }
}

/** Öneriler üret (skorlara göre) */
if (!function_exists('ai_read_suggestions')) {
    function ai_read_suggestions(array $m): array {
        $sugs = [];
        // Flesch 0–100: yüksek iyi. 60+ kolay okunur.
        if (($m['flesch'] ?? 0) < 60) {
            $sugs[] = 'Cümleleri kısalt (20 kelimenin altı hedeflenebilir).';
            $sugs[] = 'Üç ve üzeri heceli kelimeleri azalt; mümkünse daha yalın sözcükler kullan.';
        }
        // FKGL: 8 ve altı geniş kitle için erişilebilir kabul edilir.
        if (($m['fkgl'] ?? 99) > 10) {
            $sugs[] = 'Paragrafları bölerek akışı kolaylaştır.';
            $sugs[] = 'Liste ve alt başlıkları kullan.';
        }
        // Fog: 12+ zorlayıcı; 7–9 iyi
        if (($m['fog'] ?? 99) > 12) {
            $sugs[] = 'Uzun cümleleri iki ya da daha fazla cümleye böl.';
        }
        return array_values(array_unique($sugs));
    }
}

/** =========================================================
 *  Çekirdek API
 * ======================================================= */

/**
 * Metin bazlı analiz.
 * @return array {meta, stats, metrics, tone, suggestions}
 */
if (!function_exists('ai_readability_analyze_text')) {
    function ai_readability_analyze_text(string $raw, array $opts = []): array {
        $ttl = (int)($opts['ttl'] ?? 1800);
        $key = ['readability_text', md5($raw), $opts];

        return ai_seo_cache_remember($key, $ttl, function () use ($raw, $opts) {
            // Rate-limit
            $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
            $scope = function_exists('ai_seo_rate_scope')
                ? ai_seo_rate_scope($site, 'readability', 'analyze')
                : ('site:'.$site.'|prov:readability|ep:analyze');

            [$ok, $metaRL] = ai_seo_rate_allow($scope, 30, 60, ['mode'=>'sliding', 'cost'=>1]);
            if (!$ok) {
                ai_seo_log('readability_throttled', ['meta'=>$metaRL], 'warn');
                return ['error'=>'rate_limit','meta'=>$metaRL];
            }

            $text = ai_read_clean_text($raw);
            $stats = ai_read_stats($text);
            $S = (int)$stats['sentences'];
            $W = (int)$stats['words'];
            $sy = (int)$stats['syllables'];
            $lw = (int)$stats['long_words'];

            $metrics = [
                'flesch' => ai_read_flesch($S, $W, $sy),
                'fkgl'   => ai_read_fkgl($S, $W, $sy),
                'fog'    => ai_read_fog($S, $W, $lw),
            ];

            $tone = ai_read_tone_guess($text);
            $sugs = ai_read_suggestions($metrics);

            $out = [
                'meta'   => ['generated_at'=>gmdate('c')],
                'stats'  => $stats,
                'metrics'=> $metrics,
                'tone'   => $tone,
                'suggestions' => $sugs,
            ];

            ai_seo_log('readability_analyzed', [
                'words'=>$W,'sentences'=>$S,'flesch'=>$metrics['flesch'],'fkgl'=>$metrics['fkgl'],'fog'=>$metrics['fog']
            ]);

            return $out;
        });
    }
}

/**
 * Post bazlı analiz (title + content)
 * @return array aynı şema
 */
if (!function_exists('ai_readability_for_post')) {
    function ai_readability_for_post(int $post_id, array $opts = []): array {
        $p = get_post($post_id);
        if (!$p) return ['error'=>'not_found'];
        $title = (string)get_the_title($post_id);
        $content = (string)wp_strip_all_tags(get_post_field('post_content', $post_id));
        return ai_readability_analyze_text(trim($title.' '.$content), $opts);
    }
}

/**
 * Son N yayından özet (ortalama metrikler)
 * @return array {meta, items:[{id,title,metrics}], average:{flesch,fkgl,fog}}
 */
if (!function_exists('ai_readability_snapshot')) {
    function ai_readability_snapshot(int $limit = 10, array $opts = []): array {
        $ttl = (int)($opts['ttl'] ?? 900);
        $key = ['readability_snapshot', 'limit'=>$limit, $opts];

        return ai_seo_cache_remember($key, $ttl, function () use ($limit, $opts) {
            // Rate-limit
            $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
            $scope = function_exists('ai_seo_rate_scope')
                ? ai_seo_rate_scope($site, 'readability', 'snapshot')
                : ('site:'.$site.'|prov:readability|ep:snapshot');

            [$ok, $metaRL] = ai_seo_rate_allow($scope, 20, 60, ['mode'=>'sliding', 'cost'=>1]);
            if (!$ok) {
                ai_seo_log('readability_snapshot_throttled', ['meta'=>$metaRL], 'warn');
                return ['error'=>'rate_limit','meta'=>$metaRL];
            }

            $q = new WP_Query([
                'post_type'      => ['post'],
                'post_status'    => ['publish'],
                'posts_per_page' => max(1, $limit),
                'orderby'        => 'date',
                'order'          => 'DESC',
                'no_found_rows'  => true,
            ]);

            $items = [];
            $sum = ['flesch'=>0.0, 'fkgl'=>0.0, 'fog'=>0.0]; $n=0;
            foreach ($q->posts as $p) {
                $pid = (int)$p->ID;
                $title = (string)get_the_title($pid);
                $content = (string)wp_strip_all_tags($p->post_content);
                $res = ai_readability_analyze_text(trim($title.' '.$content), ['ttl'=>max(300, (int)($opts['ttl'] ?? 900))]);
                if (isset($res['metrics'])) {
                    $m = $res['metrics'];
                    $sum['flesch'] += (float)$m['flesch'];
                    $sum['fkgl']   += (float)$m['fkgl'];
                    $sum['fog']    += (float)$m['fog'];
                    $n++;
                    $items[] = [
                        'id'      => $pid,
                        'title'   => $title,
                        'metrics' => $m,
                    ];
                }
            }
            wp_reset_postdata();

            $avg = $n > 0 ? [
                'flesch' => round($sum['flesch'] / $n, 2),
                'fkgl'   => round($sum['fkgl']   / $n, 2),
                'fog'    => round($sum['fog']    / $n, 2),
            ] : ['flesch'=>0,'fkgl'=>0,'fog'=>0];

            $out = [
                'meta'    => ['generated_at'=>gmdate('c'), 'count'=>$n],
                'items'   => $items,
                'average' => $avg,
            ];

            ai_seo_log('readability_snapshot_built', ['count'=>$n, 'avg'=>$avg]);

            return $out;
        });
    }
}

/** =========================================================
 *  REST Uçları
 * ======================================================= */

if (!function_exists('ai_readability_register_rest')) {
    function ai_readability_register_rest(): void {
        // Metin analizi (raw)
        register_rest_route('ai-seo/v1', '/readability', [
            'methods'  => 'POST',
            'callback' => function (WP_REST_Request $req) {
                $text = (string)($req->get_param('text') ?? '');
                $ttl  = (int)($req->get_param('ttl')  ?? 1800);
                if ($text === '') return new WP_REST_Response(['error'=>'empty_text'], 400);
                $res = ai_readability_analyze_text($text, ['ttl'=>$ttl]);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);

        // Tek yazı
        register_rest_route('ai-seo/v1', '/readability/post/(?P<id>\d+)', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $id  = (int)$req['id'];
                $ttl = (int)($req->get_param('ttl') ?? 1800);
                $res = ai_readability_for_post($id, ['ttl'=>$ttl]);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);

        // Snapshot (son N yayın)
        register_rest_route('ai-seo/v1', '/readability/snapshot', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $limit = (int)($req->get_param('limit') ?? 10);
                $ttl   = (int)($req->get_param('ttl')   ?? 900);
                $res = ai_readability_snapshot($limit, ['ttl'=>$ttl]);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);
    }
}
add_action('rest_api_init', 'ai_readability_register_rest');

