<?php
/**
 * AI SEO Engine — Core: ai-diagnostics.php
 * Log analizi, sağlık kontrolleri ve otomatik düzeltme (auto-fix) kancaları.
 *
 * İşlev Grupları
 *  - JSONL Log Okuma: satır-satır güvenli, filtrelenebilir
 *  - Özet & Metrik: seviye/op bazlı sayaçlar
 *  - Sağlık Kontrolleri: OG/Twitter meta, iç link 404, cache ömrü
 *  - Auto-Fix: süresi geçen cache temizliği, basit meta önerileri
 *  - Cron bağları: ai_seo_engine/site_health
 */

if (!defined('ABSPATH')) { exit; }

// ---------------------------------------------------------
// JSONL Log Okuma Yardımcıları
// ---------------------------------------------------------
if (!function_exists('ai_seo_log_read')) {
    /**
     * JSONL log dosyasını sondan başa doğru okuyup en fazla $limit kayıt döndürür.
     * Filtreler: $level, $op, $sinceIso (ISO8601)
     * @return array<int,array>
     */
    function ai_seo_log_read(int $limit = 500, ?string $level = null, ?string $op = null, ?string $sinceIso = null): array {
        $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
        if (!$file || !file_exists($file) || $limit <= 0) return [];
        $fh = @fopen($file, 'r');
        if (!$fh) return [];
        $out = [];
        try {
            while (!feof($fh)) {
                $line = fgets($fh);
                if (!is_string($line) || $line === '') continue;
                $line = trim($line);
                if ($line === '') continue;
                $row = json_decode($line, true);
                if (!is_array($row)) continue;
                if ($level && ($row['level'] ?? '') !== $level) continue;
                if ($op && ($row['op'] ?? '') !== $op) continue;
                if ($sinceIso) {
                    $ts    = strtotime($row['ts'] ?? '');
                    $since = strtotime($sinceIso);
                    if ($ts && $since && $ts < $since) continue;
                }
                $out[] = $row;
                if (count($out) >= $limit) break;
            }
        } finally {
            @fclose($fh);
        }
        return $out;
    }
}

if (!function_exists('ai_seo_log_summary')) {
    /**
     * Basit özet: level ve op bazında sayım
     */
    function ai_seo_log_summary(int $limit = 2000, ?string $sinceIso = null): array {
        $rows = ai_seo_log_read($limit, null, null, $sinceIso);
        $levels = [];
        $ops = [];
        foreach ($rows as $r) {
            $l = $r['level'] ?? 'info';
            $o = $r['op'] ?? 'unknown';
            $levels[$l] = ($levels[$l] ?? 0) + 1;
            $ops[$o]    = ($ops[$o] ?? 0) + 1;
        }
        $sum = [ 'levels' => $levels, 'ops' => $ops, 'count' => count($rows) ];
        if (function_exists('ai_seo_log')) ai_seo_log('diag_log_summary', $sum);
        return $sum;
    }
}

// ---------------------------------------------------------
// İçerik & Meta Kontrolleri
// ---------------------------------------------------------
if (!function_exists('ai_seo_check_open_graph')) {
    /**
     * Temaya dokunmadan, post meta/öneri düzeyinde OG/Twitter önerileri üretir.
     * @return array { ok:bool, suggestions:array }
     */
    function ai_seo_check_open_graph(int $post_id): array {
        $title = get_the_title($post_id);
        $desc  = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        if (!$desc) {
            // Alternatif meta alanları
            $desc = get_post_meta($post_id, '_aioseo_description', true);
        }
        $thumb = get_the_post_thumbnail_url($post_id, 'full');
        $need  = [];
        if (!$title || mb_strlen(wp_strip_all_tags($title)) < 10) $need[] = 'og:title güçlendir';
        if (!$desc  || mb_strlen(wp_strip_all_tags($desc))  < 50) $need[] = 'og:description 50–160 karakter arası';
        if (!$thumb) $need[] = 'og:image (1200×630 önerilir)';
        $ok = empty($need);
        return [ 'ok' => $ok, 'suggestions' => $need ];
    }
}

