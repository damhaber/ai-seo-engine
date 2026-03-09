<?php
/**
 * AI SEO Engine — REST API uçları (tam dosya)
 * Namespace: ai-seo/v1
 *
 * Uçlar:
 *  - GET  /health
 *  - GET  /serp/web?q=...
 *  - GET  /entity-graph?limit=40
 *  - GET  /schema/article?post=ID
 *  - GET  /schema/product?post=ID
 *  - GET  /schema/video?post=ID
 *  - GET  /schema/howto?post=ID
 *  - GET  /schema/faq?post=ID
 *  - GET  /schema/organization
 *  - GET  /schema/graph?post=ID (opsiyonel)
 */

if (!defined('ABSPATH')) { exit; }

/** ----------------------------------------------------------------------------
 * Yardımcılar
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_rest_json')) {
    function aiseo_rest_json($data, int $status = 200) {
        return new WP_REST_Response($data, $status);
    }
}

if (!function_exists('aiseo_trim')) {
    function aiseo_trim($v) { return is_string($v) ? trim($v) : $v; }
}

if (!function_exists('aiseo_int_bound')) {
    function aiseo_int_bound($v, int $min, int $max, int $fallback) {
        $n = (int) $v;
        if ($n < $min || $n > $max) { return $fallback; }
        return $n;
    }
}

/** Rate-limit: endpoint + IP bazlı (transient) */
if (!function_exists('aiseo_rest_guard')) {
    function aiseo_rest_guard(string $ep, int $limit = 60, int $window = 60) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '0.0.0.0';
        $k  = 'aiseo_rest_' . md5($ip . '|' . $ep);
        $c  = (int) get_transient($k);
        if ($c >= $limit) {
            return new WP_Error('rate_limited', __('Too Many Requests', 'ai-seo-engine'), array('status' => 429));
        }
        set_transient($k, $c + 1, max(1, $window));
        return true;
    }
}

/** Cache okuma/yazma — core/ai-cache.php varsa kullan */
if (!function_exists('aiseo_cache_try_get')) {
    function aiseo_cache_try_get(string $ns, string $key) {
        return function_exists('aiseo_cache_get') ? aiseo_cache_get($ns, $key) : false;
    }
}
if (!function_exists('aiseo_cache_try_set')) {
    function aiseo_cache_try_set(string $ns, string $key, $val, int $ttl) {
        return function_exists('aiseo_cache_set') ? aiseo_cache_set($ns, $key, $val, $ttl) : false;
    }
}
if (!function_exists('aiseo_ttls')) {
    function aiseo_ttls(): array {
        if (function_exists('aiseo_cache_ttls')) {
            return aiseo_cache_ttls();
        }
        return array('serp'=>300, 'telemetry'=>600, 'graph'=>600);
    }
}

/** Locale → (lang, region, hl, gl, mkt) */
if (!function_exists('aiseo_market_hint')) {
    function aiseo_market_hint(): array {
        $loc = get_locale();           // örn: tr_TR
        $p   = explode('_', $loc);
        $lang   = strtolower($p[0] ?? 'en');
        $region = strtoupper($p[1] ?? 'US');
        return array(
            'lang'   => $lang,
            'region' => $region,
            'hl'     => $lang,
            'gl'     => $region,
            'mkt'    => $lang . '-' . $region,
        );
    }
}

