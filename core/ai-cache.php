<?php
/**
 * AI SEO Engine — AI Cache Core
 * Tüm AI sonuçlarını güvenli biçimde önbelleğe alır.
 * Sabitler otomatik çözülür (AI_SEO_DIR olmadan da çalışır).
 */

if (!defined('ABSPATH')) { exit; }

/* ------------------------------------------------------------
 * Otomatik yol tespiti (AI_SEO_DIR tanımlı değilse)
 * ------------------------------------------------------------ */
if (!defined('AI_SEO_DIR')) {
    define('AI_SEO_DIR', wp_normalize_path(dirname(__DIR__)));
}
if (!defined('AI_SEO_LOG_DIR')) {
    define('AI_SEO_LOG_DIR', AI_SEO_DIR . '/logs');
}
if (!defined('AI_SEO_CACHE_DIR')) {
    define('AI_SEO_CACHE_DIR', AI_SEO_DIR . '/cache');
}

/* ------------------------------------------------------------
 * Dizinleri garanti et
 * ------------------------------------------------------------ */
foreach ([AI_SEO_LOG_DIR, AI_SEO_CACHE_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

/* ------------------------------------------------------------
 * Temel Cache Yardımcıları
 * ------------------------------------------------------------ */
if (!function_exists('aiseo_cache_path')) {
    function aiseo_cache_path(string $key): string {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key);
        return AI_SEO_CACHE_DIR . '/' . $safe . '.json';
    }
}

if (!function_exists('aiseo_cache_get')) {
    function aiseo_cache_get(string $key, int $max_age = 3600) {
        $file = aiseo_cache_path($key);
        if (!file_exists($file)) return null;

        $age = time() - filemtime($file);
        if ($age > $max_age) return null;

        $data = @file_get_contents($file);
        return $data ? json_decode($data, true) : null;
    }
}

if (!function_exists('aiseo_cache_set')) {
    function aiseo_cache_set(string $key, $data): bool {
        $file = aiseo_cache_path($key);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        return (bool) @file_put_contents($file, $json);
    }
}

if (!function_exists('aiseo_cache_clear')) {
    function aiseo_cache_clear(string $pattern = '*.json'): int {
        $deleted = 0;
        foreach (glob(AI_SEO_CACHE_DIR . '/' . $pattern) as $f) {
            if (@unlink($f)) $deleted++;
        }
        return $deleted;
    }
}

/* ------------------------------------------------------------
 * Log yazıcı (isteğe bağlı)
 * ------------------------------------------------------------ */
if (!function_exists('aiseo_log')) {
    function aiseo_log($msg, $context = 'cache'): void {
        $line = '[' . date('Y-m-d H:i:s') . "][$context] $msg\n";
        @file_put_contents(AI_SEO_LOG_DIR . '/ai-seo-engine.log', $line, FILE_APPEND);
    }
}
/* ------------------------------------------------------------
 * AI SEO Cache - Remember (Gelişmiş, array key destekli)
 * ------------------------------------------------------------
 * Veriyi önce cache'den okur, yoksa callback çalıştırır ve sonucu yazar.
 * - $key: string|array  (önbellek anahtarı veya dizi)
 * - $ttl: int           (saniye)
 * - $callback: callable (veri üreten fonksiyon)
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_cache_remember')) {
    function ai_seo_cache_remember($key, int $ttl, callable $callback) {
        try {
            // --- Key normalizasyonu (array destekli) ---
            if (is_array($key)) {
                // Dizi anahtarı: JSON encode + md5 → benzersiz kısa string
                $key = md5(json_encode($key));
            } elseif (!is_string($key)) {
                // Tür uyuşmazlığı olursa güvenli fallback
                $key = 'unknown_' . substr(md5(serialize($key)), 0, 8);
            }

            // --- Cache kontrolü ---
            $cached = aiseo_cache_get($key, $ttl);
            if ($cached !== null) {
                return $cached;
            }

            // --- Callback çalıştır ---
            $data = call_user_func($callback);

            // --- Kaydet ---
            aiseo_cache_set($key, $data);

            return $data;
        } catch (Throwable $e) {
            if (function_exists('aiseo_log')) {
                aiseo_log('Cache remember error: ' . $e->getMessage(), 'cache');
            }
            return null;
        }
    }
}