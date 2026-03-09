<?php
/**
 * AI SEO Engine — Algorithms: gap-finder.php
 * ---------------------------------------------------------
 * Content Gap Analyzer
 * - Rakip URL’lerden metin çeker (wp_remote_get)
 * - Token & N-gram (1–3) çıkarımı, stopword filtre, frekans & basit TF skorları
 * - Hedef içerikle karşılaştırır → eksik/düşük kapsanan konuları bulur
 * - Öneriler: H2 başlık adayları, anahtar ifade listeleri
 *
 * @package   masal-panel/modules/ai-seo-engine
 * @author    Yokno
 * @license   Proprietary
 * @since     1.0.0
 *
 * AI-META:
 *   module: ai-seo-engine
 *   file: algorithms/gap-finder.php
 *   title: Gap Finder
 *   version: 1.0.0
 *   status: stable
 *   paths:
 *     logs: logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/** =========================================================
 *  Yardımcılar: Temizleme / Token / Stopwords / N-gram
 * ======================================================= */

if (!function_exists('ai_gap_clean_text')) {
    function ai_gap_clean_text(string $html): string {
        // Title/script/style arındırma + HTML temizliği
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#si', ' ', $html);
        $text = wp_strip_all_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/https?:\/\/\S+/u', ' ', $text);
        $text = preg_replace('/[^\p{L}\p{N}\s\-\’\']+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }
}

if (!function_exists('ai_gap_tokenize')) {
    function ai_gap_tokenize(string $text): array {
        $t = mb_strtolower($text, 'UTF-8');
        $parts = preg_split('/[\s,\.\!\?\:\;\(\)\[\]\{\}\/\|\+\=\“\”\"»«]+/u', $t);
        // 3+ karakter
        return array_values(array_filter($parts, fn($w) => $w !== '' && mb_strlen($w) >= 3));
    }
}

if (!function_exists('ai_gap_stopwords')) {
    function ai_gap_stopwords(): array {
        // TR + EN temel stopword seti (entity/readability ile tutarlı yaklaşım)
        $base = [
            // EN
            'the','and','for','with','that','from','this','have','are','was','were','has','had','not','but','all','any','can','just','like','into','more','most','other','some','such','no','nor','too','very','than','then','there',
            'also','about','over','each','only','every','when','where','how','why','your','you','our','out','use','used','using','been','being',
            // TR
            've','ile','bir','ama','gibi','olan','olarak','çok','daha','henüz','ise','ancak','için','şu','bu','o','şey','yok','var','geri','ileri','her','hiç','bazı','hangi','neden','nasıl','nerde','nerede','biz','siz','onlar','ben','sen'
        ];
        return apply_filters('ai_seo/gap_stopwords', $base);
    }
}

if (!function_exists('ai_gap_filter_stop')) {
    function ai_gap_filter_stop(array $tokens): array {
        static $stop = null;
        if ($stop === null) $stop = array_flip(ai_gap_stopwords());
        return array_values(array_filter($tokens, fn($w) => !isset($stop[$w])));
    }
}

if (!function_exists('ai_gap_ngrams')) {
    /**
     * @param array $tokens
     * @param int   $n 1..3
     * @return array<string,int> ngram => count
     */
    function ai_gap_ngrams(array $tokens, int $n = 2): array {
        $out = [];
        $len = count($tokens);
        if ($n <= 1) {
            foreach ($tokens as $w) { $out[$w] = ($out[$w] ?? 0) + 1; }
            return $out;
        }
        for ($i=0; $i <= $len - $n; $i++) {
            $ng = array_slice($tokens, $i, $n);
            // Tümü stopword ise geçme
            $keep = false;
            foreach ($ng as $w) { if (!in_array($w, ai_gap_stopwords(), true)) { $keep = true; break; } }
            if (!$keep) continue;
            $key = implode(' ', $ng);
            $out[$key] = ($out[$key] ?? 0) + 1;
        }
        return $out;
    }
}

/** Normalize skoru (0..1) */
if (!function_exists('ai_gap_norm')) {
    function ai_gap_norm(array $map): array {
        if (empty($map)) return [];
        $max = max($map);
        if ($max <= 0) return $map;
        foreach ($map as $k=>$v) { $map[$k] = round($v / $max, 4); }
        return $map;
    }
}

/** =========================================================
 *  Rakip İçerik Çekme
 * ======================================================= */

if (!function_exists('ai_gap_fetch_competitors')) {
    /**
     * @param string[] $urls
     * @return array<int,array{url:string, ok:bool, code:int, text:string}>
     */
    function ai_gap_fetch_competitors(array $urls, int $timeout = 8): array {
        $out = [];
        foreach ($urls as $u) {
            $u = trim($u);
            if ($u === '' || stripos($u, 'http') !== 0) continue;
            $res = wp_remote_get($u, [
                'timeout'      => $timeout,
                'redirection'  => 2,
                'user-agent'   => 'AI-SEO-Engine/1.0 (GapFinder)',
                'headers'      => ['Accept'=>'text/html,application/xhtml+xml'],
            ]);
            if (is_wp_error($res)) {
                ai_seo_log('gap_fetch_error', ['url'=>$u, 'err'=>$res->get_error_message()], 'warn');
                $out[] = ['url'=>$u, 'ok'=>false, 'code'=>0, 'text'=>''];
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $body = (string) wp_remote_retrieve_body($res);
            if ($code >= 200 && $code < 300 && $body !== '') {
                $text = ai_gap_clean_text($body);
                $out[] = ['url'=>$u, 'ok'=>true, 'code'=>$code, 'text'=>$text];
                ai_seo_log('gap_fetch_ok', ['url'=>$u, 'chars'=>mb_strlen($text)], 'info');
            } else {
                ai_seo_log('gap_fetch_fail', ['url'=>$u, 'code'=>$code], 'warn');
                $out[] = ['url'=>$u, 'ok'=>false, 'code'=>$code, 'text'=>''];
            }
        }
        return $out;
    }
}

/** =========================================================
 *  Çekirdek: Gap Analizi
 * ======================================================= */

/**
 * Dış API — panelde kullanılan imza
 *
 * @param string[] $competitors Rakip URL listesi
 * @param string   $title       Hedef yazı başlığı
 * @param string   $content     Hedef yazı içerik (ham, HTML olabilir)
 * @return array {
 *   meta: {...},
 *   suggestions: { h2:[], keyphrases:[] },
 *   gaps: [{phrase, competitor_score, ours_score, delta, n}, ...],
 *   coverage: { covered:int, total:int, ratio:float }
 * }
 */
if (!function_exists('ai_gap_find')) {
    function ai_gap_find(array $competitors, string $title, string $content): array {
        $site = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';

        // Rate limit: gap-finder çağrıları nispeten ağırdır
        $scope = function_exists('ai_seo_rate_scope')
            ? ai_seo_rate_scope($site, 'gap', 'finder')
            : ('site:'.$site.'|prov:gap|ep:finder');

        [$ok, $metaRL] = ai_seo_rate_allow($scope, 6, 60, ['mode'=>'sliding', 'cost'=>1]);
        if (!$ok) {
            ai_seo_log('gap_finder_throttled', ['meta'=>$metaRL], 'warn');
            return ['error'=>'rate_limit', 'meta'=>$metaRL];
        }

        // Cache anahtarı: rakipler + hedef içeriğin özeti
        $key = [
            'gap_finder',
            'site'  => $site,
            'urls'  => array_values(array_unique(array_map('trim', $competitors))),
            'title' => md5($title),
            'body'  => md5($content),
        ];

        // 6 saat TTL
        return ai_seo_cache_remember($key, 6 * HOUR_IN_SECONDS, function () use ($competitors, $title, $content) {

            // 1) Rakipleri çek
            $fetched = ai_gap_fetch_competitors($competitors);
            $okTexts = array_values(array_map(fn($x) => $x['text'], array_filter($fetched, fn($x)=>$x['ok'] && $x['text'] !== '')));

            // 2) Hedef metni hazırla
            $ourText = ai_gap_clean_text($title . ' ' . $content);

            // Eğer rakip yoksa erken dönüş
            if (empty($okTexts)) {
                ai_seo_log('gap_no_competitor_text', ['count'=>count($fetched)], 'warn');
                return [
                    'meta' => ['generated_at'=>gmdate('c'), 'competitors'=>count($fetched), 'ok'=>0],
                    'suggestions' => ['h2'=>[], 'keyphrases'=>[]],
                    'gaps' => [],
                    'coverage' => ['covered'=>0, 'total'=>0, 'ratio'=>0.0],
                ];
            }

            // 3) Token & N-gram çıkarımı (rakipler)
            $allTokens = [];
            foreach ($okTexts as $tx) {
                $tok = ai_gap_filter_stop(ai_gap_tokenize($tx));
                $allTokens = array_merge($allTokens, $tok);
            }
            $comp_unigrams = ai_gap_ngrams($allTokens, 1);
            $comp_bigrams  = ai_gap_ngrams($allTokens, 2);
            $comp_trigrams = ai_gap_ngrams($allTokens, 3);

            // 4) Hedef içerik token & n-gramları
            $ourTok        = ai_gap_filter_stop(ai_gap_tokenize($ourText));
            $our_uni       = ai_gap_ngrams($ourTok, 1);
            $our_bi        = ai_gap_ngrams($ourTok, 2);
            $our_tri       = ai_gap_ngrams($ourTok, 3);

            // 5) Skor normalizasyonu (0..1)
            $comp_uni_s = ai_gap_norm($comp_unigrams);
            $comp_bi_s  = ai_gap_norm($comp_bigrams);
            $comp_tri_s = ai_gap_norm($comp_trigrams);

            $our_uni_s  = ai_gap_norm($our_uni);
            $our_bi_s   = ai_gap_norm($our_bi);
            $our_tri_s  = ai_gap_norm($our_tri);

            // 6) Adaylar (bigrams ve trigrams önceliklendirilir)
            $candidates = [];
            foreach ($comp_bi_s as $p=>$s)  { $candidates[$p] = max($candidates[$p] ?? 0, $s * 1.00); }
            foreach ($comp_tri_s as $p=>$s) { $candidates[$p] = max($candidates[$p] ?? 0, $s * 1.10); } // tri biraz daha değerli
            // Unigramlar: sadece yüksek skorlular
            foreach ($comp_uni_s as $p=>$s) { if ($s >= 0.65) { $candidates[$p] = max($candidates[$p] ?? 0, $s * 0.75); } }

            // 7) Gap hesapla: competitor_score − ours_score
            $rows = [];
            foreach ($candidates as $phrase => $cscore) {
                $oscore = $our_bi_s[$phrase] ?? $our_tri_s[$phrase] ?? $our_uni_s[$phrase] ?? 0.0;
                $delta  = round($cscore - $oscore, 4);
                if ($delta <= 0.08) continue; // anlamlı fark eşiği
                $n = ($comp_bigrams[$phrase] ?? 0) + ($comp_trigrams[$phrase] ?? 0) + ($comp_unigrams[$phrase] ?? 0);
                $rows[] = [
                    'phrase'            => $phrase,
                    'competitor_score'  => round($cscore, 4),
                    'ours_score'        => round($oscore, 4),
                    'delta'             => $delta,
                    'n'                 => (int)$n,
                ];
            }

            // 8) Sıralama: delta (desc), n (desc)
            usort($rows, function($a,$b){
                if ($a['delta'] === $b['delta']) {
                    return $b['n'] <=> $a['n'];
                }
                return $b['delta'] <=> $a['delta'];
            });

            // 9) Coverage hesapla (ilk 50 aday içinde kapsanan sayısı)
            $top = array_slice($rows, 0, 50);
            $covered = 0;
            foreach ($top as $r) {
                if (($r['ours_score'] ?? 0) > 0.15) $covered++;
            }
            $coverage = [
                'covered' => $covered,
                'total'   => count($top),
                'ratio'   => count($top) ? round($covered / count($top), 4) : 0.0,
            ];

            // 10) Öneriler: H2 ve anahtar ifadeler
            $suggest_h2  = [];
            $suggest_kp  = [];
            foreach (array_slice($rows, 0, 15) as $r) {
                $ph = $r['phrase'];
                // h2: 2–3 gramları tercih et
                if (str_word_count($ph) >= 2) {
                    $suggest_h2[] = mb_convert_case($ph, MB_CASE_TITLE, 'UTF-8');
                }
                $suggest_kp[] = $ph;
            }
            $suggest_h2 = array_values(array_unique($suggest_h2));
            $suggest_kp = array_values(array_unique($suggest_kp));

            $out = [
                'meta' => [
                    'generated_at' => gmdate('c'),
                    'competitors'  => count($competitors),
                    'fetched_ok'   => count($okTexts),
                    'target_len'   => mb_strlen($ourText),
                ],
                'suggestions' => [
                    'h2'         => $suggest_h2,
                    'keyphrases' => $suggest_kp,
                ],
                'gaps'      => array_slice($rows, 0, 100), // panel için yeterli
                'coverage'  => $coverage,
            ];

            ai_seo_log('gap_finder_built', [
                'ok'=>count($okTexts), 'gaps'=>count($out['gaps']), 'coverage'=>$coverage
            ]);

            return $out;
        });
    }
}

/** =========================================================
 *  REST Uçları
 * ======================================================= */

if (!function_exists('ai_gap_finder_register_rest')) {
    function ai_gap_finder_register_rest(): void {
        // POST: body { post_id?:number, title?:string, content?:string, competitors:string[] }
        register_rest_route('ai-seo/v1', '/gap-finder', [
            'methods'  => 'POST',
            'callback' => function (WP_REST_Request $req) {
                $competitors = (array)($req->get_param('competitors') ?? []);
                $post_id     = (int)($req->get_param('post_id') ?? 0);
                $title       = (string)($req->get_param('title') ?? '');
                $content     = (string)($req->get_param('content') ?? '');

                if ($post_id > 0) {
                    $p = get_post($post_id);
                    if (!$p) return new WP_REST_Response(['error'=>'not_found'], 404);
                    $title   = get_the_title($post_id);
                    $content = wp_strip_all_tags(get_post_field('post_content',$post_id));
                } else {
                    if ($title === '' && $content === '') {
                        return new WP_REST_Response(['error'=>'empty_input'], 400);
                    }
                }

                $res = ai_gap_find($competitors, $title, $content);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);

        // GET (kolay test): ?post_id=123&competitors=url1,url2
        register_rest_route('ai-seo/v1', '/gap-finder', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $post_id = (int)($req->get_param('post_id') ?? 0);
                $csv     = (string)($req->get_param('competitors') ?? '');
                $competitors = array_values(array_filter(array_map('trim', explode(',', $csv))));
                if ($post_id <= 0) {
                    return new WP_REST_Response(['error'=>'post_id_required'], 400);
                }
                $p = get_post($post_id);
                if (!$p) return new WP_REST_Response(['error'=>'not_found'], 404);
                $title   = get_the_title($post_id);
                $content = wp_strip_all_tags(get_post_field('post_content',$post_id));
                $res = ai_gap_find($competitors, $title, $content);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);
    }
}
add_action('rest_api_init', 'ai_gap_finder_register_rest');