/** ----------------------------------------------------------------------------
 * HEALTH
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_rest_health')) {
    function aiseo_rest_health(WP_REST_Request $req) {
        return aiseo_rest_json(array(
            'ok'      => true,
            'time'    => current_time('mysql'),
            'version' => defined('AISEO_VERSION') ? AISEO_VERSION : 'n/a',
            'wp'      => get_bloginfo('version'),
            'php'     => PHP_VERSION,
            'locale'  => get_locale(),
        ), 200);
    }
}

/** ----------------------------------------------------------------------------
 * SERP /web
 *  - aiseo_serp_driver_web() varsa onu kullanır
 *  - yoksa zarif boş dönüş
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_rest_serp_web')) {
    function aiseo_rest_serp_web(WP_REST_Request $req) {
        // Rate-limit
        $guard = aiseo_rest_guard('serp_web', 60, 60);
        if (is_wp_error($guard)) { return $guard; }

        // Param
        $q = aiseo_trim($req->get_param('q'));
        if (!$q) {
            return new WP_Error('bad_request', __('Parametre eksik: q', 'ai-seo-engine'), array('status' => 400));
        }

        // Cache
        $ttls = aiseo_ttls();
        $hint = aiseo_market_hint();
        $ckey = 'serp:web:' . md5(strtolower($q) . '|' . $hint['mkt']);
        if (($cached = aiseo_cache_try_get('serp', $ckey)) !== false) {
            return aiseo_rest_json(array(
                'ok'      => true,
                'query'   => $q,
                'results' => $cached,
                'cached'  => true,
            ), 200);
        }

        // Sürücü
        $results = array();
        if (function_exists('aiseo_serp_driver_web')) {
            try {
                $results = aiseo_serp_driver_web($q, array(
                    'locale' => get_locale(),
                    'site'   => home_url('/'),
                ));
            } catch (Throwable $e) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error', 'serp_driver_error', array('msg' => $e->getMessage()));
                }
                $results = array();
            }
        }

        aiseo_cache_try_set('serp', $ckey, $results, (int) ($ttls['serp'] ?? 300));

        return aiseo_rest_json(array(
            'ok'      => true,
            'query'   => $q,
            'results' => $results,
            'cached'  => false,
        ), 200);
    }
}

/** ----------------------------------------------------------------------------
 * ENTITY GRAPH
 *  - aiseo_build_entity_graph(limit) varsa onu kullanır
 *  - yoksa boş dizi
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_rest_entity_graph')) {
    function aiseo_rest_entity_graph(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('entity_graph', 120, 60);
        if (is_wp_error($guard)) { return $guard; }

        $limit = aiseo_int_bound($req->get_param('limit'), 1, 200, 40);

        // Cache
        $ttls = aiseo_ttls();
        $ckey = 'entity:graph:' . $limit;
        if (($cached = aiseo_cache_try_get('graph', $ckey)) !== false) {
            return aiseo_rest_json(array(
                'ok'    => true,
                'limit' => $limit,
                'graph' => $cached,
                'cached'=> true,
            ), 200);
        }

        $graph = array();
        if (function_exists('aiseo_build_entity_graph')) {
            try {
                $graph = aiseo_build_entity_graph($limit);
            } catch (Throwable $e) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error', 'entity_graph_error', array('msg' => $e->getMessage()));
                }
                $graph = array();
            }
        }

        aiseo_cache_try_set('graph', $ckey, $graph, (int) ($ttls['graph'] ?? 600));

        return aiseo_rest_json(array(
            'ok'    => true,
            'limit' => $limit,
            'graph' => $graph,
            'cached'=> false,
        ), 200);
    }
}

/** ----------------------------------------------------------------------------
 * SCHEMA Helpers
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_require_post_id')) {
    function aiseo_require_post_id(WP_REST_Request $req) {
        $post_id = (int) $req->get_param('post');
        if ($post_id <= 0) {
            return new WP_Error('bad_request', __('Parametre eksik: post', 'ai-seo-engine'), array('status' => 400));
        }
        return $post_id;
    }
}

if (!function_exists('aiseo_schema_resp')) {
    function aiseo_schema_resp($json) {
        if (!is_array($json)) { $json = array(); }
        return aiseo_rest_json(array('ok'=>true, 'schema'=>$json), 200);
    }
}

/** ----------------------------------------------------------------------------
 * SCHEMA endpoints
 *  - Algoritma dosyaları varsa çağırır; yoksa boş json döner
 * ---------------------------------------------------------------------------*/
