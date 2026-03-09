<?php
/**
 * AI SEO Engine — Yandex SERP Sürücüsü
 * Not: Yandex XML/JSON arayüzleri kontenjanlıdır. Anahtar yoksa zarif boş.
 */

if (!defined('ABSPATH')) { exit; }

$provider = 'yandex';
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


if (!function_exists('aiseo_yandex_keys')) {
    function aiseo_yandex_keys(): array {
        if (!defined('AISEO_OPT_API_KEYS')) return array('key'=>'');
        $opt = get_option(AISEO_OPT_API_KEYS, array());
        return array(
            'key' => (string)($opt['yandex_key'] ?? $opt['yandex'] ?? ''),
        );
    }
}

if (!function_exists('aiseo_yandex_ready')) {
    function aiseo_yandex_ready(array $k): bool {
        if (empty($k['key'])) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('info','yandex_api_missing', array('have_key'=>false));
            }
            return false;
        }
        return true;
    }
}

if (!function_exists('aiseo_yandex_normalize')) {
    function aiseo_yandex_normalize(array $json): array {
        $out = array();
        $items = $json['items'] ?? array(); // beklenen örnek yapı
        if (!is_array($items)) return $out;
        $rank = 1;
        foreach ($items as $it) {
            $t = trim((string)($it['title'] ?? ''));
            $u = trim((string)($it['url'] ?? $it['link'] ?? ''));
            $s = trim((string)($it['snippet'] ?? ''));
            if ($t === '' || $u === '') continue;
            $out[] = array(
                'title'   => $t,
                'url'     => esc_url_raw($u),
                'snippet' => $s,
                'rank'    => $rank++,
                'source'  => 'yandex',
            );
        }
        return $out;
    }
}

/**
 * aiseo_serp_yandex_web
 * Burada örnek bir köprü endpoint’ine çağrı gösterilmektedir.
 */
if (!function_exists('aiseo_serp_yandex_web')) {
    function aiseo_serp_yandex_web($q, $opts=array()): array {
        $q = is_string($q) ? trim($q) : '';
        if ($q === '') return array();

        $keys = aiseo_yandex_keys();
        if (!aiseo_yandex_ready($keys)) {
            return array();
        }

        // Örnek: kendi bridge’iniz: /wp-bridge/bridge-core.php?action=yandex&q=...
        $bridge = home_url('/wp-bridge/bridge-core.php');
        $url = add_query_arg(array(
            'action' => 'yandex',
            'q'      => $q,
            'key'    => $keys['key'],
            'count'  => 10,
        ), $bridge);

        $args = array(
            'timeout'   => 12,
            'sslverify' => false, // yerel bridge için
            'headers'   => array('Accept'=>'application/json'),
        );

        try {
            $res  = wp_remote_get($url, $args);
            if (is_wp_error($res)) {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('error','yandex_request_error', array('msg'=>$res->get_error_message()));
                }
                return array();
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !is_string($body) || $body === '') {
                if (function_exists('aiseo_log_jsonl')) {
                    aiseo_log_jsonl('warning','yandex_bad_status', array('code'=>$code));
                }
                return array();
            }
            $json = json_decode($body, true);
            if (!is_array($json)) return array();
            return aiseo_yandex_normalize($json);
        } catch (Throwable $e) {
            if (function_exists('aiseo_log_jsonl')) {
                aiseo_log_jsonl('error','yandex_throwable', array('msg'=>$e->getMessage()));
            }
            return array();
        }
    }
}
