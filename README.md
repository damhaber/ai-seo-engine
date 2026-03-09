📘 /masal-panel/modules/ai-seo-engine/README.md
# 🧠 AI SEO Engine — Masal Panel Module

**Sürüm:** 1.0.0  
**Kod Adı:** “Insight Core”  
**Uyumluluk:** WordPress 6.x — PHP 8.1–8.3  
**Yazar:** Masal Panel / Damhaber AI Systems

---

## 🚀 Genel Tanım

AI SEO Engine, WordPress içeriklerini **tam otomatik analiz eden, sıralama tahmini yapan ve SEO puanını ölçen** yapay zekâ motorudur.  
Masal Panel altyapısına gömülüdür ve tüm AI içerik modülleri (örn. `ai-article-generator`, `ai-news-engine`) tarafından **ortak SEO değerlendirme katmanı** olarak kullanılır.

---

## 🧩 Dosya Yapısı



/masal-panel/modules/ai-seo-engine/
│
├── core/
│ ├── ai-log.php → JSONL log sistemi
│ ├── ai-cache.php → AI sonuçlarını dosya bazlı önbelleğe alır
│ ├── rate-limit.php → API hız limiti ve sorgu kotası
│ ├── ai-diagnostics.php → Log analizi, site health, auto-fix, 404 denetimi
│ └── ai-telemetry.php → Telemetry snapshot (CTR, Bounce, Conversion)
│
├── algorithms/
│ ├── serp/
│ │ ├── driver.php → Çoklu SERP sağlayıcı yöneticisi
│ │ ├── google.php → Google BERT + Gemini
│ │ ├── bing.php → Bing GPT
│ │ ├── baidu.php → Baidu MatrixNet (Çin pazarı)
│ │ ├── yandex.php → Yandex Metrica / Turbo
│ │ ├── naver.php → Naver / Kore – Japonya pazarı
│ │ └── universal.php → Görsel / video / haber SERP birleştirici
│ │
│ ├── entity-graph.php → Named Entity + Topic Graph analizi
│ ├── cluster.php → Topic cluster & pillar page haritası
│ ├── link-engine.php → İç bağlantı (internal link) motoru
│ ├── readability.php → Flesch, Gunning Fog, ton analizi
│ ├── gap-finder.php → Content gap (rakip boşluk) analizi
│ ├── scoring.php → Genel SEO puanlama (0–100)
│ └── tone-matcher.php → Marka uyumlu ton üretimi (AI)
│
├── algorithms/schema/
│ ├── article.php → NewsArticle / BlogPosting şeması
│ ├── product.php → Product + Offer + Review schema
│ ├── video.php → VideoObject
│ ├── howto.php → HowTo schema
│ ├── faq.php → FAQPage
│ ├── organization.php → SiteOrganization / Logo / ContactPoint
│ └── graph.php → Tüm schema türlerini tek JSON-LD graph’a bağlar
│
├── integrations/
│ ├── ai-generator-bridge.php → AI Article Generator köprüsü
│ ├── rest-api.php → /wp-json/ai-seo/v1/... endpointleri
│ ├── search-console.php → Google Search Console verisi
│ ├── bing-webmaster.php → Bing Webmaster API
│ ├── analytics-bridge.php → GA4 / Matomo / Clicky bağlayıcı
│ ├── cloudflare-insights.php → Cloudflare performans metrikleri
│ └── social-graph.php → OpenGraph + TwitterCard + LinkedIn meta
│
├── ui/
│ ├── settings.php → API anahtarları & modül seçenekleri
│ ├── insights.php → Sitewide SEO rapor tablosu
│ ├── style.css → Panel arayüz stili
│ └── live-score.js → Canlı puanlama & yenileme döngüsü
│
├── logs/
│ └── ai-seo-engine.log → JSONL log (tüm olaylar, hata + info)
│
├── panel.php → Yönetici paneli (Diagnostics + Telemetry + Health)
├── ai-seo-engine.php → Ana yükleyici (plugin entry)
└── README.md → Bu belge


---

## ⚙️ Özellikler