if (!function_exists('aiseo_rest_schema_article')) {
    function aiseo_rest_schema_article(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_article', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = aiseo_require_post_id($req); if (is_wp_error($post_id)) { return $post_id; }

        $json = array();
        if (function_exists('aiseo_schema_article')) {
            try { $json = aiseo_schema_article($post_id); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_article_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_product')) {
    function aiseo_rest_schema_product(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_product', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = aiseo_require_post_id($req); if (is_wp_error($post_id)) { return $post_id; }

        $json = array();
        if (function_exists('aiseo_schema_product')) {
            try { $json = aiseo_schema_product($post_id); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_product_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_video')) {
    function aiseo_rest_schema_video(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_video', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = aiseo_require_post_id($req); if (is_wp_error($post_id)) { return $post_id; }

        $json = array();
        if (function_exists('aiseo_schema_video')) {
            try { $json = aiseo_schema_video($post_id); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_video_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_howto')) {
    function aiseo_rest_schema_howto(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_howto', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = aiseo_require_post_id($req); if (is_wp_error($post_id)) { return $post_id; }

        $json = array();
        if (function_exists('aiseo_schema_howto')) {
            try { $json = aiseo_schema_howto($post_id); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_howto_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_faq')) {
    function aiseo_rest_schema_faq(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_faq', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = aiseo_require_post_id($req); if (is_wp_error($post_id)) { return $post_id; }

        $json = array();
        if (function_exists('aiseo_schema_faq')) {
            try { $json = aiseo_schema_faq($post_id); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_faq_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_organization')) {
    function aiseo_rest_schema_organization(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_organization', 120, 60);
        if (is_wp_error($guard)) { return $guard; }

        $json = array();
        if (function_exists('aiseo_schema_organization')) {
            try { $json = aiseo_schema_organization(); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_organization_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

if (!function_exists('aiseo_rest_schema_graph')) {
    function aiseo_rest_schema_graph(WP_REST_Request $req) {
        $guard = aiseo_rest_guard('schema_graph', 120, 60);
        if (is_wp_error($guard)) { return $guard; }
        $post_id = (int) $req->get_param('post'); // opsiyonel

        $json = array();
        if (function_exists('aiseo_schema_graph')) {
            try { $json = aiseo_schema_graph($post_id > 0 ? $post_id : null); }
            catch (Throwable $e) { if (function_exists('aiseo_log_jsonl')) { aiseo_log_jsonl('error','schema_graph_error',array('msg'=>$e->getMessage())); } }
        }
        return aiseo_schema_resp($json);
    }
}

/** ----------------------------------------------------------------------------
 * Kayıt (rest_api_init)
 * ---------------------------------------------------------------------------*/
add_action('rest_api_init', function () {
    if (!function_exists('register_rest_route')) { return; }
    $ns = 'ai-seo/v1';

    // Health
    register_rest_route($ns, '/health', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_health',
        'permission_callback' => '__return_true',
    ));

    // SERP
    register_rest_route($ns, '/serp/web', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_serp_web',
        'permission_callback' => '__return_true',
        'args' => array(
            'q' => array('required'=>true, 'type'=>'string'),
        ),
    ));

    // Entity-Graph
    register_rest_route($ns, '/entity-graph', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_entity_graph',
        'permission_callback' => '__return_true',
        'args' => array(
            'limit' => array('required'=>false, 'type'=>'integer'),
        ),
    ));

    // Schema endpoints
    register_rest_route($ns, '/schema/article', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_article',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>true, 'type'=>'integer'),
        ),
    ));
    register_rest_route($ns, '/schema/product', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_product',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>true, 'type'=>'integer'),
        ),
    ));
    register_rest_route($ns, '/schema/video', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_video',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>true, 'type'=>'integer'),
        ),
    ));
    register_rest_route($ns, '/schema/howto', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_howto',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>true, 'type'=>'integer'),
        ),
    ));
    register_rest_route($ns, '/schema/faq', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_faq',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>true, 'type'=>'integer'),
        ),
    ));
    register_rest_route($ns, '/schema/organization', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_organization',
        'permission_callback' => '__return_true',
    ));
    register_rest_route($ns, '/schema/graph', array(
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'aiseo_rest_schema_graph',
        'permission_callback' => '__return_true',
        'args' => array(
            'post' => array('required'=>false, 'type'=>'integer'),
        ),
    ));
});


// --- LOG TAIL (admin-ajax) ---
   // --- LOG TAIL (admin-ajax) --- GÜVENLİ SÜRÜM ---
add_action('wp_ajax_aiseo_log_tail', function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['msg' => 'forbidden'], 403);
    }
    check_ajax_referer('aiseo_panel_nonce');

    $lines = isset($_POST['lines']) ? intval($_POST['lines']) : 200;
    if ($lines < 10)   { $lines = 10; }
    if ($lines > 1000) { $lines = 1000; }

    $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
    if (!$file) {
        wp_send_json_success(['ok' => true, 'data' => ['[AISEO] Log path tanımlı değil.']]);
    }
    if (!file_exists($file)) {
        ai_seo_log('log_tail_missing', ['file' => $file]);
        wp_send_json_success(['ok' => true, 'data' => ['[AISEO] Log dosyası bulunamadı: ' . $file]]);
    }

    $fp = @fopen($file, 'r');
    if (!$fp) {
        wp_send_json_success(['ok' => true, 'data' => ['[AISEO] Log dosyası açılamadı.']]);
    }

    $buffer = '';
    $chunk  = 4096;
    $pos    = -1;
    $rows   = [];
    $lineCount = 0;

    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);

    while ($pos > 0 && $lineCount < $lines) {
        $read = ($pos - $chunk) >= 0 ? $chunk : $pos;
        $pos -= $read;
        fseek($fp, $pos, SEEK_SET);
        $buffer = fread($fp, $read) . $buffer;
        while (($p = strrpos($buffer, "\n")) !== false) {
            $line = substr($buffer, $p + 1);
            $buffer = substr($buffer, 0, $p);
            if (trim($line) !== '') {
                $rows[] = rtrim($line, "\r\n");
                $lineCount++;
                if ($lineCount >= $lines) break 2;
            }
        }
    }
    fclose($fp);

    if (empty($rows)) {
        $rows[] = '[AISEO] Log dosyası boş.';
    }

    // En yeni satırlar altta olsun
    $rows = array_slice(array_reverse($rows), 0, $lines);

    wp_send_json_success(['ok' => true, 'data' => $rows]);
});

// --- EXPORT CSV (admin-post) ---
add_action('admin_post_aiseo_export_csv', function () {
    if (!current_user_can('manage_options')) {
        wp_die('Forbidden', 403);
    }
    check_admin_referer('aiseo_panel_nonce');

    $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
    if (!$file || !file_exists($file)) {
        wp_die(esc_html__('Log file not found.', 'ai-seo-engine'));
    }

    // Basit CSV: her satırı tek sütunda verir; JSONL istersen parse edebilirsin.
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ai-seo-engine-log-' . date('Ymd-His') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['line']); // tek kolon başlığı

    $fh = fopen($file, 'r');
    if ($fh) {
        while (($line = fgets($fh)) !== false) {
            fputcsv($out, [rtrim($line)]);
        }
        fclose($fh);
    }
    fclose($out);
    exit;
});

