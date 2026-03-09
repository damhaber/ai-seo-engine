<?php
/**
 * AI SEO Engine — Algorithms: cluster.php
 * ---------------------------------------------------------
 * Topic Cluster & Pillar-Page Haritalama
 * - Kaynak: entity-graph (nodes/edges)
 * - Yöntem: ağırlık eşiklerine göre bileşenler (connected components)
 * - Çıktı: { meta, clusters:[{id, size, nodes[], edges[], pillar}] }
 *
 * @package   masal-panel/modules/ai-seo-engine
 * @author    Yokno
 * @license   Proprietary
 * @since     1.0.0
 *
 * AI-META:
 *   module: ai-seo-engine
 *   file: algorithms/cluster.php
 *   title: Topic Cluster Engine
 *   version: 1.0.0
 *   status: stable
 *   paths:
 *     logs: logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/** =========================================================
 *  Yardımcılar
 * ======================================================= */

/** Grafı, edge ağırlık eşiğine göre sadeleştir (weight >= thr) */
if (!function_exists('ai_cluster_filter_edges')) {
    function ai_cluster_filter_edges(array $edges, float $thr): array {
        $out = [];
        foreach ($edges as $e) {
            $w = isset($e['weight']) ? (float)$e['weight'] : 0.0;
            if ($w >= $thr) $out[] = ['from'=>(string)$e['from'], 'to'=>(string)$e['to'], 'weight'=>$w];
        }
        return $out;
    }
}

/** Grafın bağlı bileşenlerini çıkar (undir) */
if (!function_exists('ai_cluster_components')) {
    function ai_cluster_components(array $nodes, array $edges): array {
        $adj = [];
        foreach ($nodes as $n) {
            $id = (string)($n['id'] ?? '');
            if ($id === '') continue;
            $adj[$id] = $adj[$id] ?? [];
        }
        foreach ($edges as $e) {
            $a = (string)$e['from']; $b = (string)$e['to'];
            if ($a === '' || $b === '' || $a === $b) continue;
            $adj[$a][] = $b; $adj[$b][] = $a;
        }
        $seen = []; $comps = [];
        foreach (array_keys($adj) as $v) {
            if (isset($seen[$v])) continue;
            $q = [$v]; $seen[$v] = 1; $comp = [];
            while ($q) {
                $u = array_pop($q);
                $comp[] = $u;
                foreach ($adj[$u] as $w) {
                    if (!isset($seen[$w])) { $seen[$w] = 1; $q[] = $w; }
                }
            }
            $comps[] = $comp;
        }
        return $comps;
    }
}

/** Düğüm map’i: id → node (count/type) */
if (!function_exists('ai_cluster_node_map')) {
    function ai_cluster_node_map(array $nodes): array {
        $map = [];
        foreach ($nodes as $n) {
            if (!isset($n['id'])) continue;
            $id = (string)$n['id'];
            $map[$id] = [
                'id'    => $id,
                'count' => (int)($n['count'] ?? 1),
                'type'  => (string)($n['type'] ?? 'topic'),
            ];
        }
        return $map;
    }
}

/** Bileşen içindeki en iyi "pillar" düğümü seç (count + derece) */
if (!function_exists('ai_cluster_choose_pillar')) {
    function ai_cluster_choose_pillar(array $ids, array $node_map, array $edges): string {
        $deg = array_fill_keys($ids, 0);
        foreach ($edges as $e) {
            $a = (string)$e['from']; $b = (string)$e['to'];
            if (isset($deg[$a])) $deg[$a] += 1;
            if (isset($deg[$b])) $deg[$b] += 1;
        }
        $best = ''; $bestScore = -1;
        foreach ($ids as $id) {
            $cnt = (int)($node_map[$id]['count'] ?? 1);
            $score = $cnt * 1.0 + ($deg[$id] ?? 0) * 0.75; // ağırlıklı puan
            if ($score > $bestScore) { $bestScore = $score; $best = $id; }
        }
        return $best ?: (string)reset($ids);
    }
}

