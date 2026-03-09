<?php
/**
 * AI SEO Engine — UI: insights.php (Final Safe Version + Append Mode)
 * ---------------------------------------------------------
 * Uyarısız, PHP 8.3+ uyumlu, Masal Panel entegrasyonuna hazır.
 */

if (!defined('ABSPATH')) { exit('⛔'); }

// Yetki
if (!current_user_can('manage_options')) {
    echo "<div class='notice notice-error'><b>Erişim yok</b></div>";
    return;
}

// Çekirdek modüller
$base = dirname(__DIR__);
@require_once $base . '/core/ai-cache.php';
@require_once $base . '/core/ai-telemetry.php';
@require_once $base . '/algorithms/scoring.php';
@require_once $base . '/algorithms/link-engine.php';
@require_once $base . '/algorithms/cluster.php';
@require_once $base . '/core/rate-limit.php'; // ⚡ rate limiter (ai_seo_rate_allow)

// === LOG Tail (ilk yükleme için) ===
function ai_ins_tail_log_arr($n = 120): array {
    $f = dirname(__DIR__) . '/logs/ai-seo-engine.log';
    if (!file_exists($f)) return [];
    $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    return array_slice($lines, -$n);
}
function ai_ins_tail_log_text($n = 120): string {
    $arr = ai_ins_tail_log_arr($n);
    return $arr ? implode("\n", $arr) : "Henüz log yok.";
}

// === VERİLER ===
$score_limit = 20;
$sc = function_exists('ai_seo_score_snapshot')
    ? ai_seo_score_snapshot($score_limit, ['ttl' => 300])
    : ['items' => [], 'average' => []];

$tel = function_exists('ai_seo_telemetry_snapshot')
    ? ai_seo_telemetry_snapshot(['limit' => 80, 'ttl' => 300])
    : ['pages' => [], 'totals' => []];

// 🔗 Link Engine (flatten edilmiş, güvenli)
$links_flat = ['links' => [], 'orphan' => []];
if (function_exists('ai_link_engine_build')) {
    $raw = ai_link_engine_build([], ['max_targets' => 5, 'ttl' => 600]);
    $entries = is_array($raw['links'] ?? null) ? $raw['links'] : [];
    foreach ($entries as $entry) {
        $sid = $entry['source_id'] ?? $entry['source'] ?? null;
        if (!is_numeric($sid)) continue;
        $sid = (int)$sid;
        $targets = is_array($entry['targets'] ?? null) ? $entry['targets'] : [];
        foreach ($targets as $t) {
            $tid   = $t['target_id'] ?? $t['target'] ?? null;
            $score = $t['score'] ?? 0;
            if (!is_numeric($tid)) continue;
            $tid = (int)$tid;
            $score = is_numeric($score) ? (float)$score : 0.0;
            $links_flat['links'][] = ['source' => $sid, 'target' => $tid, 'score' => $score];
        }
    }
    $orph = $raw['orphans'] ?? ($raw['orphan'] ?? []);
    if (is_array($orph)) $links_flat['orphan'] = array_values(array_map('intval', $orph));
}
$links = $links_flat;
unset($links_flat, $raw, $entries);

$clusters = function_exists('ai_topic_clusters_build')
    ? ai_topic_clusters_build([], ['limit' => 60, 'ttl' => 900])
    : ['clusters' => [], 'meta' => []];

// İlk log içerikleri
$log_lines_arr  = ai_ins_tail_log_arr(120);
$log_initial    = $log_lines_arr ? implode("\n", $log_lines_arr) : '';
$log_initial_ct = count($log_lines_arr);

// === Log AJAX Handlers (nonce korumalı) ===
if (!function_exists('aiseo_logs_ajax_boot')) {
    function aiseo_logs_ajax_boot() {
        add_action('wp_ajax_aiseo_refresh_logs', function () {
            if (!current_user_can('manage_options')) wp_die('⛔');
            check_ajax_referer('aiseo_logs_nonce', 'nonce');

            $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
            if (!$file || !file_exists($file)) {
                wp_send_json_success(['lines' => []]);
            }
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $tail  = array_slice($lines, -150);
            wp_send_json_success(['lines' => $tail]);
        });

        add_action('wp_ajax_aiseo_clear_logs', function () {
            if (!current_user_can('manage_options')) wp_die('⛔');
            check_ajax_referer('aiseo_logs_nonce', 'nonce');

            $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
            if ($file && file_exists($file)) {
                @file_put_contents($file, '');
            }
            wp_send_json_success(['ok' => true]);
        });
    }
    aiseo_logs_ajax_boot();
}

