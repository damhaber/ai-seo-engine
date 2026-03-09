<?php
/**
 * AI SEO Engine — Algorithms: entity-graph.php
 * ---------------------------------------------------------
 * Named Entity & Topic Graph
 *  - Basit NER (özel isim, kuruluş, yer, kişi) + konu (n-gram) çıkarımı
 *  - Co-occurrence (kaydırmalı pencere) → edge ağırlıkları
 *  - TF-IDF terim ağırlıkları + cosine yakınlık
 *  - Çıktı: { nodes:[{id,label,type,score,df}], edges:[{s,t,w}] }
 *
 * @package   masal-panel/modules/ai-seo-engine
 * @author    Yokno
 * @license   Proprietary
 * @since     1.0.0
 *
 * AI-META:
 *   module: ai-seo-engine
 *   file: algorithms/entity-graph.php
 *   title: Entity & Topic Graph
 *   version: 1.0.0
 *   status: stable
 *   paths:
 *     logs: logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/* =========================================================
 * Metin Temizleme & Tokenizasyon
 * ======================================================= */

if (!function_exists('ai_eg_clean')) {
    function ai_eg_clean(string $html): string {
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#si', ' ', $html);
        $text = wp_strip_all_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/https?:\/\/\S+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }
}

if (!function_exists('ai_eg_sentences')) {
    function ai_eg_sentences(string $text): array {
        $t = trim($text);
        if ($t === '') return [];
        $t = preg_replace('/([\.!?…])\s+/u', "$1|", $t);
        $parts = array_map('trim', explode('|', $t));
        return array_values(array_filter($parts, fn($x)=>$x!==''));
    }
}

if (!function_exists('ai_eg_tokens')) {
    function ai_eg_tokens(string $text): array {
        preg_match_all('/[\p{L}\p{N}\’\']+/u', $text, $m);
        return array_values(array_filter($m[0] ?? [], fn($w)=>$w!==''));
    }
}

if (!function_exists('ai_eg_stopwords')) {
    function ai_eg_stopwords(): array {
        static $set;
        if ($set !== null) return $set;
        $base = [
            // EN
            'the','and','for','with','that','from','this','have','are','was','were','has','had','not','but','all','any','can','just','into','more','most','other','some','such','no','nor','too','very','than','then','there','also','about','over','each','only','every','when','where','how','why','your','you','our','out','use','used','using','been','being','as','on','in','of','to','by','is','it','or','if','at',
            // TR
            've','ile','bir','ama','gibi','olan','olarak','çok','daha','henüz','ise','ancak','için','şu','bu','o','şey','yok','var','geri','ileri','her','hiç','bazı','hangi','neden','nasıl','nerde','nerede','biz','siz','onlar','ben','sen','da','de','mi','mı','mu','mü','ki','ya','ile'
        ];
        $set = array_flip(array_unique($base));
        return $set;
    }
}

if (!function_exists('ai_eg_is_stop')) {
    function ai_eg_is_stop(string $w): bool {
        $sw = ai_eg_stopwords();
        return isset($sw[mb_strtolower($w,'UTF-8')]);
    }
}

/* =========================================================
 * Basit NER + Topic Extraction (dil bağımsız heuristik)
 * ======================================================= */

if (!function_exists('ai_eg_detect_entities')) {
    /**
     * Heuristik NER:
     *  - Cümle başı ve özel isim biçimleri (Büyük harfle başlayan ardışık kelimeler)
     *  - Kısaltmalar (Acronym) ~ 2–6 büyük harf
     *  - Sık görülen kuruluş/konum ekleri: A.Ş., AŞ, Ltd, Inc, Co., Üniversitesi, Bakanlığı...
     */
    function ai_eg_detect_entities(string $text): array {
        $ents = [];
        $sents = ai_eg_sentences($text);
        foreach ($sents as $s) {
            // Çok kelimeli özel adlar
            if (preg_match_all('/\b([A-ZÇĞİÖŞÜ][\p{L}\'’\-]+(?:\s+[A-ZÇĞİÖŞÜ][\p{L}\'’\-]+){0,3})\b/u', $s, $m)) {
                foreach ($m[1] as $p) {
                    // Fazla kısa veya stopword kümeleri at
                    $wcount = count(ai_eg_tokens($p));
                    if ($wcount === 1 && ai_eg_is_stop($p)) continue;
                    $ents[$p] = ($ents[$p] ?? 0) + 1;
                }
            }
            // ACRONYM
            if (preg_match_all('/\b[A-ZÇĞİÖŞÜ]{2,6}\b/u', $s, $m2)) {
                foreach ($m2[0] as $ac) { $ents[$ac] = ($ents[$ac] ?? 0) + 1; }
            }
            // Kuruluş/konum ekleri
            if (preg_match_all('/\b([\p{L}\']{3,}\s(?:A\.Ş\.|AŞ|Ltd\.?|Inc\.?|Co\.?|Üniversitesi|Bakanlığı|Belediyesi))\b/u', $s, $m3)) {
                foreach ($m3[1] as $org) { $ents[$org] = ($ents[$org] ?? 0) + 2; }
            }
        }
        arsort($ents);
        return $ents; // label => count
    }
}

