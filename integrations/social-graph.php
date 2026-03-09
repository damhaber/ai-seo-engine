<?php
/**
 * Social Graph Preview: OpenGraph / TwitterCard yardımcıları
 * Not: Tema çıktısını zorlamaz; sadece öngörü/öneri için döner.
 */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('ai_social_preview_for_post')) {
    function ai_social_preview_for_post(int $post_id): array {
        $title = get_the_title($post_id);
        $desc  = get_post_meta($post_id, '_yoast_wpseo_metadesc', true) ?: get_post_meta($post_id, '_aioseo_description', true);
        $img   = get_the_post_thumbnail_url($post_id, 'full') ?: '';
        return [
            'og:title' => $title,
            'og:description' => $desc,
            'og:image' => $img,
            'twitter:card' => 'summary_large_image',
            'twitter:title' => $title,
            'twitter:description' => $desc,
            'twitter:image' => $img,
        ];
    }
}
