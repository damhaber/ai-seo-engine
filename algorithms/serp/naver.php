<?php
/**
 * AI SEO Engine — Naver SERP Sürücüsü
 * Naver Search API (developers.naver.com) — X-Naver-Client-Id/Secret gerekir.
 * Anahtar yoksa zarif boş dönüş.
 */

if (!defined('ABSPATH')) { exit; }

$provider = 'naver';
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


if (!function_exists('aiseo_naver_keys')) {
    function aiseo_naver_keys(): array {
        if (!defined('AISEO_OPT_API_KEYS')) return array('id'=>'','secret'=>'');
        $opt = get_option(AISEO_OPT_API_KEYS, array());
        return array(
            'id'     => (string)($opt['naver_id'] ?? ''),
            'secret' => (string)($opt['naver_secret'] ?? ''),
        );
    }
}

if (!function_exists('aiseo_naver_ready')) {
    function aiseo_naver_ready(array $k): bool {
        if (empty($k['id']) || empty($k['secret'])) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('info','naver_api_missing', array('have_id'=>!empty($k['id']), 'have_secret'=>!empty($k['secret'])));
            }
            return false;
        }
        return true;
    }
}

if (!function_exists('aiseo_naver_normalize')) {
    function aiseo_naver_normalize(array $json): array {
        $out = array();
        $items = $json['items'] ?? array();
        if (!is_array($items)) return $out;
        $rank = 1;
        foreach ($items as $it) {
            $t = trim(wp_strip_all_tags((string)($it['title'] ?? '')));   // Naver HTML’i kaç kere döndürüyor
            $u = trim((string)($it['link'] ?? ''));
            $s = trim(wp_strip_all_tags((string)($it['description'] ?? '')));
            if ($t === '' || $u === '') continue;
            $out[] = array(
                'title'   => $t,
                'url'     => esc_url_raw($u),
                'snippet' => $s,
                'rank'    => $rank++,
                'source'  => 'naver',
            );
        }
        return $out;
    }
}

/**
 * aiseo_serp_naver_web
 * Endpoint: https://openapi.naver.com/v1/search/webkr.json?query=...&display=10
 */
if (!function_exists('aiseo_serp_naver_web')) {
    function aiseo_serp_naver_web($q, $opts=array()): array {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        $keys = aiseo_naver_keys();
        if (!aiseo_naver_ready($keys)) {
            return array();
        }

        $endpoint = 'https://openapi.naver.com/v1/search/webkr.json';
        $url = add_query_arg(array(
            'query'   => $q,
            'display' => 10,
            'start'   => 1,
        ), $endpoint);

        $args = array(
            'timeout'   => 12,
            'sslverify' => true,
            'headers'   => array(
                'X-Naver-Client-Id'     => $keys['id'],
                'X-Naver-Client-Secret' => $keys['secret'],
                'Accept'                => 'application/json',
            ),
        );

        try {
            $res  = wp_remote_get($url, $args);
            if (is_wp_error($res)) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error','naver_request_error', array('msg'=>$res->get_error_message()));
                }
                return array();
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !is_string($body) || $body === '') {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('warning','naver_bad_status', array('code'=>$code));
                }
                return array();
            }
            $json = json_decode($body, true);
            if (!is_array($json)) return array();
            return aiseo_naver_normalize($json);
        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error','naver_throwable', array('msg'=>$e->getMessage()));
            }
            return array();
        }
    }
}