| Kategori | Açıklama |
|-----------|-----------|
| **Log Motoru** | JSONL formatında, timestamp + op + level içeren olay log’u. |
| **Diagnostics** | Cache temizliği, OG meta kontrolü, kırık link tespiti, auto-fix. |
| **Telemetry** | CTR / Bounce / Conversion oranları + animasyonlu bar grafiği. |
| **SERP Driver** | Google, Bing, Yandex, Baidu, Naver ve Universal birleşimi. |
| **Schema Engine** | Article / Product / Video / FAQ / HowTo / Organization JSON-LD üretir. |
| **Integrations** | Search Console, GA4, Cloudflare, sosyal ağ önizlemeleri. |
| **REST API** | `/wp-json/ai-seo/v1/*` uç noktaları ile AI SEO servislerine dış erişim. |
| **Bridge** | AI Article Generator modülüne doğrudan bağlanır (fetch + analyze). |
| **Panel UI** | Sağ panelde Diagnostics, Telemetry ve Export CSV kartları. |
| **Mini Health Bar** | REST Health & SERP butonlarının altında canlı 🟢🟡🔴 gösterge. |

---

## 🔌 Entegrasyon — AI Article Generator ile

AI Article Generator modülü `ai-generator-bridge.php` üzerinden bu motora bağlanır.  
Makale oluşturulduğunda:
```php
do_action('ai_seo_engine/analyze_post', $post_id);


çağrısı yapılır ve SEO Engine:

Başlık, içerik, özet ve meta verileri okur.

readability.php ve scoring.php dosyalarını çalıştırır.

AI destekli puanlama (0–100) üretir.

ai_seo_score meta alanına kaydeder.

Telemetry’ye CTR/Bounce verisini push eder.

🧭 Panel Akışı

Log Kartı → Son 200 satır, otomatik yenileme.

Diagnostics Paneli → Log analizi ve site health göstergesi.

Telemetry Paneli → CTR / Bounce / Conversion animasyon barları.

Export CSV → Tüm metrikleri CSV’ye aktarır.

10 saniyede bir tüm paneller birleşik olarak yenilenir (refreshAll()).

🔐 Güvenlik

wp_send_json_success() ile tüm AJAX dönüşleri güvenlidir.

Her işlem manage_options yetkisi ile kısıtlanır.

Nonce kontrolleri (aiseo_logs_nonce, aiseo_telemetry) aktif.

Token enforcement varsayılan olarak false (demo ortam uyumlu).

💾 Kurulum

ai-seo-engine klasörünü /masal-panel/modules/ altına yerleştir.

Masal Panel > AI SEO Engine sekmesinden aç.

Panel otomatik olarak log ve telemetry kartlarını oluşturur.

ai-seo-engine.log dosyası yazılabilir olmalıdır (chmod 664).

🧠 Geliştirici Notu

Yeni AI modülleri bu motora bağlanmak için aşağıdaki sabitleri kullanmalıdır:

define('AISEO_LOG_FILE', MASAL_PANEL_PATH.'/modules/ai-seo-engine/logs/ai-seo-engine.log');
do_action('ai_seo_engine/analyze_post', $post_id);

📈 Gelecek Planları

API anahtar yönetim arayüzü (ui/settings.php genişletilecek)

SERP test aracı (tek sorgu / sonuç önizleme)

Telemetry geçmiş grafiği (24h line chart)

Auto rewrite öneri sistemi (tone-matcher + readability birleşimi)

🧩 Sürüm Notları
Sürüm	Tarih	Açıklama
1.0.0	2025-10-27	İlk kararlı sürüm. Diagnostics + Telemetry + Health birleşik.

© 2025 Masal Panel — Damhaber AI Systems
Tüm hakları saklıdır.


---

💡 **Not:**  
Bu `README.md` dosyası aynı zamanda **ai-article-generator** modülündeki köprü tarafından okunabilir.  
`ai-generator-bridge.php` bu modülü tanımlarken aşağıdaki gibi `file_get_contents(__DIR__.'/../ai-seo-engine/README.md')` çağrısıyla versiyon kontrolü yapabilir.

---

Hazırsan şimdi sonraki adım:  
> 🔹 “AI Article Generator” modülünü SEO Engine’e tam bağlı hale getiriyoruz.  

İstersen ben bu entegrasyonun (bridge tarafı + post-analyze hook) akışını planlayayım mı