<?php
/**
 * AI SEO Engine — Settings Panel
 * SERP sağlayıcıları için API anahtarı yönetimi.
 */

if (!defined('ABSPATH')) { exit; }

if (!defined('AISEO_SETTINGS_OPTION')) {
    define('AISEO_SETTINGS_OPTION', 'aiseo_engine_settings');
}

$opts = get_option(AISEO_SETTINGS_OPTION, []);
$saved = false;

// Form gönderildiyse işle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_admin_referer('aiseo_settings_save', '_aiseo_nonce')) {

    $new = [
        'google_api_key' => sanitize_text_field($_POST['google_api_key'] ?? ''),
        'bing_api_key'   => sanitize_text_field($_POST['bing_api_key'] ?? ''),
        'baidu_api_key'  => sanitize_text_field($_POST['baidu_api_key'] ?? ''),
        'yandex_api_key' => sanitize_text_field($_POST['yandex_api_key'] ?? ''),
        'naver_api_key'  => sanitize_text_field($_POST['naver_api_key'] ?? ''),
    ];

    update_option(AISEO_SETTINGS_OPTION, $new);
    $opts  = $new;
    $saved = true;

    ai_seo_log('settings_saved', $new);
}
?>

<div class="card aiseo-card">
  <h2><?php echo esc_html__('SERP API Anahtarları', 'ai-seo-engine'); ?></h2>
  <p class="description"><?php echo esc_html__('Bu anahtarlar SERP sağlayıcılarını (Google, Bing, Baidu, Yandex, Naver) etkinleştirir. Anahtar girilmemişse sorgular zarif şekilde boş döner ve log’a kaydedilir.', 'ai-seo-engine'); ?></p>

  <?php if ($saved): ?>
    <div class="notice notice-success is-dismissible"><p><?php echo esc_html__('Ayarlar kaydedildi.', 'ai-seo-engine'); ?></p></div>
  <?php endif; ?>

  <form method="post" action="">
    <?php wp_nonce_field('aiseo_settings_save', '_aiseo_nonce'); ?>

    <table class="form-table" role="presentation">
      <tbody>
        <tr>
          <th scope="row"><label for="google_api_key">Google API Key</label></th>
          <td><input type="text" name="google_api_key" id="google_api_key"
              value="<?php echo esc_attr($opts['google_api_key'] ?? ''); ?>"
              class="regular-text" placeholder="örnek: AIzSyDkJ-..." /></td>
        </tr>

        <tr>
          <th scope="row"><label for="bing_api_key">Bing API Key</label></th>
          <td><input type="text" name="bing_api_key" id="bing_api_key"
              value="<?php echo esc_attr($opts['bing_api_key'] ?? ''); ?>"
              class="regular-text" placeholder="örnek: 8f94a3b1..." /></td>
        </tr>

        <tr>
          <th scope="row"><label for="baidu_api_key">Baidu API Key</label></th>
          <td><input type="text" name="baidu_api_key" id="baidu_api_key"
              value="<?php echo esc_attr($opts['baidu_api_key'] ?? ''); ?>"
              class="regular-text" placeholder="örnek: bd_ak_..." /></td>
        </tr>

        <tr>
          <th scope="row"><label for="yandex_api_key">Yandex API Key</label></th>
          <td><input type="text" name="yandex_api_key" id="yandex_api_key"
              value="<?php echo esc_attr($opts['yandex_api_key'] ?? ''); ?>"
              class="regular-text" placeholder="örnek: ya_..." /></td>
        </tr>

        <tr>
          <th scope="row"><label for="naver_api_key">Naver API Key</label></th>
          <td><input type="text" name="naver_api_key" id="naver_api_key"
              value="<?php echo esc_attr($opts['naver_api_key'] ?? ''); ?>"
              class="regular-text" placeholder="örnek: nv_..." /></td>
        </tr>
      </tbody>
    </table>

    <p class="submit">
      <button type="submit" class="button button-primary">
        <?php echo esc_html__('Kaydet', 'ai-seo-engine'); ?>
      </button>
    </p>
  </form>
</div>
