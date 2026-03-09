<?php
/**
 * Plugin Name: AI SEO Engine
 * Description: SERP, Schema JSON-LD, Telemetry ve Entegrasyonlar için modüler SEO motoru.
 * Version: 1.0.2
 * Author: Masal Panel — Haberpro
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) { exit; }

/* ============================================================================
 * 0) Temel sabitler
 * ========================================================================== */
if (!defined('AISEO_VERSION'))  define('AISEO_VERSION', '1.0.2');
if (!defined('AISEO_FILE'))     define('AISEO_FILE', __FILE__);
if (!defined('AISEO_DIR'))      define('AISEO_DIR', __DIR__);
if (!defined('AISEO_BASENAME')) define('AISEO_BASENAME', plugin_basename(__FILE__));
if (!defined('AISEO_SETTINGS_OPTION')) define('AISEO_SETTINGS_OPTION', 'ai_seo_engine_settings');

/* ============================================================================
 * 1) URL tabanı (Masal Panel dizininden mutlak URL üretir) – TEK TANIM
 * ========================================================================== */
if (!function_exists('aiseo_base_url')) {
    function aiseo_base_url(): string {
        $dir  = wp_normalize_path(__DIR__);
        $root = wp_normalize_path(ABSPATH);
        $rel  = ltrim(str_replace($root, '', $dir), '/');
        return untrailingslashit(site_url('/' . $rel));
    }
}
if (!defined('AISEO_URL'))        define('AISEO_URL', aiseo_base_url());
if (!defined('AISEO_ASSETS_URL')) define('AISEO_ASSETS_URL', AISEO_URL . '/assets');
if (!defined('AISEO_ASSETS_DIR')) define('AISEO_ASSETS_DIR', AISEO_DIR . '/assets');

/* ============================================================================
 * 2) Dizin sabitleri
 * ========================================================================== */
if (!defined('AISEO_CORE_DIR'))         define('AISEO_CORE_DIR', AISEO_DIR . '/core');
if (!defined('AISEO_ALG_DIR'))          define('AISEO_ALG_DIR',  AISEO_DIR . '/algorithms');
if (!defined('AISEO_SCHEMA_DIR'))       define('AISEO_SCHEMA_DIR', AISEO_ALG_DIR . '/schema');
if (!defined('AISEO_INTEGRATIONS_DIR')) define('AISEO_INTEGRATIONS_DIR', AISEO_DIR . '/integrations');
if (!defined('AISEO_UI_DIR'))           define('AISEO_UI_DIR', AISEO_DIR . '/ui');

/* ============================================================================
 * 3) LOG yolunu ÖNCE sabitle (modül içindeki logs/)
 * ========================================================================== */
if (!defined('AISEO_LOG_DIR'))  define('AISEO_LOG_DIR', wp_normalize_path(AISEO_DIR . '/logs'));
if (!defined('AISEO_LOG_FILE')) define('AISEO_LOG_FILE', AISEO_LOG_DIR . '/ai-seo-engine.log');
if (!is_dir(AISEO_LOG_DIR)) { @mkdir(AISEO_LOG_DIR, 0755, true); }

/* ============================================================================
 * 4) Log çekirdeğini şimdi yükle (artık sabitler hazır)
 * ========================================================================== */
require_once AISEO_CORE_DIR . '/ai-log.php';
if (function_exists('aiseo_log')) { aiseo_log('🔥 Log sistemi başlatıldı', 'boot'); }

/* ============================================================================
 * 5) Yardımcılar
 * ========================================================================== */