/** Bileşene ait alt-kenarları filtrele */
if (!function_exists('ai_cluster_edges_for')) {
    function ai_cluster_edges_for(array $ids, array $edges): array {
        $in = array_flip($ids); $out = [];
        foreach ($edges as $e) {
            $a = (string)$e['from']; $b = (string)$e['to'];
            if (isset($in[$a]) && isset($in[$b])) $out[] = $e;
        }
        return $out;
    }
}

/** =========================================================
 *  Çekirdek: Entity Graph → Topic Clusters
 * ======================================================= */

/**
 * @param array $graph  entity-graph çıktısı {nodes, edges, meta}
 * @param array $opts   ['min_size'=>2,'edge_threshold'=>0.35,'max_clusters'=>20]
 * @return array {meta, clusters:[{id,size,nodes,edges,pillar}]}
 */
if (!function_exists('ai_cluster_from_graph')) {
    function ai_cluster_from_graph(array $graph, array $opts = []): array {
        $nodes = (array)($graph['nodes'] ?? []);
        $edges = (array)($graph['edges'] ?? []);

        $thr         = max(0.0, min(1.0, (float)($opts['edge_threshold'] ?? 0.35)));
        $min_size    = max(1, (int)($opts['min_size'] ?? 2));
        $maxClusters = max(1, (int)($opts['max_clusters'] ?? 20));

        // Eşiklenmiş kenarlar
        $e2      = ai_cluster_filter_edges($edges, $thr);
        $nodeMap = ai_cluster_node_map($nodes);

        // Bağlı bileşenleri bul
        $comps = ai_cluster_components($nodes, $e2);
        // Boyuta göre sırala (büyük → küçük)
        usort($comps, fn($a,$b) => count($b) <=> count($a));

        $clusters = []; $idx = 1;
        foreach ($comps as $comp) {
            if (count($comp) < $min_size) continue;
            $subEdges = ai_cluster_edges_for($comp, $e2);
            $pillar = ai_cluster_choose_pillar($comp, $nodeMap, $subEdges);
            $clusters[] = [
                'id'     => 'cluster-' . $idx,
                'size'   => count($comp),
                'nodes'  => array_values($comp),
                'edges'  => array_values($subEdges),
                'pillar' => $pillar,
            ];
            $idx++;
            if (count($clusters) >= $maxClusters) break;
        }

        $out = [
            'meta' => [
                'generated_at'   => gmdate('c'),
                'edge_threshold' => $thr,
                'min_size'       => $min_size,
                'max_clusters'   => $maxClusters,
                'count_clusters' => count($clusters),
                'source_nodes'   => count($nodes),
                'source_edges'   => count($edges),
            ],
            'clusters' => $clusters,
        ];

        ai_seo_log('topic_clusters_built', [
            'clusters' => $out['meta']['count_clusters'],
            'thr'      => $thr,
            'min_size' => $min_size,
            'max'      => $maxClusters,
        ]);

        return $out;
    }
}

/** =========================================================
 *  Dış API: Yazılardan Cluster üret (entity-graph üzerinden)
 * ======================================================= */

/**
 * @param ?array $posts  WP_Post[] veya null (null ise son 10 yayın)
 * @param array  $opts   ['limit'=>60,'edge_threshold'=>0.35,'min_size'=>2,'max_clusters'=>20,'ttl'=>3600]
 * @return array {meta, clusters}
 */
