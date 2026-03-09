<?php
/**
 * AI SEO Engine — Telemetry Core
 * Kullanıcı etkileşimleri, CTR, bounce ve dwell time gibi metrikleri izler.
 * - Her zaman array döner, fatal/TypeError üretmez.
 * - PHP 7.4–8.3 uyumlu.
 */

if (!defined('ABSPATH')) { exit; }

/* ------------------------------------------------------------
 * Güvenli yardımcılar
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_safe_int')) {
    function ai_seo_safe_int($v, int $def = 0): int {
        return is_numeric($v) ? (int)$v : $def;
    }
}
if (!function_exists('ai_seo_safe_float')) {
    function ai_seo_safe_float($v, float $def = 0.0): float {
        return is_numeric($v) ? (float)$v : $def;
    }
}

/* ------------------------------------------------------------
 * Telemetry data kaynağı (örnek veri simülasyonu)
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_telemetry_collect')) {
    function ai_seo_telemetry_collect(array $args = []): array {
        // Eğer gerçek veri yoksa sahte örnek üret
        $now = date('Y-m-d H:i:s');
        return [
            'timestamp'  => $now,
            'sessions'   => rand(150, 600),
            'pageviews'  => rand(600, 2000),
            'clicks'     => rand(300, 1000),
            'impressions'=> rand(1000, 5000),
            'avg_dwell'  => rand(20, 120),   // saniye
            'bounce'     => rand(20, 60),    // %
            'ctr'        => rand(3, 15),     // %
            'conversion' => rand(1, 7),      // %
            'errors'     => rand(0, 5),
        ];
    }
}

/* ------------------------------------------------------------
 * Telemetry snapshot üretici (cache destekli)
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_telemetry_snapshot')) {
    /**
     * Güncel telemetriyi döner (her zaman array)
     * @param array $args  (örnek: ['scope'=>'daily'])
     * @return array
     */
    function ai_seo_telemetry_snapshot(array $args = []): array {
        try {
            $key = ['telemetry_snapshot' => $args];
            $ttl = 300; // 5 dk cache

            $data = ai_seo_cache_remember($key, $ttl, function () use ($args) {
                return ai_seo_telemetry_collect($args);
            });

            if (!is_array($data)) {
                if (function_exists('aiseo_log')) {
                    aiseo_log('Telemetry snapshot null döndü', 'telemetry');
                }
                return [
                    'timestamp'  => date('Y-m-d H:i:s'),
                    'sessions'   => 0,
                    'pageviews'  => 0,
                    'clicks'     => 0,
                    'impressions'=> 0,
                    'avg_dwell'  => 0,
                    'bounce'     => 0,
                    'ctr'        => 0,
                    'conversion' => 0,
                    'errors'     => 0,
                ];
            }

            // Tip güvenliği: her alan numeric olmalı
            foreach (['sessions','pageviews','clicks','impressions','avg_dwell','bounce','ctr','conversion','errors'] as $f) {
                if (!isset($data[$f]) || !is_numeric($data[$f])) {
                    $data[$f] = 0;
                }
            }

            return $data;
        } catch (Throwable $e) {
            if (function_exists('aiseo_log')) {
                aiseo_log('Telemetry snapshot error: ' . $e->getMessage(), 'telemetry');
            }
            // Fatal yerine boş array
            return [
                'timestamp'  => date('Y-m-d H:i:s'),
                'sessions'   => 0,
                'pageviews'  => 0,
                'clicks'     => 0,
                'impressions'=> 0,
                'avg_dwell'  => 0,
                'bounce'     => 0,
                'ctr'        => 0,
                'conversion' => 0,
                'errors'     => 0,
            ];
        }
    }
}

