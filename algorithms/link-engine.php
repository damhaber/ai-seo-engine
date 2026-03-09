<?php
/**
 * AI SEO Engine — Link Engine (tam sürüm)
 * İç bağlantı önerileri + entity çıkarımı + orphan tespiti
 * - PHP 7.4–8.3 uyumlu
 * - WP fonksiyonları varsa kullanır, yoksa zarif fallback
 * - Log: ai_seo_log()
 * - Cache: ai_seo_cache_remember() (yoksa hafif fallback)
 */

if (!defined('ABSPATH')) { /* WP dışında da çalışabilir */ }

/* ============================================================================
 * GUARDS & FALLBACKS
 * ========================================================================== */

if (!function_exists('ai_seo_log')) {
    // En azından sessiz fallback — gerçek fonksiyon ai-seo-engine.php içinde tanımlı
    function ai_seo_log($message, $context = 'link-engine'): void { /* noop */ }
}

if (!function_exists('aiseo_log')) {
    function aiseo_log($message, $context = 'link-engine'): void { ai_seo_log($message, $context); }
}

if (!function_exists('ai_seo_cache_remember')) {
    // Basit cache fallback (memory-only, request sonuna kadar)
    function ai_seo_cache_remember($key, int $ttl, callable $callback) {
        static $mem = [];
        if (is_array($key)) $key = md5(json_encode($key));
        if (isset($mem[$key])) return $mem[$key];
        $mem[$key] = $callback();
        return $mem[$key];
    }
}

/* ============================================================================
 * UTILS
 * ========================================================================== */

if (!function_exists('ai_link_strip_tags')) {
    function ai_link_strip_tags(string $html): string {
        if (function_exists('wp_strip_all_tags')) return wp_strip_all_tags($html, true);
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#si', '', $html);
        return trim(strip_tags($html));
    }
}

if (!function_exists('ai_link_tokenize')) {
    function ai_link_tokenize(string $text): array {
        $t = mb_strtolower($text, 'UTF-8');
        // sayıları ve kelime olmayanları ayıkla, Unicode harfleri koru
        $t = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);
        $parts = preg_split('/\s+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY);
        return $parts ?: [];
    }
}

if (!function_exists('ai_link_is_stopword')) {
    function ai_link_is_stopword(string $w): bool {
        static $stop = [
            've','ile','da','de','mi','mı','mu','mü','bir','bu','şu','o','ama','fakat','ancak',
            'the','and','or','but','a','an','of','to','in','on','for','with','at','by','from'
        ];
        return in_array($w, $stop, true) || mb_strlen($w, 'UTF-8') < 3;
    }
}

if (!function_exists('ai_link_top_keywords')) {
    function ai_link_top_keywords(array $tokens, int $max = 12): array {
        $freq = [];
        foreach ($tokens as $w) {
            if (ai_link_is_stopword($w)) continue;
            $freq[$w] = ($freq[$w] ?? 0) + 1;
        }
        arsort($freq);
        return array_slice(array_keys($freq), 0, $max);
    }
}

/* ============================================================================
 * ENTITY EXTRACTION
 * ========================================================================== */

if (!function_exists('ai_link_extract_entities')) {
    /**
     * Basit entity/keyword çıkarımı
     * @return array{entities:string[], keywords:string[]}
     */
    function ai_link_extract_entities(string $html, string $title = ''): array {
        $text = $title . ' ' . ai_link_strip_tags($html);
        $tokens = ai_link_tokenize($text);
        $keywords = ai_link_top_keywords($tokens, 16);

        // Çok kaba baş harfi büyük “ad öbeği” yakalama
        $entities = [];
        if (preg_match_all('/\b([A-ZÇĞİÖŞÜ][a-zçğıöşü]{2,}(?:\s+[A-ZÇĞİÖŞÜ][a-zçğıöşü]{2,}){0,3})\b/u', $text, $m)) {
            foreach ($m[1] as $cand) {
                $cand = trim($cand);
                if (mb_strlen($cand, 'UTF-8') >= 3) $entities[] = $cand;
            }
        }
        $entities = array_values(array_unique($entities));

        return ['entities' => $entities, 'keywords' => $keywords];
    }
}

/* ============================================================================
 * WP DATA HELPERS
 * ========================================================================== */

