<?php
/**
 * AI SEO Engine — SERP Driver (merkezi yönlendirici)
 *
 * Sağlayıcılar:
 *   - aiseo_serp_google_web($q, $opts)
 *   - aiseo_serp_bing_web($q, $opts)
 *   - aiseo_serp_baidu_web($q, $opts)
 *   - aiseo_serp_yandex_web($q, $opts)
 *   - aiseo_serp_naver_web($q, $opts)
 *   - aiseo_serp_universal($q, $opts)   // anahtarsız fallback (site içi arama)
 *
 * Bu dosya:
 *   - Locale/market parametrelerini normalleştirir (hl/gl/mkt)
 *   - Panelden gelen API anahtarlarına göre sağlayıcı sırası oluşturur
 *   - Hız limiti ve cache katmanlarını uygular (varsa core/* fonksiyonları)
 *   - Sağlayıcı hatalarını yalıtır, log’a (JSONL) not düşer (varsa aiseo_log_jsonl)
 *   - Tüm sonuçları tek formatta birleştirir ve döndürür
 */

if (!defined('ABSPATH')) { exit; }

/** ============================================================================
 * Yardımcılar
 * ========================================================================== */

/**
 * Locale → lang, region, hl, gl, mkt
 * tr_TR  → lang=tr, region=TR, hl=tr, gl=TR, mkt=tr-TR
 */
if (!function_exists('aiseo_serp_market_hint')) {
    function aiseo_serp_market_hint() {
        $loc = get_locale();
        $p   = explode('_', $loc);
        $lang   = strtolower($p[0] ?? 'en');
        $region = strtoupper($p[1] ?? 'US');
        return array(
            'lang'   => $lang,
            'region' => $region,
            'hl'     => $lang,
            'gl'     => $region,
            'mkt'    => $lang . '-' . $region,
            'locale' => $loc,
        );
    }
}

/**
 * Panelde tutulan API anahtarlarını al (yoksa boş döner)
 */
if (!function_exists('aiseo_provider_keys')) {
    function aiseo_provider_keys() {
        if (defined('AISEO_OPT_API_KEYS')) {
            $opt = get_option(AISEO_OPT_API_KEYS, array());
        } else {
            $opt = array();
        }
        return array(
            'google' => (string)($opt['google'] ?? ''),
            'bing'   => (string)($opt['bing'] ?? ''),
            'baidu'  => (string)($opt['baidu'] ?? ''),
            'yandex' => (string)($opt['yandex'] ?? ''),
            'naver'  => (string)($opt['naver'] ?? ''),
        );
    }
}

/**
 * Sağlayıcı çağrı sırası:
 *  - Anahtarı olanlar önce (google → bing → baidu → yandex → naver)
 *  - Anahtarı olmayanlar sonra (aynı sırayla)
 */
if (!function_exists('aiseo_provider_order')) {
    function aiseo_provider_order() {
        $keys  = aiseo_provider_keys();
        $order = array();
        foreach (array('google','bing','baidu','yandex','naver') as $p) {
            if (!empty($keys[$p])) { $order[] = $p; }
        }
        foreach (array('google','bing','baidu','yandex','naver') as $p) {
            if (empty($keys[$p])) { $order[] = $p; }
        }
        return $order;
    }
}

/**
 * Sonuç normalizasyonu
 * Her öğe: title, url, snippet?, rank?, source?
 */
if (!function_exists('aiseo_serp_normalize_item')) {
    function aiseo_serp_normalize_item($r, $source) {
        if (!is_array($r)) { return null; }
        $title = trim((string)($r['title'] ?? ''));
        $url   = trim((string)($r['url']   ?? $r['link'] ?? ''));
        if ($title === '' || $url === '') { return null; }
        $item = array(
            'title'   => $title,
            'url'     => esc_url_raw($url),
            'snippet' => (string)($r['snippet'] ?? $r['description'] ?? ''),
            'rank'    => (int)($r['rank'] ?? 0),
            'source'  => $source,
        );
        return $item;
    }
}

/**
 * Aynı URL’leri ayıkla (host+path bazlı basit normalizasyon)
 */
if (!function_exists('aiseo_serp_dedupe')) {
    function aiseo_serp_dedupe($items) {
        $seen = array();
        $out  = array();
        foreach ($items as $it) {
            $u = isset($it['url']) ? (string)$it['url'] : '';
            if ($u === '') { continue; }
            $k = strtolower(preg_replace('~^https?://~i', '', $u)); // scheme kırp
            $k = rtrim($k, '/');
            if (isset($seen[$k])) { continue; }
            $seen[$k] = true;
            $out[] = $it;
        }
        return $out;
    }
}

/**
 * Sonuçları birleştir ve sırala:
 *  - rank>0 olanlar öne, sonra kalanlar
 *  - rank eşitse kaynak adına göre stabil bir sıra
 */
if (!function_exists('aiseo_serp_merge')) {
    function aiseo_serp_merge($lists) {
        $merged = array();
        foreach ($lists as $source => $items) {
            if (!is_array($items)) { continue; }
            foreach ($items as $it) {
                $n = aiseo_serp_normalize_item($it, (string)$source);
                if ($n) { $merged[] = $n; }
            }
        }
        // dedupe
        $merged = aiseo_serp_dedupe($merged);

        usort($merged, function($a, $b) {
            $ra = (int)($a['rank'] ?? 0);
            $rb = (int)($b['rank'] ?? 0);
            if ($ra === 0 && $rb === 0) {
                return strcmp((string)($a['source'] ?? ''), (string)($b['source'] ?? ''));
            }
            if ($ra === 0) return 1;
            if ($rb === 0) return -1;
            return $ra <=> $rb;
        });

        return $merged;
    }
}

