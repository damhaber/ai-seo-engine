<?php
/**
 * 🧠 AI SEO Engine – Optimize Kartı
 * Bu dosya sadece insights sekmesinde panel.php tarafından çağrılır.
 */
if (!defined('ABSPATH')) exit;

$__a_i_nonce = wp_create_nonce('ai_seo_engine_panel');
?>
<div class="aiseo-insights-inject" data-ai-root="1" style="margin-top:28px;">
  <hr style="margin:28px 0;border-top:2px solid #e5e7eb;">
  <div class="aiseo-card">
    <h2>🧠 Yapay Zeka Optimize Edici</h2>
    <p>Seçili içerik için başlık, meta, schema, FAQ ve yeniden yazma (rewrite) işlemlerini çalıştır.</p>

    <form id="aiopt-form" onsubmit="return false;"
          style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
      <input type="number" name="post_id" id="aiopt-postid" placeholder="Post ID gir" style="width:140px;">
      <button class="button button-primary" type="button" onclick="AISEO_optimize('meta')">AI Optimize Et</button>
      <button class="button" type="button" onclick="AISEO_optimize('schema')">Schema Yenile</button>
      <button class="button" type="button" onclick="AISEO_optimize('faq')">FAQ Oluştur</button>
      <button class="button" type="button" onclick="AISEO_optimize('rewrite')">Yeniden Yaz</button>
    </form>

    <div id="aiopt-metrics" class="aiseo-metrics"></div>
    <pre id="aiopt-result" class="aiseo-log" style="margin-top:10px;height:260px;">AI hazır bekliyor...</pre>
  </div>
</div>

<script>
(function($){
  window.AISEO = window.AISEO || {
    ajax: "<?php echo esc_js(admin_url('admin-ajax.php')); ?>",
    nonce: "<?php echo esc_js($__a_i_nonce); ?>"
  };

  function esc(s){ return $('<div>').text(String(s||'')).html(); }

  function diffLines(oldText,newText){
    const oldArr = String(oldText||'').split(/\r?\n/),
          newArr = String(newText||'').split(/\r?\n/);
    let html=''; const max=Math.max(oldArr.length,newArr.length);
    for(let i=0;i<max;i++){
      const a=oldArr[i]||'', b=newArr[i]||'';
      if(a===b) html+=`<div style="color:#9ca3af;">${esc(a)}</div>`;
      else{
        if(a) html+=`<div style="background:#fee2e2;color:#b91c1c;">− ${esc(a)}</div>`;
        if(b) html+=`<div style="background:#dcfce7;color:#166534;">+ ${esc(b)}</div>`;
      }
    }
    return `<div style="font-family:monospace;font-size:13px;line-height:1.45;border:1px solid #ddd;border-radius:6px;padding:8px;background:#fff;max-height:260px;overflow:auto;">${html}</div>`;
  }

  function safeGetContent(id){
    return $.get(AISEO.ajax,{
      action:'ai_seo_fetch_post',_wpnonce:AISEO.nonce,post_id:id
    }).then(r=>(r&&r.success?(r.data||''):'' ));
  }

  window.AISEO_undo=function(id){
    if(!confirm('Orijinal içeriğe dönmek istediğine emin misin?')) return;
    const box=$('#aiopt-result'), met=$('#aiopt-metrics');
    box.text('↻ Geri yükleniyor...');
    $.post(AISEO.ajax,{action:'ai_seo_undo_rewrite',_wpnonce:AISEO.nonce,post_id:id},r=>{
      if(r&&r.success){
        met.html(`<span style="color:#166534;">✅ Orijinal içerik geri yüklendi.</span>`);
        box.text('Tamamlandı.');
      }else{
        met.html(`<span style="color:#b91c1c;">❌ Geri yükleme başarısız.</span>`);
        box.text('Hata.');
      }
    });
  };

  window.AISEO_optimize=async function(mode){
    const id=$('#aiopt-postid').val(),
          box=$('#aiopt-result'),
          met=$('#aiopt-metrics');
    if(!id){alert('Lütfen Post ID gir.');return;}
    met.text(''); box.text('⏳ İşleniyor...');
    let before=''; if(mode==='rewrite') before=await safeGetContent(id);
    const t0=performance.now();

    $.post(AISEO.ajax,{
      action:'ai_seo_optimize_post',_wpnonce:AISEO.nonce,post_id:id,mode:mode
    },async function(r){
      const dur=Math.round(performance.now()-t0);
      if(!r||!r.success){
        met.html(`<span style="color:#b91c1c;">❌ Hata</span> • ${dur} ms`);
        box.text('❌ Hata: '+(r&&r.data?r.data:'Bilinmiyor'));
        return;
      }
      const tokens=(r.data&&r.data.metrics&&(r.data.metrics.tokens??r.data.metrics.total_tokens))||'',
            tokenTxt=tokens?` • 🧮 ${tokens} tok`:'';
      met.html(`🕑 ${dur} ms${tokenTxt}`);

      if(mode==='rewrite'){
        if(r.data.rewritten){
          const after=await safeGetContent(id);
          const diffHTML=diffLines(before,after);
          box.html(`
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
              <h4 style="margin:0;">📝 Rewrite farkı (Post #${id})</h4>
              <button class="button" onclick="AISEO_undo(${id})">↻ Orijinale Dön</button>
            </div>${diffHTML}`);
        }else box.text('⚠️ Rewrite işlemi sonuç döndürmedi.');
      } else box.text(JSON.stringify(r.data,null,2));
    }).fail(xhr=>{
      met.html(`<span style="color:#b91c1c;">❌ Ağ</span> • ${xhr.status||0}`);
      box.text('❌ Ağ hatası: '+(xhr.status||0));
    });
  };
})(jQuery);
</script>
<!-- ===========================================================
 📈 AI İstatistikleri (Optimize Kartı altına)