if (!function_exists('ai_eg_topics')) {
    /**
     * Topic n-gram çıkarımı (1–3 gram) + stopword filtresi
     * @return array [unigrams=>map, bigrams=>map, trigrams=>map]
     */
    function ai_eg_topics(string $text): array {
        $toks = ai_eg_tokens(mb_strtolower($text,'UTF-8'));
        // stopword temizle + min len 3
        $toks = array_values(array_filter($toks, fn($w)=>!ai_eg_is_stop($w) && mb_strlen($w,'UTF-8')>=3));
        $uni=[]; $bi=[]; $tri=[];
        foreach ($toks as $w) { $uni[$w]=($uni[$w]??0)+1; }
        $n=count($toks);
        for($i=0;$i<$n-1;$i++){
            $bg=$toks[$i].' '.$toks[$i+1];
            $bi[$bg]=($bi[$bg]??0)+1;
        }
        for($i=0;$i<$n-2;$i++){
            $tg=$toks[$i].' '.$toks[$i+1].' '.$toks[$i+2];
            $tri[$tg]=($tri[$tg]??0)+1;
        }
        arsort($uni); arsort($bi); arsort($tri);
        return ['uni'=>$uni,'bi'=>$bi,'tri'=>$tri];
    }
}

/* =========================================================
 * Co-occurrence (slide window) & TF-IDF & Cosine
 * ======================================================= */

if (!function_exists('ai_eg_cooccur')) {
    /**
     * @param string[] $tokens  (lowercased, stopwords removed)
     * @param int $window       eş-görülüm penceresi (varsayılan 8)
     * @return array list of edges [ 'a b' => weight ]
     */
    function ai_eg_cooccur(array $tokens, int $window = 8): array {
        $edges = [];
        $n = count($tokens);
        for ($i=0; $i<$n; $i++) {
            $a = $tokens[$i];
            if ($a==='' || ai_eg_is_stop($a)) continue;
            for ($j=$i+1; $j<min($n, $i+$window); $j++) {
                $b = $tokens[$j];
                if ($b==='' || ai_eg_is_stop($b)) continue;
                if ($a === $b) continue;
                $k = $a < $b ? "$a|$b" : "$b|$a";
                $edges[$k] = ($edges[$k] ?? 0) + 1;
            }
        }
        arsort($edges);
        return $edges;
    }
}

if (!function_exists('ai_eg_tf_idf')) {
    /**
     * @param array $docs list<array term=>freq>
     * @return array [vectors, idf]
     */
    function ai_eg_tf_idf(array $docs): array {
        $df = [];
        foreach ($docs as $d) {
            foreach ($d as $t=>$f) { $df[$t] = ($df[$t] ?? 0) + 1; }
        }
        $N = max(1, count($docs));
        $idf = [];
        foreach ($df as $t=>$dfv) {
            $idf[$t] = log( ($N + 1) / ($dfv + 1) ) + 1.0; // smoothed
        }
        $vecs = [];
        foreach ($docs as $idx=>$d) {
            $vec = [];
            $maxf = max(1, max($d));
            foreach ($d as $t=>$f) {
                $tf = 0.5 + 0.5 * ($f / $maxf); // augmented tf
                $vec[$t] = $tf * ($idf[$t] ?? 1.0);
            }
            $vecs[$idx] = $vec;
        }
        return [$vecs, $idf];
    }
}

