<?php
/**
 * Cloudflare Insights — Telemetry için opsiyonel kaynak
 * Ayar: ai_cf_zone_id, ai_cf_api_token
 */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('ai_telemetry_cf_query')) {
    function ai_telemetry_cf_query(array $args): array {
        $zone = get_option('ai_cf_zone_id');
        $tok  = get_option('ai_cf_api_token');
        if (!$zone || !$tok) return [];
        // Örnek: Zarif boş; gerçek GraphQL sorgusu ileride eklenebilir.
        ai_seo_log('cf_insights_not_implemented', [], 'info');
        return [];
    }
}