=========================================================== -->
<div class="aiseo-card" style="margin-top:20px;">
  <h2>📈 AI İstatistikleri</h2>
  <p>Son 250 işlemden derlenen performans metrikleri</p>

  <table id="aiopt-stats" class="widefat striped" style="margin-top:8px;">
    <thead>
      <tr>
        <th scope="col" style="width:25%;">Metrik</th>
        <th scope="col">Değer</th>
      </tr>
    </thead>
    <tbody>
      <tr><td>⏱️ Ortalama Süre (ms)</td><td id="stat-duration">–</td></tr>
      <tr><td>🧮 Ortalama Token</td><td id="stat-tokens">–</td></tr>
      <tr><td>✅ Başarı Oranı</td><td id="stat-success">–</td></tr>
      <tr><td>⚙️ Toplam İşlem</td><td id="stat-total">–</td></tr>
      <tr><td>📅 Son Güncelleme</td><td id="stat-updated">–</td></tr>
    </tbody>
  </table>
</div>

<script>
(function($){
  const endpoint = "<?php echo esc_js(admin_url('admin-ajax.php')); ?>";
  const nonce    = "<?php echo esc_js($__a_i_nonce); ?>";

  function loadStats(){
    $.post(endpoint, { action:'aiopt_stats', _wpnonce:nonce })
      .done(r=>{
        if(r.success && r.data){
          $('#stat-duration').text(r.data.avg_duration+' ms');
          $('#stat-tokens').text(r.data.avg_tokens);
          $('#stat-success').text(r.data.success_rate+' %');
          $('#stat-total').text(r.data.total);
          $('#stat-updated').text(new Date().toLocaleTimeString());
        } else {
          $('#stat-updated').text('⚠️ Hata');
        }
      })
      .fail(()=>$('#stat-updated').text('❌ Bağlantı hatası'));
  }

  $(document).ready(()=>{
    loadStats();
    setInterval(loadStats, 30000);
  });
})(jQuery);
</script>
<!-- ===========================================================
 📈 AI Performans Grafikleri (istatistik tablosu altı)
=========================================================== -->
<div class="aiseo-card" style="margin-top:20px;">
  <h2>📊 AI Performans Grafikleri</h2>
  <p>Son 10 ölçümün ortalama süresi, token sayısı ve başarı oranı</p>
  <canvas id="aiopt-chart" style="max-width:100%;height:320px;"></canvas>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function($){
  const endpoint = "<?php echo esc_js(admin_url('admin-ajax.php')); ?>";
  const nonce = "<?php echo esc_js($__a_i_nonce); ?>";
  const ctx = document.getElementById('aiopt-chart').getContext('2d');
  let history = [];

  const chart = new Chart(ctx, {
    type: 'line',
    data: {
      labels: [],
      datasets: [
        { label:'Süre (ms)', data:[], borderColor:'#3b82f6', backgroundColor:'rgba(59,130,246,0.2)', tension:0.3 },
        { label:'Token', data:[], borderColor:'#16a34a', backgroundColor:'rgba(22,163,74,0.2)', tension:0.3 },
        { label:'Başarı (%)', data:[], borderColor:'#f59e0b', backgroundColor:'rgba(245,158,11,0.2)', tension:0.3 }
      ]
    },
    options: {
      responsive:true,
      scales: {
        y: { beginAtZero:true },
        x: { ticks:{ color:'#444' } }
      },
      plugins:{
        legend:{ position:'top', labels:{ boxWidth:12, color:'#333' } },
        tooltip:{ mode:'index', intersect:false }
      }
    }
  });

  function loadStats(){
    $.post(endpoint, {action:'aiopt_stats', _wpnonce:nonce})
      .done(r=>{
        if(r.success && r.data){
          const now = new Date().toLocaleTimeString();
          const d = r.data;
          history.push({t:now, dur:d.avg_duration, tok:d.avg_tokens, suc:d.success_rate});
          if(history.length>10) history.shift();
          chart.data.labels = history.map(x=>x.t);
          chart.data.datasets[0].data = history.map(x=>x.dur);
          chart.data.datasets[1].data = history.map(x=>x.tok);
          chart.data.datasets[2].data = history.map(x=>x.suc);
          chart.update();
        }
      });
  }

  $(document).ready(()=>{
    loadStats();
    setInterval(loadStats,30000);
  });
})(jQuery);
</script>
