<?php
/** Bing Webmaster — örnek şablon (opsiyonel) */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('ai_bing_webmaster_sample')) {
    function ai_bing_webmaster_sample(array $args = []): array {
        ai_seo_log('bing_webmaster_placeholder', ['args'=>$args], 'info');
        return [];
    }
}