if (!function_exists('ai_seo_check_internal_links')) {
    /**
     * İç linkleri çıkarır ve 4xx/5xx yanıtları saptar (HEAD fallback GET). Ağ masrafı vardır.
     * @return array { broken: array<url>, checked:int }
     */
    function ai_seo_check_internal_links(int $post_id, int $max_check = 20): array {
        $content = get_post_field('post_content', $post_id);
        if (!$content) return ['broken'=>[], 'checked'=>0];

        // href yakalama (tek/çift tırnak güvenli, greedy olmayan)
        preg_match_all('#href=["\']([^"\']+)#i', $content, $m);
        $urls = array_unique($m[1] ?? []);
        $home = home_url('/');

        $target = [];
        foreach ($urls as $u) {
            // Site içi mutlak veya göreli linkleri hedefle
            if (strpos($u, $home) === 0 || (strpos($u, 'http') !== 0 && strpos($u, 'mailto:') !== 0 && strpos($u, 'tel:') !== 0)) {
                $abs = (strpos($u, 'http') === 0) ? $u : rtrim($home, '/') . '/' . ltrim($u, '/');
                $target[] = $abs;
            }
            if (count($target) >= $max_check) break;
        }

        $broken = [];
        foreach ($target as $url) {
            $res  = wp_remote_head($url, ['timeout'=>5, 'redirection'=>2]);
            $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
            if ($code === 0 || $code >= 400) {
                // GET ile tekrar dene
                $res2  = wp_remote_get($url, ['timeout'=>5, 'redirection'=>2]);
                $code2 = is_wp_error($res2) ? 0 : (int) wp_remote_retrieve_response_code($res2);
                if ($code2 === 0 || $code2 >= 400) $broken[] = $url;
            }
        }
        return ['broken'=>$broken, 'checked'=>count($target)];
    }
}

// ---------------------------------------------------------
// Cache & Auto-Fix
// ---------------------------------------------------------
if (!function_exists('ai_seo_autofix_expired_cache')) {
    /**
     * AI_SEO_CACHE_DIR altında süresi geçen dosyaları temizler.
     */
    function ai_seo_autofix_expired_cache(): array {
        if (!defined('AI_SEO_CACHE_DIR')) return ['cleared'=>0];
        $dir = AI_SEO_CACHE_DIR;
        if (!is_dir($dir)) return ['cleared'=>0];
        $cleared = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            if (substr($file->getFilename(), -12) !== '.cache.json') continue;
            $raw  = @file_get_contents($file->getPathname());
            $data = $raw ? json_decode($raw, true) : null;
            $exp  = (int)($data['expire'] ?? 0);
            if ($exp > 0 && $exp < time()) {
                if (@unlink($file->getPathname())) $cleared++;
            }
        }
        if (function_exists('ai_seo_log')) ai_seo_log('autofix_expired_cache', ['cleared'=>$cleared]);
        return ['cleared'=>$cleared];
    }
}

if (!function_exists('ai_seo_autofix_meta_suggestions')) {
    /**
     * OG/Twitter iyileştirme önerilerini post meta altına not eder (tema çıkışını zorlamaz).
     */
    function ai_seo_autofix_meta_suggestions(int $post_id): array {
        $og = ai_seo_check_open_graph($post_id);
        if ($og['ok']) return ['saved'=>false, 'suggestions'=>[]];
        update_post_meta($post_id, '_ai_seo_og_suggestions', $og['suggestions']);
        if (function_exists('ai_seo_log')) ai_seo_log('autofix_meta_suggestions', ['post_id'=>$post_id, 'suggestions'=>$og['suggestions']]);
        return ['saved'=>true, 'suggestions'=>$og['suggestions']];
    }
}

