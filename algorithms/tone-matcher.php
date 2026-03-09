<?php
/**
 * AI SEO Engine — Algorithms: tone-matcher.php
 * ---------------------------------------------------------
 * Marka Tonu (Brand Tone) Analiz & Eşleştirme
 * ---------------------------------------------------------
 *  - İçeriğin tonunu doğal dil istatistikleriyle çıkarır.
 *  - Markanın tanımlı tonu (brand_tone.json / ayar) ile karşılaştırır.
 *  - Uyumsuzluk oranını hesaplar, öneriler üretir.
 *  - Gerektiğinde AI destekli yeniden-yazım önerisi (rewrite prompt) verir.
 *
 * @package   masal-panel/modules/ai-seo-engine
 * @version   1.0.0
 * @since     1.0.0
 *
 * AI-META:
 *   module: ai-seo-engine
 *   file: algorithms/tone-matcher.php
 *   title: Tone Matcher Engine
 *   status: stable
 *   log: logs/ai-seo-engine.log
 */

if (!defined('ABSPATH')) { exit; }

/* =========================================================
 * Yardımcı: Marka tonu yükleme
 * ======================================================= */

if (!function_exists('ai_tone_get_brand_profile')) {
    /**
     * Brand tone profilini JSON dosyadan okur.
     * Örnek: /masal-panel/modules/ai-seo-engine/data/brand_tone.json
     */
    function ai_tone_get_brand_profile(): array {
        $file = dirname(__DIR__, 1) . '/data/brand_tone.json';
        if (!file_exists($file)) {
            return [
                'tone' => 'bilgilendirici',
                'style' => 'profesyonel',
                'keywords' => ['güvenilir', 'tarafsız', 'net', 'kaynaklı', 'akıcı'],
                'avoid' => ['sansasyonel', 'duygusal', 'abartılı'],
            ];
        }
        $json = json_decode(file_get_contents($file), true);
        return is_array($json) ? $json : [];
    }
}

/* =========================================================
 * Yardımcı: Metin analiz fonksiyonları
 * ======================================================= */

/** Duygu ve ton belirleme */
if (!function_exists('ai_tone_analyze_text')) {
    function ai_tone_analyze_text(string $text): array {
        $t = mb_strtolower($text, 'UTF-8');
        $signals = [
            'formal'   => ['sayın', 'sn.', 'değerli', 'tarafımızdan', 'bildiririz', 'resmen'],
            'informal' => ['merhaba', 'selam', 'teşekkürler', 'bence', 'güzel', 'harika'],
            'positive' => ['başarılı', 'güzel', 'etkileyici', 'arttı', 'yükseldi', 'kazandı', 'mutlu'],
            'negative' => ['azaldı', 'kaybetti', 'düştü', 'eleştiri', 'problem', 'endişe'],
            'neutral'  => ['haber', 'bilgi', 'veri', 'rapor', 'istatistik'],
            'humorous' => ['şaka', 'gülümseten', 'komik', 'mizah', 'espri'],
            'promotional'=>['kampanya','satın al','hemen','fırsat','indirim','ücretsiz'],
            'educational'=>['öğren','rehber','kılavuz','nasıl yapılır','adım','öğreti'],
            'news'     => ['son dakika','haberi','duyurdu','açıklama yaptı','gelişme'],
        ];
        $scores = [];
        foreach ($signals as $label => $words) {
            $scores[$label] = 0;
            foreach ($words as $w) {
                if (mb_strpos($t, $w) !== false) $scores[$label]++;
            }
        }
        arsort($scores);
        $primary = key($scores);
        $secondary = [];
        foreach ($scores as $k=>$v){ if ($v>0 && $k!==$primary) $secondary[]=$k; }
        return [
            'primary' => $primary ?: 'neutral',
            'secondary' => $secondary,
            'signals' => $scores,
        ];
    }
}

/* =========================================================
 * Ana çekirdek: Marka tonu ile karşılaştırma
 * ======================================================= */

