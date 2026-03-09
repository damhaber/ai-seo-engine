<?php
/**
 * AI SEO Engine — Schema: Organization (Extended, schema.org v15)
 *
 * Yol: masal-panel/modules/ai-seo-engine/algorithms/schema/organization.php
 * Amaç: Organization + WebSite şeması üretir; sosyal profiller, logo, SearchAction ve ContactPoint ekler.
 *
 * Destekler:
 *  - name, url, logo, sameAs[], contactPoint[], founder, foundingDate
 *  - WebSite + SearchAction (site içi arama)
 *  - publisher ve isPartOf bağlamları
 *  - Otomatik wp_head ekleme (AMP sadeleştirme dahil)
 */

if (!defined('ABSPATH')) { exit; }



/** ---------------------------------------------------------
 *  Yardımcı: logo + site adı + URL
 * --------------------------------------------------------- */
if (!function_exists('ai_seo__org_logo')) {
    function ai_seo__org_logo() {
        $custom_logo_id = ai_seo__call('get_theme_mod', ['custom_logo']);
        if ($custom_logo_id) {
            $src = ai_seo__call('wp_get_attachment_image_src', [$custom_logo_id, 'full']);
            if (is_array($src) && !empty($src[0])) return esc_url_raw($src[0]);
        }
        if (function_exists('get_site_icon_url')) return get_site_icon_url(512);
        return '';
    }
}

/** ---------------------------------------------------------
 *  Ana üretici
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_organization')) {
    function ai_seo_schema_organization() {
        $name = wp_strip_all_tags(get_bloginfo('name'));
        $url  = esc_url_raw(home_url('/'));
        $desc = wp_strip_all_tags(get_bloginfo('description'));
        $lang = (string) get_bloginfo('language') ?: 'tr-TR';
        $logo = ai_seo__org_logo();

        // Sosyal profiller (option veya filtre)
        $sameAs = (array) get_option('ai_seo_org_sameas', []);
        $sameAs = apply_filters('ai_seo_schema_org_sameas', $sameAs);

        // Contact point
        $contact = (array) get_option('ai_seo_org_contact', []);
        $contactPoints = [];
        foreach ($contact as $c) {
            if (empty($c['type']) || empty($c['phone'])) continue;
            $contactPoints[] = [
                '@type' => 'ContactPoint',
                'contactType' => ucfirst($c['type']),
                'telephone'   => $c['phone'],
                'areaServed'  => $c['area'] ?? 'TR',
                'availableLanguage' => $c['lang'] ?? 'tr',
            ];
        }

        // Founder & foundingDate
        $founder = get_option('ai_seo_org_founder', '');
        $foundingDate = get_option('ai_seo_org_founding_date', '');

        // WebSite + SearchAction
        $searchUrl = esc_url_raw(home_url('/?s={search_term_string}'));
        $website = [
            '@type' => 'WebSite',
            'name'  => $name,
            'url'   => $url,
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => $searchUrl,
                'query-input' => 'required name=search_term_string',
            ],
        ];

        $data = [
            '@context' => 'https://schema.org',
            '@type'    => 'Organization',
            'name'     => $name,
            'url'      => $url,
            'inLanguage'=> $lang,
            'description'=> $desc,
            'logo'     => $logo ? [ '@type'=>'ImageObject','url'=>$logo ] : null,
            'isPartOf' => $website,
        ];

        if (!empty($sameAs)) $data['sameAs'] = array_values(array_filter($sameAs));
        if (!empty($contactPoints)) $data['contactPoint'] = $contactPoints;
        if (!empty($founder)) $data['founder'] = ['@type'=>'Person','name'=>wp_strip_all_tags($founder)];
        if (!empty($foundingDate)) $data['foundingDate'] = $foundingDate;

        return apply_filters('ai_seo_schema_organization_data', $data);
    }
}

/** ---------------------------------------------------------
 *  Yazdırma helper
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_organization_print')) {
    function ai_seo_schema_organization_print() {
        $data = ai_seo_schema_organization();
        if (empty($data)) return;
        echo "\n<script type=\"application/ld+json\">",
            wp_json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        "</script>\n";
    }
}

/** ---------------------------------------------------------
 *  Otomatik ekleme (wp_head)
 * --------------------------------------------------------- */
if (!function_exists('ai_seo_schema_organization_auto')) {
    function ai_seo_schema_organization_auto() {
        $enable = apply_filters('ai_seo_schema_organization_auto_enable', true);
        if (!$enable) return;
        ai_seo_schema_organization_print();
    }
    add_action('wp_head', 'ai_seo_schema_organization_auto', 36);
}

// Örnek ayarlar:
// update_option('ai_seo_org_sameas', ['https://facebook.com/sayfa','https://twitter.com/profil']);
// update_option('ai_seo_org_contact', [ ['type'=>'support','phone'=>'+90-212-000-0000','area'=>'TR','lang'=>'tr'] ]);
// update_option('ai_seo_org_founder','Yunus Arslan');
// update_option('ai_seo_org_founding_date','2020-06-01');