if (!function_exists('aiseo_asset_exists')) {
    function aiseo_asset_exists(string $rel_path): bool {
        return file_exists(AISEO_DIR . '/' . ltrim($rel_path, '/'));
    }
}
if (!function_exists('aiseo_enqueue_asset')) {
    function aiseo_enqueue_asset(string $handle, string $rel_path, array $deps = [], string $type = 'js', bool $admin = false): void {
        $file = AISEO_DIR . '/' . ltrim($rel_path, '/');
        if (!file_exists($file)) {
            if (function_exists('aiseo_log')) aiseo_log(['handle'=>$handle,'path'=>$rel_path],'asset-missing');
            return;
        }
        $url = AISEO_URL . '/' . ltrim($rel_path, '/');
        $ver = (string) filemtime($file);

        if ($type === 'css') {
            if (($admin && is_admin()) || (!$admin && !is_admin())) {
                wp_enqueue_style($handle, $url, $deps, $ver);
            }
        } else {
            if (($admin && is_admin()) || (!$admin && !is_admin())) {
                wp_enqueue_script($handle, $url, $deps, $ver, true);
            }
        }
    }
}
if (!function_exists('aiseo_enqueue_common_js_vars')) {
    function aiseo_enqueue_common_js_vars(): void {
        $data = [
            'rest' => [
                'base'  => esc_url_raw(rest_url('ai-seo/v1/')),
                'nonce' => wp_create_nonce('wp_rest'),
            ],
            'ajax_url' => admin_url('admin-ajax.php'),
            'base_url' => AISEO_URL,
            'version'  => AISEO_VERSION,
        ];
        if (!wp_script_is('aiseo-vars', 'registered')) {
            wp_register_script('aiseo-vars', '', [], AISEO_VERSION, true);
        }
        wp_enqueue_script('aiseo-vars');
        wp_add_inline_script('aiseo-vars', 'window.AISEO_VARS = ' . wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . ';', 'before');
    }
}

/* ============================================================================
 * 6) REST Routes
 * ========================================================================== */
add_action('rest_api_init', function () {
    $ns = 'ai-seo/v1';

    register_rest_route($ns, '/health', [
        'methods'  => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'callback' => function () {
            return new WP_REST_Response([
                'ok'      => true,
                'time'    => current_time('mysql'),
                'version' => AISEO_VERSION,
            ], 200);
        },
    ]);

    register_rest_route($ns, '/serp/web', [
        'methods'  => WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'args'     => ['q' => ['required'=>true,'type'=>'string']],
        'callback' => function (WP_REST_Request $req) {
            if (!function_exists('aiseo_rest_serp_web')) {
                return new WP_REST_Response(['ok'=>false,'msg'=>'serp handler missing'], 501);
            }
            return call_user_func('aiseo_rest_serp_web', $req);
        },
    ]);
});

/* ============================================================================
 * 7) Enqueue (Admin & Front)
 * ========================================================================== */
add_action('admin_enqueue_scripts', function () {
    aiseo_enqueue_common_js_vars();
    if (aiseo_asset_exists('ui/style.css'))     aiseo_enqueue_asset('aiseo-admin',    'ui/style.css', [], 'css', true);
    if (aiseo_asset_exists('ui/admin.js'))      aiseo_enqueue_asset('aiseo-admin-js', 'ui/admin.js',  ['jquery','aiseo-vars'], 'js', true);
    elseif (aiseo_asset_exists('ui/live-score.js')) aiseo_enqueue_asset('aiseo-admin-js','ui/live-score.js',['jquery','aiseo-vars'],'js',true);
});
add_action('wp_enqueue_scripts', function () {
    aiseo_enqueue_common_js_vars();
    if (aiseo_asset_exists('ui/style.css'))     aiseo_enqueue_asset('aiseo-front',    'ui/style.css', [], 'css', false);
    if (aiseo_asset_exists('ui/live-score.js')) aiseo_enqueue_asset('aiseo-front-js', 'ui/live-score.js', ['jquery','aiseo-vars'], 'js', false);
});

/* ============================================================================
 * 8) Modül yükleme sırası
 * ========================================================================== */