if (!function_exists('ai_link_get_posts')) {
    /**
     * Yayınlanmış yazıları getirir (id, title, url, content)
     * WP yoksa boş döner.
     */
    function ai_link_get_posts(array $args = []): array {
        if (!function_exists('get_posts')) return [];
        $defaults = [
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => 300, // sınır – gerekirse parametreyle artır
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];
        $args = array_merge($defaults, $args);
        $posts = get_posts($args);
        $out = [];
        foreach ($posts as $p) {
            $out[] = [
                'ID'      => (int)$p->ID,
                'title'   => get_the_title($p),
                'url'     => function_exists('get_permalink') ? get_permalink($p) : '',
                'content' => (string)($p->post_content ?? ''),
            ];
        }
        return $out;
    }
}

if (!function_exists('ai_link_has_incoming')) {
    /**
     * Basit iç-yönlendirme kontrolü: başka bir yazı bu yazıya link veriyor mu?
     * Tam kesinlik için bir “link index” gerekir; burada hızlı tarama.
     */
    function ai_link_has_incoming(int $targetId, array $all): bool {
        if (!function_exists('get_permalink')) return false;
        $needle = get_permalink($targetId);
        if (!$needle) return false;
        foreach ($all as $post) {
            if ((int)$post['ID'] === $targetId) continue;
            if (stripos($post['content'], $needle) !== false) return true;
        }
        return false;
    }
}

/* ============================================================================
 * TARGET MATCHING
 * ========================================================================== */

if (!function_exists('ai_link_find_targets')) {
    /**
     * Kaynak yazının entity/keyword’lerine göre hedef adayları üretir.
     * @return array<int, array{target_id:int, score:int, reason:string}>
     */
    function ai_link_find_targets(int $sourceId, array $sourceProfile, array $index): array {
        $scores = []; // targetId => score
        $reasons = []; // targetId => reason

        $entities = $sourceProfile['entities'] ?? [];
        $keywords = $sourceProfile['keywords'] ?? [];

        // Entity eşleşmesi daha yüksek ağırlık
        foreach ($entities as $e) {
            $e_l = mb_strtolower($e, 'UTF-8');
            if (!isset($index['entity'][$e_l])) continue;
            foreach ($index['entity'][$e_l] as $pid) {
                if ($pid === $sourceId) continue;
                $scores[$pid] = ($scores[$pid] ?? 0) + 3;
                $reasons[$pid][] = "entity:{$e}";
            }
        }
        // Keyword eşleşmesi orta ağırlık
        foreach ($keywords as $k) {
            $k_l = mb_strtolower($k, 'UTF-8');
            if (!isset($index['keyword'][$k_l])) continue;
            foreach ($index['keyword'][$k_l] as $pid) {
                if ($pid === $sourceId) continue;
                $scores[$pid] = ($scores[$pid] ?? 0) + 1;
                $reasons[$pid][] = "kw:{$k}";
            }
        }

        // Skorla sırala
        arsort($scores);
        $out = [];
        foreach ($scores as $pid => $s) {
            $out[] = [
                'target_id' => (int)$pid,
                'score'     => (int)$s,
                'reason'    => isset($reasons[$pid]) ? implode(', ', $reasons[$pid]) : '',
            ];
        }
        return $out;
    }
}

/* ============================================================================
 * ORPHAN DETECTION
 * ========================================================================== */

if (!function_exists('ai_link_get_orphans')) {
    /**
     * İç bağlantı almayan yazıları listeler.
     * @return int[] Post ID listesi
     */
    function ai_link_get_orphans(array $allPosts): array {
        $orphans = [];
        foreach ($allPosts as $p) {
            $id = (int)$p['ID'];
            if (!ai_link_has_incoming($id, $allPosts)) {
                $orphans[] = $id;
            }
        }
        return $orphans;
    }
}

/* ============================================================================
 * MAIN BUILDER
 * ========================================================================== */

