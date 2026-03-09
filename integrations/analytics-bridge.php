<?php
/**
 * Analytics Bridge — GA4 / Matomo / Clicky
 * Bu dosya ai-telemetry.php tarafından opsiyonel olarak çağrılır.
 * Ayarlar (örnek):
 *  - ai_ga4_property_id, ai_ga4_api_secret, ai_ga4_measurement_id
 *  - ai_matomo_url, ai_matomo_token
 *  - ai_clicky_site_id, ai_clicky_site_key
 */

if (!defined('ABSPATH')) { exit; }

if (!function_exists('ai_telemetry_ga4_query')) {
    function ai_telemetry_ga4_query(array $args): array {
        // Burada gerçek GA4 Data API entegrasyonu yerine güvenli boş dönüş yapıyoruz.
        // İleride service account + Data API ile doldurulabilir.
        ai_seo_log('ga4_not_configured', ['args'=>$args], 'info');
        return [];
    }
}

if (!function_exists('ai_telemetry_matomo_query')) {
    function ai_telemetry_matomo_query(array $args): array {
        $url = get_option('ai_matomo_url');
        $token = get_option('ai_matomo_token');
        if (!$url || !$token) return [];
        // Basit örnek endpoint (page URLs) — istek ağır olabileceği için minimum tutuldu
        $api = add_query_arg([
            'module'=>'API','method'=>'Actions.getPageUrls','idSite'=>1,'period'=>'day','date'=>'today',
            'format'=>'JSON','token_auth'=>$token,'filter_limit'=>100
        ], rtrim($url,'/').'/');
        $r = wp_remote_get($api, ['timeout'=>8]);
        if (is_wp_error($r)) return [];
        $j = json_decode(wp_remote_retrieve_body($r), true);
        $out = [];
        foreach ((array)$j as $row) {
            $out[] = [
                'page_path' => (string)($row['label'] ?? '/'),
                'views'     => (float)($row['nb_hits'] ?? 0),
                'users'     => (float)($row['nb_visits'] ?? 0),
                'avg_time'  => isset($row['avg_time_on_page']) ? (float)$row['avg_time_on_page'] : null,
                'bounce'    => null,
                'entrances' => (float)($row['entry_nb_visits'] ?? 0),
                'exits'     => (float)($row['exit_nb_visits'] ?? 0),
            ];
        }
        return $out;
    }
}

if (!function_exists('ai_telemetry_clicky_query')) {
    function ai_telemetry_clicky_query(array $args): array {
        $site = get_option('ai_clicky_site_id');
        $key  = get_option('ai_clicky_site_key');
        if (!$site || !$key) return [];
        $api = add_query_arg([
            'site_id'=>$site,'sitekey'=>$key,'type'=>'pages','date'=>'today','output'=>'json'
        ], 'https://api.clicky.com/api/stats/4');
        $r = wp_remote_get($api, ['timeout'=>8]);
        if (is_wp_error($r)) return [];
        $j = json_decode(wp_remote_retrieve_body($r), true);
        $out = [];
        foreach ((array)($j[0]['dates'][0]['items'] ?? []) as $row) {
            $out[] = [
                'page_path' => (string)($row['url'] ?? '/'),
                'views'     => (float)($row['value'] ?? 0),
                'users'     => null,
            ];
        }
        return $out;
    }
}
