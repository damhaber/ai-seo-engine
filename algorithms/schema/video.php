<?php
/**
 * AI SEO Engine — Schema Generator: VideoObject
 * Otomatik video algılama (YouTube, Vimeo, yerel medya)
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Video kaynağını çözümleyici
 * Dönüş: [ 'url'=>..., 'embed'=>..., 'thumb'=>..., 'host'=>'youtube|vimeo|self', 'duration'=>?, 'upload'=>? ]
 */
if (!function_exists('aiseo_detect_video_source')) {
    function aiseo_detect_video_source($post_id): ?array {
        $content = (string) get_post_field('post_content', $post_id);
        if ($content === '') return null;

        $patterns = [
            'youtube' => '/https?:\/\/(?:www\.)?(?:youtube\.com\/watch\?v=|youtu\.be\/)([A-Za-z0-9_-]+)/i',
            'vimeo'   => '/https?:\/\/(?:www\.)?vimeo\.com\/(\d+)/i',
            'dailymotion' => '/https?:\/\/(?:www\.)?dai\.?ly\/([A-Za-z0-9]+)/i',
            'mp4'     => '/https?:\/\/[^\s\'"]+\.mp4/i',
        ];

        foreach ($patterns as $host => $regex) {
            if (preg_match($regex, $content, $m)) {
                switch ($host) {
                    case 'youtube':
                        $id = $m[1];
                        return [
                            'url'   => "https://www.youtube.com/watch?v={$id}",
                            'embed' => "https://www.youtube.com/embed/{$id}",
                            'thumb' => "https://i.ytimg.com/vi/{$id}/hqdefault.jpg",
                            'host'  => 'youtube',
                        ];
                    case 'vimeo':
                        $id = $m[1];
                        return [
                            'url'   => "https://vimeo.com/{$id}",
                            'embed' => "https://player.vimeo.com/video/{$id}",
                            'thumb' => null,
                            'host'  => 'vimeo',
                        ];
                    case 'dailymotion':
                        $id = $m[1];
                        return [
                            'url'   => "https://www.dailymotion.com/video/{$id}",
                            'embed' => "https://www.dailymotion.com/embed/video/{$id}",
                            'thumb' => null,
                            'host'  => 'dailymotion',
                        ];
                    case 'mp4':
                        $url = $m[0];
                        return [
                            'url'   => esc_url_raw($url),
                            'embed' => esc_url_raw($url),
                            'thumb' => get_the_post_thumbnail_url($post_id, 'full'),
                            'host'  => 'self',
                        ];
                }
            }
        }

        return null;
    }
}

/**
 * VideoObject üreticisi
 * @param int $post_id
 * @return array JSON-LD VideoObject veya []
 */
if (!function_exists('aiseo_schema_video')) {
    function aiseo_schema_video(int $post_id): array {
        $post = get_post($post_id);
        if (!$post || $post->post_status !== 'publish') return [];

        $video = aiseo_detect_video_source($post_id);
        if (!$video) return []; // içerikte video yok

        $title   = wp_strip_all_tags(get_the_title($post), true);
        $desc    = has_excerpt($post) ? wp_strip_all_tags(get_the_excerpt($post), true) : wp_trim_words(wp_strip_all_tags($post->post_content, true), 35);
        $date_p  = get_the_date(DATE_W3C, $post);
        $date_m  = get_the_modified_date(DATE_W3C, $post);
        $thumb   = $video['thumb'] ?: get_the_post_thumbnail_url($post, 'full');
        $author  = get_the_author_meta('display_name', $post->post_author);
        $avatar  = get_avatar_url($post->post_author, ['size'=>96]);

        $schema = [
            '@context'       => 'https://schema.org',
            '@type'          => 'VideoObject',
            'name'           => $title,
            'description'    => $desc,
            'uploadDate'     => $date_p,
            'dateModified'   => $date_m,
            'url'            => esc_url_raw($video['url']),
            'embedUrl'       => esc_url_raw($video['embed']),
            'thumbnailUrl'   => $thumb ? [esc_url_raw($thumb)] : null,
            'inLanguage'     => get_locale(),
            'publisher'      => [
                '@type' => 'Organization',
                'name'  => get_bloginfo('name'),
                'logo'  => [
                    '@type' => 'ImageObject',
                    'url'   => esc_url_raw(get_site_icon_url()),
                ],
            ],
            'author'         => [
                '@type' => 'Person',
                'name'  => $author,
                'image' => esc_url_raw($avatar),
            ],
            'isFamilyFriendly' => true,
        ];

        // varsa video uzunluğu (örnek: meta `_duration` veya ISO8601)
        $dur = get_post_meta($post_id, '_duration', true);
        if ($dur) {
            $schema['duration'] = preg_match('/^P/i', $dur) ? $dur : 'PT' . (int)$dur . 'S';
        }

        // temizle
        foreach ($schema as $k => $v) {
            if ($v === null || $v === '' || (is_array($v) && empty($v))) {
                unset($schema[$k]);
            }
        }

        return $schema;
    }
}