/* ------------------------------------------------------------
 * Telemetry health snapshot (özet)
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_telemetry_health')) {
    function ai_seo_telemetry_health(): array {
        $snap = ai_seo_telemetry_snapshot();
        $ok = ($snap['errors'] ?? 0) < 5;
        return [
            'ok'              => $ok,
            'status'          => $ok ? 'healthy' : 'issues',
            'active_sessions' => $snap['sessions'] ?? 0,
            'avg_ctr'         => $snap['ctr'] ?? 0,
            'bounce'          => $snap['bounce'] ?? 0,
        ];
    }
}

/* ------------------------------------------------------------
 * Log Telemetry
 * ------------------------------------------------------------ */
if (!function_exists('ai_seo_telemetry_log')) {
    function ai_seo_telemetry_log(string $message, array $context = []): void {
        if (function_exists('aiseo_log')) {
            $ctx = $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';
            aiseo_log($message . ' ' . $ctx, 'telemetry');
        }
    }
}

/* =======================================================================
 *  Admin’de yeniden kullanılabilir: Append-mode Log Panel (Flicker’sız)
 *  - insights/diagnostics ile aynı uçları kullanır.
 *  - Bu dosya yalnızca çağrıldıysa panel üretir; otomatik render etmez.
 * =======================================================================
 */

/**
 * Eğer daha önce tanımlanmadıysa, panel bileşenini tanımla (diagnostics ile aynı).
 * insights.php veya ai-diagnostics.php zaten tanımladıysa tekrar tanımlamayız.
 */
