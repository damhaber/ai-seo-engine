<?php
/**
 * AI SEO Engine — Baidu SERP Sürücüsü
 * Çin pazarı için MatrixNet / OpenAPI veya yerel köprü üstünden çalışır.
 * Anahtar yoksa zarif boş dönüş (fatal yok).
 *
 * @return array<int, array{title:string,url:string,snippet:string,rank:int,source:string}>
 */

if (!defined('ABSPATH')) { exit; }

$provider = 'baidu';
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
 * API anahtarlarını çek (panel veya option’dan)
 */
if (!function_exists('aiseo_baidu_keys')) {
    function aiseo_baidu_keys(): array {
        if (!defined('AISEO_OPT_API_KEYS')) return array('key'=>'', 'token'=>'');
        $opt = get_option(AISEO_OPT_API_KEYS, array());
        return array(
            'key'   => (string)($opt['baidu_key'] ?? $opt['baidu'] ?? ''),
            'token' => (string)($opt['baidu_token'] ?? ''),
        );
    }
}

/**
 * Anahtar kontrolü
 */
if (!function_exists('aiseo_baidu_ready')) {
    function aiseo_baidu_ready(array $k): bool {
        if (empty($k['key']) && empty($k['token'])) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('info', 'baidu_api_missing', array('have_key'=>false));
            }
            return false;
        }
        return true;
    }
}

/**
 * Yanıt normalizasyonu
 */
if (!function_exists('aiseo_baidu_normalize')) {
    function aiseo_baidu_normalize(array $json): array {
        $out = array();
        // Baidu API tipik olarak: {"results":[{"title":"","url":"","desc":""},...]}
        $items = $json['results'] ?? $json['data'] ?? array();
        if (!is_array($items)) return $out;

        $rank = 1;
        foreach ($items as $it) {
            $title = trim(wp_strip_all_tags((string)($it['title'] ?? '')));
            $url   = trim((string)($it['url'] ?? $it['link'] ?? ''));
            $snip  = trim(wp_strip_all_tags((string)($it['desc'] ?? $it['snippet'] ?? '')));
            if ($title === '' || $url === '') continue;

            $out[] = array(
                'title'   => $title,
                'url'     => esc_url_raw($url),
                'snippet' => $snip,
                'rank'    => $rank++,
                'source'  => 'baidu',
            );
        }

        return $out;
    }
}

/**
 * Ana fonksiyon (driver çağırır)
 */
if (!function_exists('aiseo_serp_baidu_web')) {
    function aiseo_serp_baidu_web($q, $opts=array()): array {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        $keys = aiseo_baidu_keys();
        if (!aiseo_baidu_ready($keys)) {
            return array(); // Anahtar yoksa zarif boş
        }

        // Locale & mkt bilgisi
        $mkt = $opts['mkt'] ?? 'zh-CN';
        $lang = $opts['hl'] ?? 'zh';
        $gl   = $opts['gl'] ?? 'CN';

        // Baidu OpenAPI (örnek endpoint)
      
        $endpoint = 'https://api.baidu.com/search/open_api/json';
        $url = add_query_arg(array(
            'q'      => $q,
            'key'    => $keys['key'],
            'token'  => $keys['token'],
            'locale' => $lang,
            'mkt'    => $mkt,
            'count'  => 10,
        ), $endpoint);

        $args = array(
            'timeout'   => 12,
            'sslverify' => true,
            'headers'   => array('Accept'=>'application/json'),
        );

        try {
            $res  = wp_remote_get($url, $args);
            if (is_wp_error($res)) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error','baidu_request_error', array('msg'=>$res->get_error_message()));
                }
                return array();
            }

            $code = (int) wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !is_string($body) || $body === '') {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('warning','baidu_bad_status', array('code'=>$code));
                }
                return array();
            }

            $json = json_decode($body, true);
            if (!is_array($json)) return array();

            return aiseo_baidu_normalize($json);

        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error','baidu_throwable', array('msg'=>$e->getMessage()));
            }
            return array();
        }
    }
}
