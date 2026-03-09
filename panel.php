<?php
/**
 * 🧠 AI SEO Engine — Panel (Non-breaking inject for insights tab)
 * Konum: /masal-panel/modules/ai-seo-engine/panel.php
 * Router: admin.php?page=masal-panel&mod=ai-seo-engine&tab=insights
 */
if (!defined('ABSPATH')) exit;

/* ------------------------------------------------------------
 * Guard
 * ------------------------------------------------------------ */
$page_ok     = (($_GET['page'] ?? '') === 'masal-panel') && (($_GET['mod'] ?? '') === 'ai-seo-engine');
$current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'insights';
$__a_i_nonce = wp_create_nonce('ai_seo_engine_panel');

/* ------------------------------------------------------------
 * PATH & URL
 * ------------------------------------------------------------ */
if (!defined('AISEO_PANEL_PATH')) define('AISEO_PANEL_PATH', wp_normalize_path(__DIR__));
if (!defined('AISEO_PANEL_URL')) {
    $abs = wp_normalize_path(ABSPATH);
    $rel = str_replace($abs, '', AISEO_PANEL_PATH);
    $rel = trim(str_replace('\\', '/', $rel), '/');
    define('AISEO_PANEL_URL', trailingslashit(site_url($rel)));
}

/* ------------------------------------------------------------
 * Enqueue
 * ------------------------------------------------------------ */
add_action('admin_enqueue_scripts', function(){
    if (($_GET['page'] ?? '') !== 'masal-panel' || ($_GET['mod'] ?? '') !== 'ai-seo-engine') return;

    $style = AISEO_PANEL_PATH . '/ui/style.css';
    if (file_exists($style))
        wp_enqueue_style('aiseo-style', AISEO_PANEL_URL.'ui/style.css', [], filemtime($style));

    $live = AISEO_PANEL_PATH . '/ui/live-score.js';
    if (file_exists($live))
        wp_enqueue_script('aiseo-live', AISEO_PANEL_URL.'ui/live-score.js', ['jquery'], filemtime($live), true);
});
?>

<!-- ------------------------------------------------------------
     Küçük hizalama düzeltmeleri
     ------------------------------------------------------------ -->