if (!function_exists('ai_eg_cosine')) {
    function ai_eg_cosine(array $v1, array $v2): float {
        $dot=0.0; $n1=0.0; $n2=0.0;
        $keys = array_unique(array_merge(array_keys($v1), array_keys($v2)));
        foreach ($keys as $k) {
            $a = (float)($v1[$k] ?? 0);
            $b = (float)($v2[$k] ?? 0);
            $dot += $a*$b;
            $n1 += $a*$a; $n2 += $b*$b;
        }
        if ($n1<=0 || $n2<=0) return 0.0;
        return $dot / (sqrt($n1)*sqrt($n2));
    }
}

/* =========================================================
 * Ana API: Post/Global Graph
 * ======================================================= */

if (!function_exists('ai_entity_graph_for_post')) {
    /**
     * Tek yazı için entity/topic graph döndürür.
     * @return array {nodes, edges, meta}
     */
    function ai_entity_graph_for_post(int $post_id, array $opts = []): array {
        $ttl = (int)($opts['ttl'] ?? 1800);
        $key = ['entity_graph_post', $post_id, $opts];

        $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
        $scope = function_exists('ai_seo_rate_scope')
            ? ai_seo_rate_scope($site, 'entity', 'post')
            : ('site:'.$site.'|prov:entity|ep:post');

        [$ok, $metaRL] = ai_seo_rate_allow($scope, 40, 60, ['mode'=>'sliding','cost'=>1]);
        if (!$ok) return ['error'=>'rate_limit','meta'=>$metaRL];

        return ai_seo_cache_remember($key, $ttl, function () use ($post_id, $opts) {
            $p = get_post($post_id);
            if (!$p || $p->post_status!=='publish') return ['error'=>'not_found'];
            $title = (string)get_the_title($post_id);
            $content = (string)$p->post_content;
            $text = ai_eg_clean($title.' '.$content);

            $ents  = ai_eg_detect_entities($text);
            $topics= ai_eg_topics(mb_strtolower($text,'UTF-8'));
            $toks  = array_values(array_filter(ai_eg_tokens(mb_strtolower($text,'UTF-8')), fn($w)=>!ai_eg_is_stop($w) && mb_strlen($w,'UTF-8')>=3));
            $co    = ai_eg_cooccur($toks, (int)($opts['window'] ?? 8));

            // node derleme
            $nodes = [];
            $push = function($id,$label,$type,$score,$df=1) use (&$nodes){
                if (!isset($nodes[$id])) $nodes[$id] = ['id'=>$id,'label'=>$label,'type'=>$type,'score'=>0.0,'df'=>$df];
                $nodes[$id]['score'] = max($nodes[$id]['score'], (float)$score);
            };

            // Entities
            $i=0;
            foreach (array_slice($ents,0,40) as $lab=>$cnt) {
                $id = 'E:'.md5($lab);
                $push($id,$lab,'entity', min(1.0, 0.4 + $cnt/10), $cnt);
                $i++;
            }
            // Topics (bi/tri öncelik)
            foreach (array_slice($topics['tri'],0,30) as $lab=>$cnt) {
                $push('T:'.md5('3|'.$lab), $lab, 'topic', min(1.0, 0.35 + $cnt/8), $cnt);
            }
            foreach (array_slice($topics['bi'],0,40) as $lab=>$cnt) {
                $push('T:'.md5('2|'.$lab), $lab, 'topic', min(1.0, 0.30 + $cnt/10), $cnt);
            }
            foreach (array_slice($topics['uni'],0,30) as $lab=>$cnt) {
                if (mb_strlen($lab,'UTF-8')<4) continue;
                $push('T:'.md5('1|'.$lab), $lab, 'topic', min(1.0, 0.25 + $cnt/20), $cnt);
            }

            // edges (co-occurrence)
            $edges = [];
            foreach (array_slice($co,0,400) as $pair=>$w) {
                [$a,$b] = explode('|',$pair);
                // eşleşecek node id'leri: önce topic uniq id üretelim
                $aid = 'T:'.md5('1|'.$a);
                $bid = 'T:'.md5('1|'.$b);
                if (!isset($nodes[$aid])) $nodes[$aid] = ['id'=>$aid,'label'=>$a,'type'=>'topic','score'=>0.15,'df'=>$w];
                if (!isset($nodes[$bid])) $nodes[$bid] = ['id'=>$bid,'label'=>$b,'type'=>'topic','score'=>0.15,'df'=>$w];
                $edges[] = ['s'=>$aid,'t'=>$bid,'w'=>(int)$w];
            }

            // basit budama (çok zayıf skorları düş)
            $nodes = array_values(array_filter($nodes, fn($n)=>($n['score'] ?? 0) >= 0.18));

            $out = [
                'nodes' => $nodes,
                'edges' => $edges,
                'meta'  => [
                    'generated_at'=>gmdate('c'),
                    'post_id'=>$post_id,
                    'counts'=>['entities'=>count($ents),'topics'=>count($topics['uni'])+count($topics['bi'])+count($topics['tri']),'edges'=>count($edges)],
                ]
            ];
            ai_seo_log('entity_graph_post', ['post_id'=>$post_id,'nodes'=>count($nodes),'edges'=>count($edges)]);
            return $out;
        });
    }
}