if (!function_exists('ai_tone_match')) {
    /**
     * @param string $text   Hedef içerik metni
     * @param array|null $brand  Marka tonu profili (opsiyonel)
     * @return array {meta, detected, match_score, differences, suggestions, ai_prompt?}
     */
    function ai_tone_match(string $text, ?array $brand = null): array {
        $site  = parse_url(home_url('/'), PHP_URL_HOST) ?: 'site';
        $scope = function_exists('ai_seo_rate_scope')
            ? ai_seo_rate_scope($site, 'tone', 'matcher')
            : ('site:'.$site.'|prov:tone|ep:matcher');

        [$ok, $metaRL] = ai_seo_rate_allow($scope, 20, 60, ['mode'=>'sliding']);
        if (!$ok) return ['error'=>'rate_limit','meta'=>$metaRL];

        $key = ['tone_match', md5($text)];
        return ai_seo_cache_remember($key, 1800, function () use ($text, $brand) {
            $brand = $brand ?: ai_tone_get_brand_profile();
            $det = ai_tone_analyze_text($text);

            $detTone = $det['primary'];
            $targetTone = strtolower($brand['tone'] ?? 'neutral');

            // Benzerlik oranı: kelime eşleşme ve kategorik yakınlık
            $sim = 0.0;
            if ($detTone === $targetTone) $sim += 0.6;
            if (in_array($detTone, $brand['style'] ?? [])) $sim += 0.2;

            // Keyword overlap
            $kw = 0; $avoid=0;
            foreach ($brand['keywords'] as $k) if (stripos($text,$k)!==false) $kw++;
            foreach ($brand['avoid'] as $a) if (stripos($text,$a)!==false) $avoid++;
            $sim += min(0.3, ($kw * 0.05));
            $sim -= min(0.3, ($avoid * 0.1));
            $sim = max(0.0, min(1.0, round($sim,2)));

            $diffs = [];
            if ($sim < 0.8) {
                if ($avoid>0) $diffs[] = 'İçerikte markanın kaçınması gereken kelimeler mevcut.';
                if ($kw===0) $diffs[] = 'Marka tonuna uygun kelimeler eksik.';
                if ($detTone !== $targetTone) $diffs[] = 'İçeriğin genel tonu marka tonu ile uyuşmuyor.';
            }

            $sugs = [];
            if ($sim < 0.6) {
                $sugs[] = 'Cümleleri daha kısa ve net hale getir.';
                $sugs[] = 'Marka diline uygun anahtar kelimeleri ekle: '.implode(', ', $brand['keywords']);
                $sugs[] = 'Aşırı duygusal/sansasyonel ifadeleri kaldır.';
            } elseif ($sim < 0.8) {
                $sugs[] = 'Bazı ifadeleri marka tonuna göre yeniden yaz.';
            } else {
                $sugs[] = 'İçerik marka tonu ile uyumlu.';
            }

            // AI prompt örneği (AI rewrite için)
            $prompt = "Rewrite the text in the style of '{$brand['tone']}' and '{$brand['style']}' tone, using these keywords: "
                    . implode(', ',$brand['keywords'])
                    . ". Avoid these: ".implode(', ',$brand['avoid']).".";

            $out = [
                'meta' => ['generated_at'=>gmdate('c')],
                'detected' => $det,
                'brand' => $brand,
                'match_score' => $sim,
                'differences' => $diffs,
                'suggestions' => $sugs,
                'ai_prompt' => $prompt,
            ];

            ai_seo_log('tone_match_done', ['score'=>$sim,'detected'=>$det['primary'],'target'=>$brand['tone']]);
            return $out;
        });
    }
}

/* =========================================================
 * REST API
 * ======================================================= */

if (!function_exists('ai_tone_matcher_register_rest')) {
    function ai_tone_matcher_register_rest(): void {
        // POST: raw text veya post_id
        register_rest_route('ai-seo/v1', '/tone-matcher', [
            'methods'=>'POST',
            'callback'=>function(WP_REST_Request $req){
                $text=(string)($req->get_param('text')??'');
                $post_id=(int)($req->get_param('post_id')??0);
                $brand=ai_tone_get_brand_profile();
                if($post_id>0){ $p=get_post($post_id); if($p){ $text=wp_strip_all_tags($p->post_content); } }
                if(trim($text)===''){ return new WP_REST_Response(['error'=>'empty_text'],400);}
                $res=ai_tone_match($text,$brand);
                return new WP_REST_Response($res,200);
            },
            'permission_callback'=>function(){return current_user_can('manage_options');}
        ]);
    }
}
add_action('rest_api_init','ai_tone_matcher_register_rest');

