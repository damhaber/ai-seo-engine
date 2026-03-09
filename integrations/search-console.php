<?php
/** Google Search Console — örnek şablon (opsiyonel) */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('ai_gsc_query_sample')) {
    function ai_gsc_query_sample(array $args = []): array {
        ai_seo_log('gsc_placeholder', ['args'=>$args], 'info');
        return [];
    }
}