if (!function_exists('ai_topic_clusters_build')) {
    function ai_topic_clusters_build(?array $posts = null, array $opts = []): array {
        // Rate-limit
        $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
        $scope = function_exists('ai_seo_rate_scope')
            ? ai_seo_rate_scope($site, 'entity', 'clusters')
            : ('site:'.$site.'|prov:entity|ep:clusters');

        [$ok, $meta] = ai_seo_rate_allow($scope, 15, 60, ['mode'=>'sliding', 'cost'=>1]);
        if (!$ok) {
            ai_seo_log('topic_clusters_throttled', ['meta'=>$meta], 'warn');
            return ['error'=>'rate_limit', 'meta'=>$meta];
        }

        $limit        = (int)($opts['limit'] ?? 60);
        $edge_thr     = (float)($opts['edge_threshold'] ?? 0.35);
        $min_size     = (int)($opts['min_size'] ?? 2);
        $max_clusters = (int)($opts['max_clusters'] ?? 20);
        $ttl          = (int)($opts['ttl'] ?? 3600);

        // entity-graph üret/hazırla
        if (!function_exists('ai_entity_graph_build')) {
            ai_seo_log('topic_clusters_missing_entity_graph', [], 'error');
            return ['error'=>'missing_entity_graph'];
        }

        $key = [
            'topic_clusters',
            'site'  => $site,
            'opts'  => compact('limit','edge_thr','min_size','max_clusters'),
            'ids'   => empty($posts) ? 'latest:10' : wp_list_pluck($posts, 'ID'),
        ];

        return ai_seo_cache_remember($key, $ttl, function () use ($posts, $limit, $edge_thr, $min_size, $max_clusters) {
            $graph = ai_entity_graph_build($posts, ['max_nodes'=>$limit]);
            if (isset($graph['error'])) return $graph;
            return ai_cluster_from_graph($graph, [
                'edge_threshold' => $edge_thr,
                'min_size'       => $min_size,
                'max_clusters'   => $max_clusters,
            ]);
        });
    }
}

/** Tek bir yazı için kısa yol */
if (!function_exists('ai_topic_clusters_for_post')) {
    function ai_topic_clusters_for_post(int $post_id, array $opts = []): array {
        $p = get_post($post_id);
        if (!$p || $p->post_type !== 'post') return ['error'=>'not_found'];
        return ai_topic_clusters_build([$p], $opts);
    }
}

/** =========================================================
 *  REST: /ai-seo/v1/topic-clusters  &  /ai-seo/v1/topic-clusters/post/<id>
 * ======================================================= */

if (!function_exists('ai_topic_clusters_register_rest')) {
    function ai_topic_clusters_register_rest(): void {
        // Site genel cluster
        register_rest_route('ai-seo/v1', '/topic-clusters', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $limit        = (int)($req->get_param('limit')          ?: 60);
                $edge_thr     = (float)($req->get_param('edge_threshold') ?: 0.35);
                $min_size     = (int)($req->get_param('min_size')       ?: 2);
                $max_clusters = (int)($req->get_param('max_clusters')   ?: 20);
                $ttl          = (int)($req->get_param('ttl')            ?: 3600);

                $res = ai_topic_clusters_build(null, compact('limit','edge_thr','min_size','max_clusters','ttl'));
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);

        // Tek yazı bazında
        register_rest_route('ai-seo/v1', '/topic-clusters/post/(?P<id>\d+)', [
            'methods'  => 'GET',
            'callback' => function (WP_REST_Request $req) {
                $id           = (int)$req['id'];
                $limit        = (int)($req->get_param('limit')          ?: 40);
                $edge_thr     = (float)($req->get_param('edge_threshold') ?: 0.30);
                $min_size     = (int)($req->get_param('min_size')       ?: 1);
                $max_clusters = (int)($req->get_param('max_clusters')   ?: 12);
                $ttl          = (int)($req->get_param('ttl')            ?: 1800);

                $res = ai_topic_clusters_for_post($id, compact('limit','edge_thr','min_size','max_clusters','ttl'));
                return new WP_REST_Response($res, 200);
            },
            'permission_callback' => function () { return current_user_can('manage_options'); },
        ]);
    }
}
add_action('rest_api_init', 'ai_topic_clusters_register_rest');