?>
<div class="wrap ai-insights">
<style>
.ai-insights{max-width:1280px;margin:20px auto;font-family:Inter,Arial,sans-serif}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px}
.kpi{display:flex;gap:12px}
.kpi .box{flex:1;background:#0b1020;color:#aee2ff;border-radius:10px;padding:12px;text-align:center}
table.ai{width:100%;border-collapse:collapse}
table.ai th,table.ai td{border-bottom:1px solid #eef2f7;padding:8px;text-align:left;font-size:13.5px}
table.ai th{background:#f8fafc;font-weight:600}
.pill{display:inline-block;padding:2px 8px;border-radius:10px;background:#eef2ff;font-size:12px}
.muted{color:#6b7280}
pre.log{background:#0b1020;color:#aee2ff;border-radius:8px;padding:10px;height:240px;overflow:auto}
.aiseo-log-toolbar{display:flex;gap:8px;align-items:center;margin:8px 0}
@media(max-width:1100px){.grid{grid-template-columns:1fr}}
</style>

<h1>📊 AI SEO Engine — Insights</h1>

<div class="grid">
  <div class="card">
    <h2>Özet KPI</h2>
    <div class="kpi">
      <div class="box">
        <div>Skor Ortalama</div>
        <div style="font-size:28px;font-weight:700"><?php echo esc_html(number_format_i18n((float)($sc['average']['total'] ?? 0),1)); ?></div>
      </div>
      <div class="box">
        <div>Sayfa Görünümü (Toplam)</div>
        <div style="font-size:28px;font-weight:700"><?php echo esc_html(number_format_i18n((int)($tel['totals']['views'] ?? 0))); ?></div>
      </div>
      <div class="box">
        <div>CTR (Genel)</div>
        <div style="font-size:28px;font-weight:700">
          <?php
            $ctr = isset($tel['totals']['ctr']) && is_numeric($tel['totals']['ctr']) ? (float)$tel['totals']['ctr'] : 0;
            echo esc_html(number_format_i18n($ctr*100,1)).'%';
          ?>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <h2>Telemetry Özeti</h2>
    <table class="ai">
      <tr><th>Toplam Görünüm</th><td><?php echo esc_html(number_format_i18n((int)($tel['totals']['views'] ?? 0))); ?></td></tr>
      <tr><th>Kullanıcı</th><td><?php echo esc_html(number_format_i18n((int)($tel['totals']['users'] ?? 0))); ?></td></tr>
      <tr><th>Ortalama LCP</th><td><?php echo isset($tel['totals']['avg_lcp']) && is_numeric($tel['totals']['avg_lcp']) ? esc_html(number_format_i18n((float)$tel['totals']['avg_lcp'],2)).'s' : '<span class="muted">yok</span>'; ?></td></tr>
      <tr><th>Ortalama TTFB</th><td><?php echo isset($tel['totals']['avg_ttfb']) && is_numeric($tel['totals']['avg_ttfb']) ? esc_html(number_format_i18n((float)$tel['totals']['avg_ttfb'],2)).'s' : '<span class="muted">yok</span>'; ?></td></tr>
    </table>
  </div>
</div>

<div class="card">
  <h2>🔗 Link Önerileri</h2>
  <?php if (!empty($links['links'])): ?>
    <table class="ai">
      <thead><tr><th>Kaynak</th><th>Hedef</th><th>Skor</th></tr></thead>
      <tbody>
        <?php foreach (array_slice((array)($links['links'] ?? []), 0, 24) as $l): ?>
          <?php
            $sid = isset($l['source']) && is_numeric($l['source']) ? (int)$l['source'] : 0;
            $tid = isset($l['target']) && is_numeric($l['target']) ? (int)$l['target'] : 0;
            $scr = isset($l['score'])  && is_numeric($l['score'])  ? (float)$l['score'] : 0.0;
            $src_edit = function_exists('get_edit_post_link') ? (get_edit_post_link($sid) ?? '') : '';
            $tgt_edit = function_exists('get_edit_post_link') ? (get_edit_post_link($tid) ?? '') : '';
          ?>
          <tr>
            <td><?php echo $src_edit ? '<a href="'.esc_url($src_edit).'">#'.$sid.'</a>' : '#'.$sid; ?></td>
            <td><?php echo $tgt_edit ? '<a href="'.esc_url($tgt_edit).'">#'.$tid.'</a>' : '#'.$tid; ?></td>
            <td><?php echo esc_html(number_format_i18n($scr, 3)); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php if (!empty($links['orphan'])): ?>
      <p class="muted" style="margin-top:8px">Orphan Yazılar: <?php echo esc_html(implode(', ', array_map('intval', array_slice($links['orphan'],0,20)))); ?><?php echo count($links['orphan'])>20?' …':''; ?></p>
    <?php endif; ?>
  <?php else: ?>
    <p class="muted">Bağlantı önerisi bulunamadı.</p>
  <?php endif; ?>
</div>

<div class="card">
  <h2>🧾 Log (Son 120 Satır)</h2>

  <?php $aiseo_logs_nonce = wp_create_nonce('aiseo_logs_nonce'); ?>

  <div class="aiseo-log-toolbar">
    <button id="aiseo-log-refresh" class="button">🔄 Yenile</button>
    <button id="aiseo-log-clear" class="button">🧹 Temizle</button>
    <label style="margin-left:8px;display:flex;align-items:center;gap:6px;">
      <input type="checkbox" id="aiseo-log-auto"> Oto yenile (10 sn)
    </label>
    <span id="aiseo-log-status" class="muted" style="margin-left:auto;"></span>
  </div>

  <pre class="log" id="aiseo-log-box"><?php echo esc_html($log_initial); ?></pre>
</div>
</div>

<script>
(function(){
  const logBox   = document.getElementById('aiseo-log-box');
  const btnRef   = document.getElementById('aiseo-log-refresh');
  const btnClr   = document.getElementById('aiseo-log-clear');
  const chkAuto  = document.getElementById('aiseo-log-auto');
  const statusEl = document.getElementById('aiseo-log-status');
  if (!logBox || !btnRef || !btnClr) return;

  const nonce = <?php echo json_encode(wp_create_nonce('aiseo_logs_nonce')); ?>;
  const ajax  = (action, body={}) =>
    fetch(ajaxurl, {
      method: 'POST',
      headers: {'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
      body: new URLSearchParams(Object.assign({action, nonce}, body))
    }).then(r=>r.json());

  let buffer = logBox.textContent.trim().split("\n");
  let timer  = null;

  const setStatus = (txt) => { statusEl.textContent = txt || ''; };

  const appendLines = (lines) => {
    if (!Array.isArray(lines)) return;
    const diff = lines.slice(buffer.length);
    if (diff.length) {
      logBox.textContent += (logBox.textContent ? "\n" : "") + diff.join("\n");
      logBox.scrollTop = logBox.scrollHeight;
      buffer = lines;
    }
  };

  const refresh = async () => {
    try {
      const res = await ajax('aiseo_refresh_logs');
      const lines = (res && res.data && Array.isArray(res.data.lines)) ? res.data.lines : [];
      appendLines(lines);
      setStatus(lines.length ? `${lines.length} satır` : 'Kayıt yok');
    } catch(e) {
      setStatus('Hata');
    }
  };

  const clearLogs = async () => {
    if (!confirm('Log dosyasını temizlemek istiyor musun?')) return;
    setStatus('Temizleniyor…');
    try {
      await ajax('aiseo_clear_logs');
      logBox.textContent = '';
      buffer = [];
      setStatus('Temizlendi');
    } catch(e) {
      setStatus('Hata');
    }
  };

  btnRef.addEventListener('click', refresh);
  btnClr.addEventListener('click', clearLogs);

  if (chkAuto) {
    chkAuto.addEventListener('change', function() {
      if (this.checked) timer = setInterval(refresh, 10000);
      else if (timer) { clearInterval(timer); timer = null; }
    });
  }

  refresh();
})();
</script>
