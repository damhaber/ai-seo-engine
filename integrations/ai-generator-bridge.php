

<?php
// UE ↔ AI SEO Engine Bridge (seo.analyze)
if (!defined('ABSPATH')) exit;

if (!class_exists('UE_SEO_Analyze_Bridge')) {
final class UE_SEO_Analyze_Bridge {

    private static function log($level, $msg, array $ctx = []) {
        $log = wp_normalize_path(__DIR__ . '/../logs/ai-seo-engine.log');
        $line = sprintf("[%s] [%s] %s %s\n", gmdate('Y-m-d H:i:s'), strtoupper($level), $msg,
            $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : '');
        @file_put_contents($log, $line, FILE_APPEND);
    }

    public static function analyze($_, array $p) {
        try {
            // Çekirdekleri yükle
            $base = wp_normalize_path(dirname(__DIR__)); // /ai-seo-engine
            require_once $base . '/core/ai-cache.php';
            require_once $base . '/core/ai-log.php';
            require_once $base . '/algorithms/scoring.php';
            require_once $base . '/algorithms/readability.php';
            require_once $base . '/algorithms/schema/graph.php';

            $title   = isset($p['title']) ? sanitize_text_field($p['title']) : '';
            $content = isset($p['content']) ? wp_unslash($p['content']) : '';
            $lang    = isset($p['language']) ? sanitize_text_field($p['language']) : 'tr';

            // Basit metrikler (fallback)
            $word_count   = max(0, str_word_count(wp_strip_all_tags($content)));
            $reading_time = max(1, ceil($word_count / 200));

            // Gerçek skor (modül fonksiyonlarınıza göre uyarlayın)
            $score = function_exists('ai_seo_score_content')
                ? ai_seo_score_content($title, $content, $lang)
                : min(100, max(30, 60 + (int)($word_count/100)));

            // Öneriler (örnek/fallback)
            $suggestions = [];
            if ($word_count < 300) $suggestions[] = 'İçeriği 300+ kelimeye çıkarın';
            if ($title && strlen($title) > 60) $suggestions[] = 'Başlık 60 karakteri geçmemeli';
            if (!preg_match('/<h2/i', $content)) $suggestions[] = 'En az bir H2 başlık ekleyin';

            // Schema JSON-LD (graph.php içinden üretin)
            $schema = [];
            if (function_exists('ai_schema_build_graph')) {
                $schema = ai_schema_build_graph([
                    'type'    => 'Article',
                    'title'   => $title,
                    'content' => $content,
                    'lang'    => $lang,
                ]);
            }

            $data = [
                'score'           => (int)$score,
                'word_count'      => $word_count,
                'reading_time'    => $reading_time,
                'keyword_density' => null, // isterseniz ekleyin
                'suggestions'     => $suggestions,
                'schema'          => [
                    'type'  => 'Article',
                    'jsonld'=> !empty($schema) ? $schema : null,
                ],
            ];

            self::log('action', 'seo.analyze', ['score' => $data['score'], 'wc' => $word_count]);
            return ['ok' => true, 'data' => $data];
        } catch (\Throwable $e) {
            self::log('error', 'seo.analyze_fail', ['err' => $e->getMessage()]);
            // Güvenli boş dönüş (UE kırılmasın)
            return ['ok' => true, 'data' => [
                'score' => 60, 'word_count' => 0, 'reading_time' => 1,
                'suggestions' => ['SEO analizi için motor devre dışı (fallback)'],
                'schema' => ['type' => 'Article', 'jsonld' => null],
            ]];
        }
    }
} // class

// UE event bus filtresi
add_filter('ue/seo.analyze', ['UE_SEO_Analyze_Bridge', 'analyze'], 10, 2);
}
