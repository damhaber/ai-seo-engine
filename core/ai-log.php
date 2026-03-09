<?php
/**
 * AI SEO Engine — Log Core (Masal Panel mimarisi için)
 * Tüm loglar: masal-panel/modules/ai-seo-engine/logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/* ------------------------------------------------------------
 * Log dizinini tanımla (modül içi)
 * ------------------------------------------------------------ */
if (!defined('AI_SEO_LOG_DIR')) {
    define('AI_SEO_LOG_DIR', wp_normalize_path(__DIR__ . '/../logs'));
}
if (!is_dir(AI_SEO_LOG_DIR)) {
    @mkdir(AI_SEO_LOG_DIR, 0755, true);
}

/* ------------------------------------------------------------
 * Log dosya yolu
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_log_path')) {
    function ai_seo_log_path(): string {
        return AI_SEO_LOG_DIR . '/ai-seo-engine.log';
    }
}

/* ------------------------------------------------------------
 * Log yazıcı
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_log_write')) {
    function ai_seo_log_write(string $message, string $context = 'core'): void {
        $file = ai_seo_log_path();
        $time = date('Y-m-d H:i:s');
        $line = "[$time][$context] $message\n";
        @file_put_contents($file, $line, FILE_APPEND);
    }
}

/* ------------------------------------------------------------
 * Uyumlu yardımcılar
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_log')) {
    function ai_seo_log($message, $context = 'log'): void {
        if (is_array($message) || is_object($message)) {
            $message = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        ai_seo_log_write((string)$message, (string)$context);
    }
}

if (!function_exists('aiseo_log')) {
    function aiseo_log($message, $context = 'log'): void {
        ai_seo_log($message, $context);
    }
}

if (!function_exists('log_ai')) {
    function log_ai($message, $context = 'core'): void {
        ai_seo_log($message, $context);
    }
}