if (!function_exists('ai_link_engine_build')) {
    /**
     * İç bağlantı öneri motoru
     * @param array $args   ['post_type'=>'post','limit'=>300]
     * @param array $opt    ['max_targets'=>5,'use_cache'=>true]
     * @return array{
     *   ok:bool,
     *   links: array<int, array{source_id:int, targets:array<int, array{target_id:int,score:int,reason:string}>}>,
     *   orphans: int[],
     *   profile: array<int, array{entities:string[],keywords:string[]}>,
     *   summary: array{posts:int, orphans:int, linkable:int}
     * }
     */
// YENİ (null/yanlış tip gelse bile güvenli):
function ai_link_engine_build($args = [], $opt = []): array {
    if (!is_array($args)) { $args = []; }
    if (!is_array($opt))  { $opt  = []; }
    try {
        $args = array_merge(['post_type' => 'post', 'limit' => 300], $args);
        $opt  = array_merge(['max_targets' => 5, 'use_cache' => true, 'ttl' => 21600], $opt);

            // --- Cache anahtarı
            $cacheKey = ['link_engine', $args, ['v'=>1,'max'=>$opt['max_targets']]];

            $result = $opt['use_cache']
                ? ai_seo_cache_remember($cacheKey, (int)$opt['ttl'], function () use ($args, $opt) {
                    return ai_link_engine_build_now($args, $opt);
                })
                : ai_link_engine_build_now($args, $opt);

            if (!is_array($result)) $result = ['ok'=>false,'links'=>[],'orphans'=>[],'profile'=>[],'summary'=>['posts'=>0,'orphans'=>0,'linkable'=>0]];
            return $result;
        } catch (Throwable $e) {
            ai_seo_log(['error'=>$e->getMessage(),'trace'=>'ai_link_engine_build'], 'link-engine');
            return ['ok'=>false,'links'=>[],'orphans'=>[],'profile'=>[],'summary'=>['posts'=>0,'orphans'=>0,'linkable'=>0]];
        }
    }
}

if (!function_exists('ai_link_engine_build_now')) {
    function ai_link_engine_build_now(array $args, array $opt): array {
        $all = ai_link_get_posts(['post_type'=>$args['post_type'] ?? 'post','posts_per_page'=>$args['limit'] ?? 300]);
        if (!$all) {
            ai_seo_log('No posts found for link engine.', 'link-engine');
            return ['ok'=>true,'links'=>[],'orphans'=>[],'profile'=>[],'summary'=>['posts'=>0,'orphans'=>0,'linkable'=>0]];
        }

        // 1) Profil çıkar (entities/keywords)
        $profile = []; // id => ['entities'=>[],'keywords'=>[]]
        foreach ($all as $p) {
            $pid   = (int)$p['ID'];
            $title = (string)$p['title'];
            $cont  = (string)$p['content'];
            $prof  = ai_link_extract_entities($cont, $title);
            $profile[$pid] = $prof;
        }

        // 2) Index oluştur
        $index = ['entity'=>[], 'keyword'=>[]];
        foreach ($profile as $pid => $prof) {
            foreach ($prof['entities'] as $e) {
                $e_l = mb_strtolower($e, 'UTF-8');
                $index['entity'][$e_l][] = $pid;
            }
            foreach ($prof['keywords'] as $k) {
                $k_l = mb_strtolower($k, 'UTF-8');
                $index['keyword'][$k_l][] = $pid;
            }
        }

        // 3) Link önerileri
        $links = []; // each: ['source_id'=>X, 'targets'=> [ {target_id,score,reason}, ... ]]
        $linkableCount = 0;

        foreach ($all as $p) {
            $sid = (int)$p['ID'];
            $targets = ai_link_find_targets($sid, $profile[$sid] ?? ['entities'=>[], 'keywords'=>[]], $index);

            if ($targets) {
                $linkableCount++;
                // En iyi N hedef
                $targets = array_slice($targets, 0, (int)$opt['max_targets']);
                $links[] = ['source_id'=>$sid, 'targets'=>$targets];
            } else {
                $links[] = ['source_id'=>$sid, 'targets'=>[]];
            }
        }

        // 4) Orphan tespiti
        $orphans = ai_link_get_orphans($all);

        // 5) Log & özet
        ai_seo_log(['summary'=>[
            'posts'=>count($all),
            'orphans'=>count($orphans),
            'linkable'=>$linkableCount
        ]], 'link-engine');

        return [
            'ok'      => true,
            'links'   => $links,
            'orphans' => array_values($orphans),
            'profile' => $profile,
            'summary' => [
                'posts'   => count($all),
                'orphans' => count($orphans),
                'linkable'=> $linkableCount
            ]
        ];
    }
}