if (!function_exists('ai_entity_graph_build')) {
    /**
     * Site genelinde son N yayın üzerinden graph oluşturur
     * @return array {nodes, edges, meta, idf?}
     */
    function ai_entity_graph_build(?array $args = null, array $opts = []): array {
        $args = $args ?: ['limit'=>60];
        $limit = max(5, min(200, (int)($args['limit'] ?? 60)));
        $ttl = (int)($opts['ttl'] ?? 1200);
        $key = ['entity_graph_site', $limit, $opts];

        $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
        $scope = function_exists('ai_seo_rate_scope')
            ? ai_seo_rate_scope($site, 'entity', 'site')
            : ('site:'.$site.'|prov:entity|ep:site');

        [$ok, $metaRL] = ai_seo_rate_allow($scope, 10, 60, ['mode'=>'sliding','cost'=>1]);
        if (!$ok) return ['error'=>'rate_limit','meta'=>$metaRL];

        return ai_seo_cache_remember($key, $ttl, function () use ($limit, $opts) {
            $q = new WP_Query([
                'post_type'=>['post'],
                'post_status'=>['publish'],
                'posts_per_page'=>$limit,
                'orderby'=>'date',
                'order'=>'DESC',
                'no_found_rows'=>true,
                'fields'=>'ids',
            ]);
            $ids = array_map('intval', $q->posts ?? []);
            wp_reset_postdata();
            if (empty($ids)) return ['nodes'=>[], 'edges'=>[], 'meta'=>['generated_at'=>gmdate('c'),'count'=>0]];

            $docs = []; // unigram freq per post (for tfidf)
            $perPostNodes = [];
            $globalEdges = [];
            $globalNodes = [];

            foreach ($ids as $pid) {
                $p = get_post($pid); if (!$p) continue;
                $txt = ai_eg_clean(get_the_title($pid).' '.$p->post_content);
                $ents = ai_eg_detect_entities($txt);
                $topics = ai_eg_topics(mb_strtolower($txt,'UTF-8'));
                $toks = array_values(array_filter(ai_eg_tokens(mb_strtolower($txt,'UTF-8')), fn($w)=>!ai_eg_is_stop($w) && mb_strlen($w,'UTF-8')>=3));
                $co = ai_eg_cooccur($toks, (int)($opts['window'] ?? 8));

                // DOC unigram freqs (tfidf)
                $docs[] = $topics['uni'];

                // per-post nodes
                $nodes = [];
                $push = function($id,$label,$type,$score,$df=1) use (&$nodes){
                    if (!isset($nodes[$id])) $nodes[$id] = ['id'=>$id,'label'=>$label,'type'=>$type,'score'=>0.0,'df'=>$df];
                    $nodes[$id]['score'] = max($nodes[$id]['score'], (float)$score);
                };
                foreach (array_slice($ents,0,30) as $lab=>$cnt)   $push('E:'.md5($lab), $lab, 'entity', min(1.0, 0.45 + $cnt/10), $cnt);
                foreach (array_slice($topics['tri'],0,25) as $lab=>$cnt) $push('T:'.md5('3|'.$lab), $lab, 'topic', min(1.0, 0.35 + $cnt/8), $cnt);
                foreach (array_slice($topics['bi'],0,30)  as $lab=>$cnt) $push('T:'.md5('2|'.$lab), $lab, 'topic', min(1.0, 0.30 + $cnt/10), $cnt);
                foreach (array_slice($topics['uni'],0,25) as $lab=>$cnt) {
                    if (mb_strlen($lab,'UTF-8')<4) continue;
                    $push('T:'.md5('1|'.$lab), $lab, 'topic', min(1.0, 0.25 + $cnt/20), $cnt);
                }

                // co-occurrence edges
                foreach (array_slice($co,0,200) as $pair=>$w) {
                    [$a,$b] = explode('|',$pair);
                    $aid = 'T:'.md5('1|'.$a);
                    $bid = 'T:'.md5('1|'.$b);
                    if (!isset($nodes[$aid])) $nodes[$aid] = ['id'=>$aid,'label'=>$a,'type'=>'topic','score'=>0.12,'df'=>$w];
                    if (!isset($nodes[$bid])) $nodes[$bid] = ['id'=>$bid,'label'=>$b,'type'=>'topic','score'=>0.12,'df'=>$w];
                    $k = $aid < $bid ? "$aid|$bid" : "$bid|$aid";
                    $globalEdges[$k] = ($globalEdges[$k] ?? 0) + $w;
                }

                $perPostNodes[$pid] = $nodes;
                foreach ($nodes as $id=>$n) {
                    if (!isset($globalNodes[$id])) $globalNodes[$id] = $n;
                    else $globalNodes[$id]['score'] = max($globalNodes[$id]['score'], $n['score']);
                    $globalNodes[$id]['df'] = ($globalNodes[$id]['df'] ?? 0) + 1;
                }
            }

            // TF-IDF & cosine: benzer konuları bağlamak için ek kenarlar (hafif)
            [$vecs, $idf] = ai_eg_tf_idf($docs);
            // Yüksek IDF’li (ayrıştırıcı) terimleri node skoruna katkı olarak ekle
            foreach ($globalNodes as $id=>&$n) {
                if ($n['type'] !== 'topic') continue;
                $lab = $n['label'];
                $idfVal = $idf[$lab] ?? null;
                if ($idfVal !== null) $n['score'] = min(1.0, $n['score'] + min(0.25, $idfVal/3));
            }
            unset($n);

            // Graph derlemesi
            $edges = [];
            foreach ($globalEdges as $k=>$w) {
                [$s,$t] = explode('|',$k);
                $edges[] = ['s'=>$s,'t'=>$t,'w'=>(int)$w];
            }

            // Budama (çok zayıf)
            $nodes = array_values(array_filter($globalNodes, fn($n)=>($n['score'] ?? 0) >= 0.2));
            usort($nodes, fn($a,$b)=>($b['score']<=>$a['score']));

            $out = [
                'nodes' => array_slice($nodes, 0, 800),
                'edges' => array_slice($edges, 0, 2000),
                'meta'  => [
                    'generated_at'=>gmdate('c'),
                    'count_posts'=>count($ids),
                    'idf_terms'=>count($idf),
                    'limits'=>['nodes'=>800,'edges'=>2000]
                ],
                'idf'   => $idf,
            ];
            ai_seo_log('entity_graph_site', ['posts'=>count($ids),'nodes'=>count($out['nodes']),'edges'=>count($out['edges'])]);
            return $out;
        });
    }
}

/* =========================================================
 * REST Uçları
 * ======================================================= */

if (!function_exists('ai_entity_graph_register_rest')) {
    function ai_entity_graph_register_rest(): void {

        // Site-wide graph
        register_rest_route('ai-seo/v1', '/entity-graph', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $limit = (int)($req->get_param('limit') ?? 60);
                $ttl   = (int)($req->get_param('ttl')   ?? 1200);
                $res = ai_entity_graph_build(['limit'=>$limit], ['ttl'=>$ttl]);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);

        // Single post graph
        register_rest_route('ai-seo/v1', '/entity-graph/post/(?P<id>\d+)', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $id  = (int)$req['id'];
                $ttl = (int)($req->get_param('ttl') ?? 1800);
                $res = ai_entity_graph_for_post($id, ['ttl'=>$ttl]);
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);
    }
}
add_action('rest_api_init', 'ai_entity_graph_register_rest');