<style>
  .aiseo-wrap, .aiseo-insights-inject { max-width:1180px; margin:0 auto; }
  #wpfooter { position:static!important; text-align:right!important; margin-right:16px; }
  .aiseo-card { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:14px; }
  .aiseo-card h2,.aiseo-card h3{margin:8px 0 10px;}
  .aiseo-log { background:#0d1117;color:#c9d1d9;font-family:monospace;font-size:12px;border-radius:8px;padding:8px;overflow:auto;}
  .aiseo-metrics{font-size:12px;color:#555;margin-top:8px;}
</style>

<?php
/* ------------------------------------------------------------
 * Sekmeler
 * ------------------------------------------------------------ */
$tabs = [
    'insights'=>'Raporlar',
    'settings'=>'Ayarlar',
];
?>
<div class="aiseo-topbar" style="display:flex;align-items:center;gap:12px;padding:12px 16px;margin:0 0 12px 0;background:#fff;border:1px solid #e5e7eb;border-radius:6px;">
  <h1 style="margin:0;font-size:20px;font-weight:600;">AI SEO Engine — Yönetim</h1>
  <div class="aiseo-topbar-actions" style="margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:6px;">
    <div style="display:flex;gap:8px;">
      <a class="button" target="_blank" href="<?php echo esc_url(site_url('/wp-json/ai-seo/v1/health')); ?>">REST Health</a>
      <a class="button" target="_blank" href="<?php echo esc_url(site_url('/wp-json/ai-seo/v1/serp/web?q=test')); ?>">Test SERP</a>
    </div>
    <div id="aiseo-health-indicator" style="font-weight:600;font-size:13px;display:flex;align-items:center;gap:8px;">
      <span id="aiseo-health-dot" style="width:10px;height:10px;border-radius:50%;background:#9ca3af;display:inline-block;"></span>
      <span id="aiseo-health-text">Sistem Durumu: …</span>
    </div>
  </div>
</div>

<div class="aiseo-tabs" style="margin-top:16px;border-bottom:1px solid #ddd;display:flex;gap:12px;">
  <?php foreach ($tabs as $slug=>$label): ?>
    <a href="<?php echo esc_url(add_query_arg(['tab'=>$slug])); ?>"
       class="<?php echo $current_tab===$slug?'active':''; ?>"
       style="padding:8px 12px;text-decoration:none;background:<?php echo $current_tab===$slug?'#fff':'#f9fafb'; ?>;border:1px solid #ddd;border-bottom:none;border-radius:4px 4px 0 0;"><?php echo esc_html($label); ?></a>
  <?php endforeach; ?>
</div>

<div class="masal-panel-container aiseo-panel">
  <div class="masal-panel-grid">
    <?php if ($current_tab==='settings'): ?>
      <?php $p=AISEO_PANEL_PATH.'/ui/settings.php'; file_exists($p)?include_once $p:print '<div class="notice notice-warning"><p>settings.php bulunamadı.</p></div>'; ?>
    <?php else: ?>
      <div class="masal-panel-left">
        <?php $ins=AISEO_PANEL_PATH.'/ui/insights.php'; file_exists($ins)?include_once $ins:print '<div class="notice notice-warning"><p>insights.php bulunamadı.</p></div>'; ?>
      </div>

      <div class="masal-panel-right">
        <div class="card aiseo-card">
          <h3>🧾 Log (Son Satırlar)</h3>
          <div id="aiseo-log-view" style="white-space:pre-wrap;max-height:400px;overflow-y:auto;font-family:monospace;background:#fafafa;border:1px solid #ddd;padding:10px;border-radius:4px;"></div>
          <div style="margin-top:8px;display:flex;align-items:center;gap:8px;">
            <input type="number" id="aiseo-log-lines" min="10" max="1000" step="10" value="200"/>
            <button type="button" class="button" id="aiseo-log-refresh">Yenile</button>
            <button type="button" class="button" id="aiseo-log-clear">Temizle</button>
          </div>
          <label style="display:flex;align-items:center;gap:6px;margin-top:6px;">
            <input type="checkbox" id="aiseo-auto-refresh"/> Oto yenile (10 sn)
          </label>
        </div>

        <div class="card aiseo-card">
          <h3>🧩 Diagnostics Log Panel</h3>
          <?php function_exists('aiseo_render_log_panel') ? aiseo_render_log_panel('diagnostics') : print '<p class="muted">core/ai-diagnostics.php yüklenmemiş.</p>'; ?>
        </div>

        <div class="card aiseo-card">
          <h3>📊 Telemetry Panel</h3>
          <?php function_exists('aiseo_telemetry_render_log_panel') ? aiseo_telemetry_render_log_panel() : print '<p class="muted">core/ai-telemetry.php yüklenmemiş.</p>'; ?>
        </div>

        <div class="card aiseo-card">
          <h3>📦 Export CSV</h3>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('wp_rest'); ?>
            <input type="hidden" name="action" value="aiseo_export_csv">
            <button class="button button-primary" type="submit">Export</button>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php
// ------------------------------------------------------------
// AI Optimize Kartı
// ------------------------------------------------------------
if ($page_ok && $current_tab === 'insights') {
  include_once AISEO_PANEL_PATH . '/ui/ai-optimize-card.php';
}
?>  <!-- 🔹 PHP’yi burada kapatıyoruz -->

<?php
/* ================================================================
 * AJAX — AI İstatistikleri
 * ================================================================ */
if (!function_exists('aiopt_stats_cb')) {
  function aiopt_stats_cb(){
    check_ajax_referer('ai_seo_engine_panel');
    $base = dirname(__DIR__); // panel.php /ui altında değilse doğru kök
    $log_file = wp_normalize_path($base . '/logs/ai-seo-engine.log');
    if(!file_exists($log_file)) wp_send_json_success(['avg_duration'=>0,'avg_tokens'=>0,'success_rate'=>0,'total'=>0]);

    $lines = array_slice(file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -250);
    $total = $ok = 0; $sum_dur = $sum_tok = 0;

    foreach($lines as $line){
      if(strpos($line, '"mode"')===false) continue;
      $total++;
      if(preg_match('/"duration_ms":\s*(\d+)/',$line,$m)) $sum_dur += (int)$m[1];
      if(preg_match('/"tokens":\s*(\d+)/',$line,$m)) $sum_tok += (int)$m[1];
      if(stripos($line,'"SUCCESS"')!==false || stripos($line,'"ok":true')!==false) $ok++;
    }

    $avg_dur = $total ? round($sum_dur/$total,1) : 0;
    $avg_tok = $total ? round($sum_tok/$total,1) : 0;
    $success = $total ? round(($ok/$total)*100,1) : 0;

    wp_send_json_success([
      'avg_duration'=>$avg_dur,
      'avg_tokens'=>$avg_tok,
      'success_rate'=>$success,
      'total'=>$total
    ]);
  }
}
if (!has_action('wp_ajax_aiopt_stats','aiopt_stats_cb')) {
  add_action('wp_ajax_aiopt_stats','aiopt_stats_cb');
}
?>