if (!function_exists('aiseo_render_log_panel')) {
    /**
     * Panelde canlı log bileşeni (append-mode, flicker’sız)
     * @param string $suffix Aynı sayfada birden çok panel için benzersiz ID eki
     */
    function aiseo_render_log_panel(string $suffix = 'telemetry'): void {
        if (!is_admin() || !current_user_can('manage_options')) return;

        $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
        $arr  = ($file && file_exists($file)) ? (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $arr  = array_slice($arr, -120);
        $init = $arr ? implode("\n", $arr) : '';
        $nonce = wp_create_nonce('aiseo_logs_nonce');

        $box   = 'aiseo-log-box-'    . $suffix;
        $btnR  = 'aiseo-log-refresh-' . $suffix;
        $btnC  = 'aiseo-log-clear-'   . $suffix;
        $chkA  = 'aiseo-log-auto-'    . $suffix;
        $stat  = 'aiseo-log-status-'  . $suffix;
        ?>
        <div class="card">
          <h2>🧾 Log (Son 120 Satır)</h2>
          <div class="aiseo-log-toolbar" style="display:flex;gap:8px;align-items:center;margin:8px 0">
            <button id="<?php echo esc_attr($btnR); ?>" class="button">🔄 Yenile</button>
            <button id="<?php echo esc_attr($btnC); ?>" class="button">🧹 Temizle</button>
            <label style="margin-left:8px;display:flex;align-items:center;gap:6px;">
              <input type="checkbox" id="<?php echo esc_attr($chkA); ?>"> Oto yenile (10 sn)
            </label>
            <span id="<?php echo esc_attr($stat); ?>" class="muted" style="margin-left:auto;"></span>
          </div>
          <pre class="log" id="<?php echo esc_attr($box); ?>" style="background:#0b1020;color:#aee2ff;border-radius:8px;padding:10px;height:240px;overflow:auto;"><?php echo esc_html($init); ?></pre>
        </div>

        <script>
        (function(){
          const logBox   = document.getElementById('<?php echo esc_js($box); ?>');
          const btnRef   = document.getElementById('<?php echo esc_js($btnR); ?>');
          const btnClr   = document.getElementById('<?php echo esc_js($btnC); ?>');
          const chkAuto  = document.getElementById('<?php echo esc_js($chkA); ?>');
          const statusEl = document.getElementById('<?php echo esc_js($stat); ?>');
          if (!logBox || !btnRef || !btnClr || !statusEl) return;

          const nonce = <?php echo json_encode($nonce); ?>;
          const ajax  = (action, body={}) =>
            fetch(ajaxurl, {
              method: 'POST',
              headers: {'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
              body: new URLSearchParams(Object.assign({action, nonce}, body))
            }).then(r=>r.json());

          let buffer = logBox.textContent.trim() ? logBox.textContent.trim().split("\n") : [];
          let timer  = null;
          const setStatus = (t)=> statusEl.textContent = t || '';

          const appendLines = (lines) => {
            if (!Array.isArray(lines)) return;
            const diff = lines.slice(buffer.length);
            if (diff.length) {
              logBox.textContent += (logBox.textContent ? "\n" : "") + diff.join("\n");
              logBox.scrollTop = logBox.scrollHeight;
              buffer = lines;
            } else if (lines.length < buffer.length) {
              // Dosya temizlenmiş → baştan yaz
              logBox.textContent = lines.join("\n");
              logBox.scrollTop = logBox.scrollHeight;
              buffer = lines;
            }
          };

          const refresh = async () => {
            setStatus('Yükleniyor…');
            try {
              const res   = await ajax('aiseo_refresh_logs');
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
            chkAuto.addEventListener('change', function(){
              if (this.checked) { timer = setInterval(refresh, 10000); refresh(); }
              else if (timer) { clearInterval(timer); timer = null; }
            });
          }

          // İlk yüklemede bir kez yenile
          refresh();
        })();
        </script>
        <?php
    }
}

/**
 * Ortak AJAX uçları — daha önce kayıtlı değilse kaydet.
 * (insights/diagnostics kaydettiyse tekrar kayıt edilmez)
 */
if (!has_action('wp_ajax_aiseo_refresh_logs')) {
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
}
if (!has_action('wp_ajax_aiseo_clear_logs')) {
    add_action('wp_ajax_aiseo_clear_logs', function () {
        if (!current_user_can('manage_options')) wp_die('⛔');
        check_ajax_referer('aiseo_logs_nonce', 'nonce');

        $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
        if ($file && file_exists($file)) @file_put_contents($file, '');
        wp_send_json_success(['ok' => true]);
    });
}

/**
 * Bu dosyayı kullanan admin ekranında log paneli göstermek için:
 * aiseo_telemetry_render_log_panel();
 */
if (!function_exists('aiseo_telemetry_render_log_panel')) {
    function aiseo_telemetry_render_log_panel(): void {
        if (!function_exists('aiseo_render_log_panel')) return;
        aiseo_render_log_panel('telemetry');
    }
}
/* =======================================================================
 * 📊 Telemetry Snapshot Panel (Flicker-Free + Renkli Progress)
 * ======================================================================= */
if (!function_exists('aiseo_telemetry_render_snapshot_panel')) {
    function aiseo_telemetry_render_snapshot_panel(): void {
        if (!is_admin() || !current_user_can('manage_options')) return;
        $data  = ai_seo_telemetry_snapshot();
        $nonce = wp_create_nonce('aiseo_telemetry');
        ?>
        <div class="card" style="margin-top:16px;">
          <h2>📊 Telemetry Snapshot</h2>
          <table class="aiseo-telemetry-table" style="width:100%;border-collapse:collapse;font-family:system-ui,sans-serif;">
            <tr><th align="left">Metrik</th><th align="right" style="width:60px;">%</th><th align="right">Bar</th></tr>
            <?php foreach ([
              'ctr'=>'🎯 CTR',
              'bounce'=>'↩️ Bounce',
              'conversion'=>'⚙️ Dönüşüm',
              'errors'=>'🚫 Hata'
            ] as $k=>$label): ?>
              <tr>
                <td><?php echo esc_html($label); ?></td>
                <td align="right" data-val="<?php echo esc_attr($k); ?>"><?php echo esc_html($data[$k]); ?></td>
                <td>
                  <div class="bar"><div class="fill" data-bar="<?php echo esc_attr($k); ?>"></div></div>
                </td>
              </tr>
            <?php endforeach; ?>
          </table>
          <div style="margin-top:6px;font-size:12px;color:#777;">
            Son güncelleme: <span id="aiseo-ts"><?php echo esc_html($data['timestamp']); ?></span>
          </div>
          <div style="margin-top:8px;">
            <button type="button" class="button" id="aiseo-telemetry-refresh">🔄 Yenile</button>
            <label style="margin-left:6px;">
              <input type="checkbox" id="aiseo-telemetry-auto"> Oto yenile (10 sn)
            </label>
          </div>
        </div>

        <style>
          .bar{width:100%;height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;}
          .fill{height:8px;width:0%;transition:width .4s ease;}
          .fill.ok{background:#22c55e;}
          .fill.warn{background:#eab308;}
          .fill.err{background:#ef4444;}
          .aiseo-telemetry-table td{padding:4px 0;}
        </style>

        <script>
        (function($){
          const btn=$('#aiseo-telemetry-refresh');
          const chk=$('#aiseo-telemetry-auto');
          const ts=$('#aiseo-ts');
          let timer=null, lastData={};

          function colorize(key,val){
            let cls='ok';
            if(key==='ctr') cls=val<5?'err':val<10?'warn':'ok';
            if(key==='bounce') cls=val>60?'err':val>45?'warn':'ok';
            if(key==='conversion') cls=val<2?'err':val<4?'warn':'ok';
            if(key==='errors') cls=val>3?'err':val>0?'warn':'ok';
            return cls;
          }

          function flickerSafeUpdate(d){
            for(const k in d){
              const v=parseFloat(d[k])||0;
              const cell=$('[data-val="'+k+'"]');
              const bar=$('[data-bar="'+k+'"]');
              if(cell.length && cell.text()!=v) cell.text(v);
              const cls=colorize(k,v);
              const perc=Math.min(100,Math.abs(k==='errors'?v*10:v));
              bar.removeClass('ok warn err').addClass(cls)
                 .css('width',perc+'%');
            }
            ts.text(d.timestamp||'');
          }

          function refresh(){
            $.post(ajaxurl,{action:'aiseo_telemetry_refresh',_ajax_nonce:'<?php echo $nonce; ?>'})
            .done(res=>{
              if(res.success && res.data){
                flickerSafeUpdate(res.data);
                lastData=res.data;
              } else if(Object.keys(lastData).length){
                flickerSafeUpdate(lastData);
              }
            })
            .fail(()=>{
              if(Object.keys(lastData).length){
                flickerSafeUpdate(lastData);
              }
            });
          }

          btn.on('click',refresh);
          chk.on('change',function(){
            if(this.checked){timer=setInterval(refresh,10000);refresh();}
            else{clearInterval(timer);}
          });
          refresh();
        })(jQuery);
        </script>
        <?php
    }
}

/* ✅ AJAX uç: Telemetry yenile */
if (!has_action('wp_ajax_aiseo_telemetry_refresh')) {
    add_action('wp_ajax_aiseo_telemetry_refresh', function () {
        check_ajax_referer('aiseo_telemetry','_ajax_nonce');
        wp_send_json_success(ai_seo_telemetry_snapshot());
    });
}

/* ✅ Flicker koruması — log, diagnostics, telemetry üçü de görünür kalır */
add_action('admin_footer', function(){
  ?>
  <script>
  (function($){
    const safes=['#aiseo-log-view','[id^="aiseo-log-box-"]'];
    safes.forEach(sel=>{
      const el=$(sel);
      if(!el.length) return;
      let last=el.text();
      $(document).on('ajaxSuccess',function(e,xhr,opts){
        if(opts && opts.data && (opts.data.includes('aiseo_refresh_logs')||opts.data.includes('aiseo_log_tail'))){
          const t=el.text();
          if(!t.trim()) el.text(last); else last=t;
        }
      });
    });
  })(jQuery);
  </script>
  <?php
});