// ---------------------------------------------------------
// Site Sağlığı — Cron Entegrasyonu
// ---------------------------------------------------------
if (!function_exists('ai_seo_diag_site_health')) {
    /**
     * Haftalık rapor: log özeti + basit taramalar.
     */
    function ai_seo_diag_site_health(): void {
        $summary = ai_seo_log_summary(2000, gmdate('c', time() - 7*24*3600));
        $report  = [ 'summary'=>$summary, 'checks'=>[] ];

        // 1) Cache temizlik
        $report['checks']['expired_cache'] = ai_seo_autofix_expired_cache();

        // 2) Son 10 yazıda OG önerileri ve 404 iç link kontrolü (hafif tarama)
        $q = new WP_Query([
            'post_type'      => ['post'],
            'post_status'    => ['publish'],
            'posts_per_page' => 10,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        ]);
        if ($q->have_posts()) {
            $posts = [];
            foreach ($q->posts as $p) {
                $pid = (int)$p->ID;
                $og  = ai_seo_autofix_meta_suggestions($pid);
                $lnk = ai_seo_check_internal_links($pid, 12);
                $posts[] = [ 'id'=>$pid, 'og_saved'=>$og['saved'], 'og_need'=>$og['suggestions'], 'broken'=>$lnk['broken'] ];
            }
            $report['checks']['latest_posts'] = $posts;
        }
        wp_reset_postdata();

        if (function_exists('ai_seo_log')) ai_seo_log('site_health_report', $report);
    }
}
add_action('ai_seo_engine/site_health', 'ai_seo_diag_site_health');

// ---------------------------------------------------------
// WP-CLI (opsiyonel)
// ---------------------------------------------------------
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('ai-seo diag', function ($args, $assoc) {
        $since = $assoc['since'] ?? null; // ISO8601
        $sum = ai_seo_log_summary(2000, $since);
        WP_CLI::log('AI SEO — Log Summary: ' . json_encode($sum));
        ai_seo_diag_site_health();
        WP_CLI::success('AI SEO — Site health job queued/logged.');
    });
}

/* =======================================================================
 *  Admin’de yeniden kullanılabilir: Append-mode Log Panel (Flicker’sız)
 *  - Bu fonksiyon sadece is_admin() ve manage_options altında çağrılmalı.
 *  - insights.php’deki AJAX uçlarını kullanır (yoksa burada kaydeder).
 * =======================================================================
 */
if (!function_exists('aiseo_render_log_panel')) {
    /**
     * Panelde canlı log bileşeni (append-mode, flicker’sız)
     * @param string $suffix Aynı sayfada birden çok panel için benzersiz ID eki
     */
    function aiseo_render_log_panel(string $suffix = 'diag'): void {
        if (!is_admin() || !current_user_can('manage_options')) return;

        // İlk yükleme için son 120 satır
        $file = defined('AISEO_LOG_FILE') ? AISEO_LOG_FILE : '';
        $arr  = ($file && file_exists($file)) ? (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $arr  = array_slice($arr, -120);
        $init = $arr ? implode("\n", $arr) : '';
        $cnt  = count($arr);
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

/* ============================================================
 * AJAX endpoint’ler — daha önce kayıtlı değilse kaydet
 * (insights.php’de zaten varsa dokunmaz)
 * ============================================================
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

/* ============================================================
 *  MINI SYSTEM HEALTH — REST & SERP altı gösterge
 * ============================================================ */
if (!function_exists('ai_seo_diag_get_health_level')) {
    /**
     * Son log özetine göre sistem sağlığı belirler (green/yellow/red)
     */
    function ai_seo_diag_get_health_level(): array {
        $sum = ai_seo_log_summary(1000);
        $err = (int)($sum['levels']['error'] ?? 0);
        $lvl = $err > 5 ? 'red' : ($err > 2 ? 'yellow' : 'green');
        return [
            'ok'     => true,
            'level'  => $lvl,
            'errors' => $err,
            'summary'=> $sum['levels'],
        ];
    }
}

/**
 * AJAX: /wp-admin/admin-ajax.php?action=aiseo_system_health
 */
if (!has_action('wp_ajax_aiseo_system_health')) {
    add_action('wp_ajax_aiseo_system_health', function(){
        if (!current_user_can('manage_options')) wp_die('⛔');
        wp_send_json_success(ai_seo_diag_get_health_level());
    });
}
