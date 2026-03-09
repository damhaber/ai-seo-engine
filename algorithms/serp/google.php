<?php
/**
 * AI SEO Engine — Google SERP Sürücüsü
 *
 * Amaç:
 *  - API anahtarı varsa Google Custom Search / mevcut köprünüzü kullan
 *  - Anahtar yoksa ZARİF BOŞ dönüş (fatal yok)
 *  - Sonuç formatı: title, url, snippet, rank, source='google'
 *
 * Not:
 *  - Burada örnek olarak wp_remote_get + JSON parse gösterildi.

 */

if (!defined('ABSPATH')) { exit; }

$provider = 'google';
$key_name = $provider . '_api_key';
$api_key  = function_exists('aiseo_safe_get_option') ? aiseo_safe_get_option($key_name) : '';

if (empty($api_key)) {
    if (function_exists('ai_seo_log')) {
        ai_seo_log('missing_api_key', ['provider' => $provider]);
    }
    return [
        'ok'       => false,
        'error'    => 'missing_api_key',
        'provider' => $provider,
        'results'  => [],
    ];
}

/**
 * Panel opsiyonlarından API anahtarlarını çek
 */
if (!function_exists('aiseo_google_keys')) {
    function aiseo_google_keys() {
        if (!defined('AISEO_OPT_API_KEYS')) return array('key'=>'', 'cx'=>'');
        $opt = get_option(AISEO_OPT_API_KEYS, array());
        return array(
            'key' => (string)($opt['google_key'] ?? $opt['google'] ?? ''),
            'cx'  => (string)($opt['google_cx']  ?? ''),
        );
    }
}

/**
 * API yoksa boş dönüş (log’a bilgi yaz)
 */
if (!function_exists('aiseo_google_keys_ready')) {
    function aiseo_google_keys_ready($keys) {
        if (empty($keys['key']) || empty($keys['cx'])) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('info', 'google_api_missing', array('have_key'=>!empty($keys['key']), 'have_cx'=>!empty($keys['cx'])));
            }
            return false;
        }
        return true;
    }
}

/**
 * Google’dan gelen JSON’u normalize et
 */
if (!function_exists('aiseo_google_normalize')) {
    function aiseo_google_normalize($json) {
        $out = array();
        if (!is_array($json)) return $out;
        $items = $json['items'] ?? array();
        if (!is_array($items)) return $out;

        $rank = 1;
        foreach ($items as $it) {
            $title = trim((string)($it['title'] ?? ''));
            $link  = trim((string)($it['link']  ?? ''));
            $snip  = trim((string)($it['snippet'] ?? ''));
            if ($title === '' || $link === '') continue;
            $out[] = array(
                'title'   => $title,
                'url'     => esc_url_raw($link),
                'snippet' => $snip,
                'rank'    => $rank++,
                'source'  => 'google',
            );
        }
        return $out;
    }
}

/**
 * Ana fonksiyon (driver çağırır)
 * @param string $q
 * @param array  $opts  ['hl','gl','mkt','locale','site']
 * @return array
 */
if (!function_exists('aiseo_serp_google_web')) {
    function aiseo_serp_google_web($q, $opts = array()) {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        $keys = aiseo_google_keys();
        if (!aiseo_google_keys_ready($keys)) {
            return array(); // anahtarsız ortamda boş dön
        }

        // URL inşası (Custom Search JSON API)
        // https://www.googleapis.com/customsearch/v1?key=KEY&cx=CX&q=QUERY&hl=tr&gl=TR
        $hl = isset($opts['hl']) ? urlencode($opts['hl']) : 'en';
        $gl = isset($opts['gl']) ? urlencode($opts['gl']) : 'US';
        $url = add_query_arg(array(
            'key' => $keys['key'],
            'cx'  => $keys['cx'],
            'q'   => rawurlencode($q),
            'hl'  => $hl,
            'gl'  => $gl,
            'num' => 10,
        ), 'https://www.googleapis.com/customsearch/v1');

        $args = array(
            'timeout'   => 12,
            'sslverify' => true,
            'headers'   => array(
                'Accept' => 'application/json',
            ),
        );

        try {
            $res = wp_remote_get($url, $args);
            if (is_wp_error($res)) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error', 'google_request_error', array('msg'=>$res->get_error_message()));
                }
                return array();
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !is_string($body) || $body === '') {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('warning', 'google_bad_status', array('code'=>$code));
                }
                return array();
            }
            $json = json_decode($body, true);
            if (!is_array($json)) return array();
            return aiseo_google_normalize($json);

        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error', 'google_throwable', array('msg'=>$e->getMessage()));
            }
            return array();
        }
    }
}