/** ============================================================================
 * Cache / Rate-limit sarmalayıcıları (opsiyonel — yoksa no-op)
 * ========================================================================== */

if (!function_exists('aiseo_cache_try_get')) {
    function aiseo_cache_try_get($ns, $key) {
        return function_exists('aiseo_cache_get') ? aiseo_cache_get($ns, $key) : false;
    }
}
if (!function_exists('aiseo_cache_try_set')) {
    function aiseo_cache_try_set($ns, $key, $val, $ttl) {
        return function_exists('aiseo_cache_set') ? aiseo_cache_set($ns, $key, $val, $ttl) : false;
    }
}
if (!function_exists('aiseo_cache_ttls_safe')) {
    function aiseo_cache_ttls_safe() {
        if (function_exists('aiseo_cache_ttls')) { return aiseo_cache_ttls(); }
        return array('serp'=>300,'telemetry'=>600,'graph'=>600);
    }
}
if (!function_exists('aiseo_rl_try')) {
    function aiseo_rl_try($scope, $key, $window = 60) {
        // scope: site|prov|ep
        if ($scope === 'site' && function_exists('aiseo_rl_site')) {
            $r = aiseo_rl_site($key, $window); return is_wp_error($r) ? $r : true;
        }
        if ($scope === 'prov' && function_exists('aiseo_rl_prov')) {
            $r = aiseo_rl_prov($key, $window); return is_wp_error($r) ? $r : true;
        }
        if ($scope === 'ep' && function_exists('aiseo_rl_ep')) {
            $r = aiseo_rl_ep($key, $window); return is_wp_error($r) ? $r : true;
        }
        return true; // rate-limit katmanı yoksa geç
    }
}

/** ============================================================================
 * Ana giriş noktası
 * ========================================================================== */

/**
 * aiseo_serp_driver_web
 *
 * @param string $q    Sorgu
 * @param array  $opts ['locale','site'] gibi ipuçları
 * @return array       Normalleştirilmiş birleşik sonuç listesi
 */
if (!function_exists('aiseo_serp_driver_web')) {
    function aiseo_serp_driver_web($q, $opts = array()) {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') { return array(); }

        // Hız limiti: site + endpoint (varsa)
        $r1 = aiseo_rl_try('site', 'serp_web');
        if (is_wp_error($r1)) { return array(); }
        $r2 = aiseo_rl_try('ep', 'serp_web');
        if (is_wp_error($r2)) { return array(); }

        // Cache anahtarı
        $hint = aiseo_serp_market_hint();
        $ckey_q = strtolower($q) . '|' . ($opts['locale'] ?? $hint['locale']) . '|' . $hint['mkt'];
        $ckey   = 'serp:driver:web:' . md5($ckey_q);
        $ttls   = aiseo_cache_ttls_safe();
        $ttl    = (int)($ttls['serp'] ?? 300);

        // Cache get
        $cached = aiseo_cache_try_get('serp', $ckey);
        if ($cached !== false) {
            return is_array($cached) ? $cached : array();
        }

        $lists  = array();
        $order  = aiseo_provider_order();
        $site   = isset($opts['site']) && is_string($opts['site']) ? $opts['site'] : home_url('/');

        // Sağlayıcı çağrıları
        foreach ($order as $prov) {
            $fn = 'aiseo_serp_' . $prov . '_web';
            if (!function_exists($fn)) {
                // Sağlayıcı dosyası yüklü değilse atla
                continue;
            }

            // Sağlayıcı bazlı hız limiti (varsa)
            $rlp = aiseo_rl_try('prov', $prov);
            if (is_wp_error($rlp)) { continue; }

            try {
                $res = call_user_func($fn, $q, array(
                    'lang'   => $hint['lang'],
                    'region' => $hint['region'],
                    'hl'     => $hint['hl'],
                    'gl'     => $hint['gl'],
                    'mkt'    => $hint['mkt'],
                    'locale' => $hint['locale'],
                    'site'   => $site,
                ));
                if (is_array($res) && !empty($res)) {
                    $lists[$prov] = $res;
                }
            } catch (Throwable $e) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error', 'serp_provider_error', array(
                        'provider' => $prov,
                        'msg'      => $e->getMessage(),
                    ));
                }
                // Diğer sağlayıcılarla devam
            }
        }

        // Universal fallback (hiç sonuç yoksa ve fonksiyon varsa)
        if (empty($lists) && function_exists('aiseo_serp_universal')) {
            try {
                $u = aiseo_serp_universal($q, array('site' => $site));
                if (is_array($u) && !empty($u)) {
                    $lists['universal'] = $u;
                }
            } catch (Throwable $e) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error', 'serp_universal_error', array('msg' => $e->getMessage()));
                }
            }
        }

        $merged = aiseo_serp_merge($lists);

        // Cache set
        aiseo_cache_try_set('serp', $ckey, $merged, $ttl);

        return $merged;
    }
}