add_action('plugins_loaded', function () {
    // CORE
    @require_once AISEO_CORE_DIR . '/ai-cache.php';
    @require_once AISEO_CORE_DIR . '/rate-limit.php';
    @require_once AISEO_CORE_DIR . '/ai-diagnostics.php';
    @require_once AISEO_CORE_DIR . '/ai-telemetry.php';

    // ALGORITHMS / SERP
    @require_once AISEO_ALG_DIR . '/serp/driver.php';
    @require_once AISEO_ALG_DIR . '/serp/google.php';
    @require_once AISEO_ALG_DIR . '/serp/bing.php';
    @require_once AISEO_ALG_DIR . '/serp/baidu.php';
    @require_once AISEO_ALG_DIR . '/serp/yandex.php';
    @require_once AISEO_ALG_DIR . '/serp/naver.php';
    @require_once AISEO_ALG_DIR . '/serp/universal.php';

    // SCHEMA
    @require_once AISEO_SCHEMA_DIR . '/article.php';
    @require_once AISEO_SCHEMA_DIR . '/product.php';
    @require_once AISEO_SCHEMA_DIR . '/video.php';
    @require_once AISEO_SCHEMA_DIR . '/howto.php';
    @require_once AISEO_SCHEMA_DIR . '/faq.php';
    @require_once AISEO_SCHEMA_DIR . '/organization.php';
    @require_once AISEO_SCHEMA_DIR . '/graph.php';

    // INTEGRATIONS
    @require_once AISEO_INTEGRATIONS_DIR . '/analytics-bridge.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/matomo.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/clicky.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/cloudflare-insights.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/search-console.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/bing-webmaster.php';
    @require_once AISEO_INTEGRATIONS_DIR . '/social-graph.php';

    // UI
    if (file_exists(AISEO_UI_DIR . '/panel.php'))   @require_once AISEO_UI_DIR . '/panel.php';
    if (file_exists(AISEO_UI_DIR . '/insights.php')) @require_once AISEO_UI_DIR . '/insights.php';
    if (file_exists(AISEO_UI_DIR . '/rest.php'))     @require_once AISEO_UI_DIR . '/rest.php';
}, 1);

/* ============================================================================
 * 9) Cron örneği
 * ========================================================================== */
add_filter('cron_schedules', function ($s) {
    if (!isset($s['weekly'])) $s['weekly'] = ['interval'=>7*DAY_IN_SECONDS, 'display'=>__('Once Weekly','ai-seo-engine')];
    return $s;
});
register_activation_hook(__FILE__, function () {
    if (!is_dir(AISEO_LOG_DIR)) { function_exists('wp_mkdir_p') ? wp_mkdir_p(AISEO_LOG_DIR) : @mkdir(AISEO_LOG_DIR,0755,true); }
    if (!wp_next_scheduled('aiseo_weekly_telemetry_snapshot')) {
        wp_schedule_event(time()+HOUR_IN_SECONDS, 'weekly', 'aiseo_weekly_telemetry_snapshot');
    }
});
register_deactivation_hook(__FILE__, function () {
    $ts = wp_next_scheduled('aiseo_weekly_telemetry_snapshot');
    if ($ts) wp_unschedule_event($ts, 'weekly', 'aiseo_weekly_telemetry_snapshot');
});

/* ============================================================================
 * 10) Plugin action link — Ayarlar
 * ========================================================================== */
/* ============================================================================
 * 9.5) AI Meta Hub Entegrasyonu — save_post senkron + SERP hybrid helper
 * ========================================================================== */

/**
 * save_post sonrası mevcut SEO meta alanlarını AI Meta Hub ile senkronla.
 * - seo_title
 * - seo_desc
 * - focus_key
 * - tone
 * - reading_time
 *
 * Hub yoksa (tce_ai_meta_hub_save tanımlı değilse) sessizce hiçbir şey yapmaz.
 */
