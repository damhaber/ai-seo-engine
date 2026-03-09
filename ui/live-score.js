(function(){
  // Admin menü veya frontend’de #ai-live-score varsa ortalama skoru çeker.
  const el = document.getElementById('ai-live-score');
  if(!el) return;

  function fmt(n){ try{ return (Math.round(n*10)/10).toFixed(1);}catch(e){return '0.0';} }

  async function refresh(){
    try{
      const url = (window.wpApiSettings && window.wpApiSettings.root ? window.wpApiSettings.root : '/wp-json/') + 'ai-seo/v1/scores?limit=10';
      const resp = await fetch(url, {credentials:'include'});
      if(!resp.ok) throw new Error('HTTP '+resp.status);
      const data = await resp.json();
      const avg = (data && data.average && typeof data.average.total==='number') ? data.average.total : 0;
      el.innerHTML = '<div class="ai-live-score-pill">SEO Avg: <b>'+fmt(avg)+'</b></div>';
    }catch(e){
      el.innerHTML = '<div class="ai-live-score-pill ai-live-score-warn">SEO Avg: <b>—</b></div>';
    }
  }

  setInterval(refresh, 30000);
  refresh();
})();
