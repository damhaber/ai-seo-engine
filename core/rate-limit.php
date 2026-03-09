<?php
/**
 * AI SEO Engine — Rate Limiter (Gerçek Sürüm)
 * ---------------------------------------------------------
 * Fonksiyonlar:
 *  - ai_seo_rate_allow($key, $limit, $ttl)
 *  - ai_seo_rate_touch($key)
 *
 * Amaç:
 *  - API / SERP / Cron / LLM çağrılarını aşırı istekten korumak
 *  - Site bazlı cache (transient veya options fallback)
 */

if (!defined('ABSPATH')) { exit('⛔'); }

/**
 * Benzersiz transient anahtarı oluşturur.
 */
if (!function_exists('ai_seo_rate_key')) {
    function ai_seo_rate_key(string $key): string {
        $site = preg_replace('/[^a-z0-9]/i', '', site_url());
        return 'ai_seo_rate_' . md5($site . '_' . $key);
    }
}

/**
 * Ana fonksiyon — belirli süre içinde izin verilip verilmeyeceğini döndürür.
 *
 * @param string $key    Benzersiz anahtar (örn: 'serp_google')
 * @param int    $limit  Kaç isteğe izin verileceği
 * @param int    $ttl    Saniye cinsinden süre (örn. 60 = dakikada)
 * @return bool  true = izin ver, false = limit doldu
 */
if (!function_exists('ai_seo_rate_allow')) {
    function ai_seo_rate_allow(string $key, int $limit = 5, int $ttl = 60): bool {
        $transient_key = ai_seo_rate_key($key);
        $data = get_transient($transient_key);

        // Eğer cache boşsa sıfırdan başla
        if (!is_array($data) || !isset($data['count'], $data['start'])) {
            $data = ['count' => 0, 'start' => time()];
        }

        $elapsed = time() - (int)$data['start'];

        // Süre dolmuşsa sıfırla
        if ($elapsed > $ttl) {
            $data = ['count' => 0, 'start' => time()];
        }

        // Limit kontrolü
        if ($data['count'] >= $limit) {
            return false;
        }

        // Sayaç artır ve sakla
        $data['count']++;
        set_transient($transient_key, $data, $ttl);
        return true;
    }
}

/**
 * Sayaç resetleme / manuel dokunma
 */
if (!function_exists('ai_seo_rate_touch')) {
    function ai_seo_rate_touch(string $key): void {
        $transient_key = ai_seo_rate_key($key);
        delete_transient($transient_key);
    }
}

/**
 * Geriye dönük uyumluluk: Eğer transient devre dışıysa options fallback
 */
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0) {
        return update_option($key, $value, false);
    }
}
if (!function_exists('get_transient')) {
    function get_transient($key) {
        return get_option($key, false);
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key) {
        return delete_option($key);
    }
}