add_action('save_post', function ($post_id, $post, $update) {
    if (wp_is_post_revision($post_id)) {
        return;
    }

    if (!is_object($post) || $post->post_type !== 'post') {
        return;
    }

    if (!function_exists('tce_ai_meta_hub_save')) {
        // AI Meta Hub henüz yüklenmemişse sessizce geç.
        return;
    }

    $hub = [];

    $v = get_post_meta($post_id, 'seo_title', true);
    if ($v !== '' && $v !== null) {
        $hub['seo_title'] = $v;
    }

    $v = get_post_meta($post_id, 'seo_desc', true);
    if ($v !== '' && $v !== null) {
        $hub['seo_desc'] = $v;
    }

    $v = get_post_meta($post_id, 'focus_key', true);
    if ($v !== '' && $v !== null) {
        $hub['focus_key'] = $v;
    }

    $v = get_post_meta($post_id, 'tone', true);
    if ($v !== '' && $v !== null) {
        $hub['tone'] = $v;
    }

    $v = get_post_meta($post_id, 'reading_time', true);
    if ($v !== '' && $v !== null) {
        $hub['reading_time'] = (int) $v;
    }

    if (!empty($hub)) {
        tce_ai_meta_hub_save((int) $post_id, $hub);
    }
}, 20, 3);

/**
 * SERP algoritmalarının kullanabileceği Hybrid Mode helper'ı.
 *
 * - Hub içindeki seo_title / seo_desc boşsa,
 *   SERP snippet verilerine göre doldurur.
 * - Hub doluysa değerleri bozmadan bırakır.
 *
 * $serp_meta örnek:
 * [
 *   'title'       => 'SERP başlığı',
 *   'description' => 'SERP açıklaması',
 * ]
 */
if (!function_exists('ai_seo_hybrid_fill')) {
    function ai_seo_hybrid_fill(int $post_id, array $serp_meta): void {
        if (!function_exists('tce_ai_meta_hub_get') || !function_exists('tce_ai_meta_hub_save')) {
            // Hub yoksa sessizce çık.
            return;
        }

        $hub   = tce_ai_meta_hub_get($post_id);
        $delta = [];

        if (empty($hub['seo_title']) && !empty($serp_meta['title'])) {
            $delta['seo_title'] = $serp_meta['title'];
        }

        if (empty($hub['seo_desc']) && !empty($serp_meta['description'])) {
            $delta['seo_desc'] = $serp_meta['description'];
        }

        if (!empty($delta)) {
            tce_ai_meta_hub_save($post_id, $delta);
        }
    }
}


/* ============================================================================
 * 11) AJAX — Log Tail & Clear (nonce: hem 'nonce' hem '_ajax_nonce' kabul)
 * ========================================================================== */
function aiseo_check_nonce_dual(): bool {
    $ok = false;
    if (isset($_POST['nonce']))      $ok = check_ajax_referer('aiseo_log', 'nonce', false);
    if (!$ok && isset($_POST['_ajax_nonce'])) $ok = check_ajax_referer('aiseo_log', '_ajax_nonce', false);
    return (bool)$ok;
}

add_action('wp_ajax_aiseo_log_tail', function () {
    if (!aiseo_check_nonce_dual()) {
        wp_send_json_error(['ok'=>false,'msg'=>'nonce-fail'], 400);
    }
    $lines = isset($_POST['lines']) ? max(10, min(1000, intval($_POST['lines']))) : 200;
    $file  = AISEO_LOG_FILE;

    if (!file_exists($file)) {
        wp_send_json_success([]); // boş ama 200
    } else {
        $raw  = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $data = array_slice($raw, -$lines);
        wp_send_json_success($data);
    }
});

add_action('wp_ajax_aiseo_log_clear', function () {
    if (!aiseo_check_nonce_dual()) {
        wp_send_json_error(['ok'=>false,'msg'=>'nonce-fail'], 400);
    }
    $file = AISEO_LOG_FILE;
    if (file_exists($file)) @file_put_contents($file, '');
    wp_send_json_success(['cleared'=>true]);
});
