<?php
/**
 * AI SEO Engine — Bing SERP Sürücüsü (Bing Web Search API)
 * Docs: https://learn.microsoft.com/en-us/bing/search-apis/bing-web-search/overview
 */

if (!defined('ABSPATH')) { exit; }

$provider = 'bing';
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


/** Panel ayarlarından anahtar/mkt al */
if (!function_exists('aiseo_bing_keys')) {
    function aiseo_bing_keys(): array {
        if (!defined('AISEO_OPT_API_KEYS')) return array('key'=>'');
        $opt = get_option(AISEO_OPT_API_KEYS, array());
        return array(
            'key' => (string)($opt['bing_key'] ?? $opt['bing'] ?? ''),
        );
    }
}

if (!function_exists('aiseo_bing_ready')) {
    function aiseo_bing_ready(array $k): bool {
        if (empty($k['key'])) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('info','bing_api_missing', array('have_key'=>false));
            }
            return false;
        }
        return true;
    }
}

/** Bing yanıtını normalize et */
if (!function_exists('aiseo_bing_normalize')) {
    function aiseo_bing_normalize(array $json): array {
        $out = array();
        $webPages = $json['webPages']['value'] ?? array();
        if (!is_array($webPages)) return $out;
        $rank = 1;
        foreach ($webPages as $it) {
            $name = trim((string)($it['name'] ?? ''));
            $url  = trim((string)($it['url']  ?? ''));
            $snip = trim((string)($it['snippet'] ?? ''));
            if ($name === '' || $url === '') continue;
            $out[] = array(
                'title'   => $name,
                'url'     => esc_url_raw($url),
                'snippet' => $snip,
                'rank'    => $rank++,
                'source'  => 'bing',
            );
        }
        return $out;
    }
}

/**
 * aiseo_serp_bing_web
 * @param string $q
 * @param array  $opts ['mkt','hl','gl','locale','site']
 */
if (!function_exists('aiseo_serp_bing_web')) {
    function aiseo_serp_bing_web($q, $opts=array()): array {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        $keys = aiseo_bing_keys();
        if (!aiseo_bing_ready($keys)) {
            return array(); // anahtar yoksa sessizce boş
        }

        $mkt = isset($opts['mkt']) ? $opts['mkt'] : 'en-US';
        $endpoint = 'https://api.bing.microsoft.com/v7.0/search';
        $url = add_query_arg(array(
            'q'   => $q,
            'mkt' => $mkt,
            'count' => 10,
            'safeSearch' => 'Moderate',
            'textDecorations' => 'false',
            'textFormat' => 'Raw',
        ), $endpoint);

        $args = array(
            'timeout'   => 12,
            'sslverify' => true,
            'headers'   => array(
                'Ocp-Apim-Subscription-Key' => $keys['key'],
                'Accept' => 'application/json',
            ),
        );

        try {
            $res  = wp_remote_get($url, $args);
            if (is_wp_error($res)) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error','bing_request_error', array('msg'=>$res->get_error_message()));
                }
                return array();
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !is_string($body) || $body === '') {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('warning','bing_bad_status', array('code'=>$code));
                }
                return array();
            }
            $json = json_decode($body, true);
            if (!is_array($json)) return array();
            return aiseo_bing_normalize($json);
        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error','bing_throwable', array('msg'=>$e->getMessage()));
            }
            return array();
        }
    }
}
