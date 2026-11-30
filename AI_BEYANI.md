# Yapay Zekâ Kullanım Beyanı (`AI_BEYANI.md`)

Bu doküman, **Demirtaş Yapı Market ERP (YapıPro ERP)** projesinin tüm geliştirme, test, pazarlama ve bulut dağıtım aşamalarında **Antigravity IDE** ve web sohbet arayüzü üzerinden kullanılan **5 farklı yapay zekâ modelinin**, uzmanlık alanlarına göre hangi aşamada ve hangi somut iş için kullanıldığını şeffaf biçimde beyan etmek amacıyla hazırlanmıştır.

---

## 1. Kullanılan Yapay Zekâ Araçları ve Modelleri

| # | Yapay Zekâ Modeli | Erişim Ortamı | Uzmanlık & Rol | Kullanıldığı Başlıca Alanlar |
|---:|---|---|---|---|
| **1** | **Orchestrator / Gemini 4 Neon (High)** | Antigravity IDE | Karmaşık sistem mimarisi, derin akıl yürütme ve uçtan uca planlama | 18 tablolu veritabanı mimarisi (`schema.sql`), hareket bazlı çoklu depo stok kurgusu (`stock_movements`), çift katmanlı salt okunur yerel YZ asistanı (`ai_asistan.php`), `client_uuid` idempotency senkronizasyon mantığı ve genel proje denetimi |
| **2** | **Claude Opus 5.5 (Medium)** | Antigravity IDE / Web | Yüksek hassasiyetli arka uç (backend) iş mantığı, finansal hesaplamalar ve güvenlik denetimi | Kuruş hassasiyetli KDV (`%20/%10/%1`) ve kademeli iskonto hesaplamaları (`includes/finance.php`), GİB `UBL-TR 1.2` e-Fatura XML üretimi (`efatura_xml.php`), TCMB kur servisi (`includes/tcmb.php`), kirli CSV veri temizleme/aktarım motoru (`import.php`) ve güvenlik kontrolleri (CSRF, XSS, PDO) |
| **3** | **Claude Sonnet 5.5 (Medium)** | Antigravity IDE / Web | Hızlı ve temiz ön yüz (frontend), mobil arayüz geliştirme ve hata ayıklama | Bootstrap 5 tabanlı ERP ekranları (`patron_paneli.php`, `demo_talepleri.php`, `includes/header.php`), React Native / Expo mobil saha satış uygulaması (`mobile-app/App.js`) ve Expo SDK 58 / klavye etkileşimi hata ayıklamaları |
| **4** | **Gemini 4 Carbon (Medium)** | Antigravity IDE / Web | B2B pazarlama stratejisi, dönüşüm odaklı metin yazarlığı ve görsel HTML/CSS tasarımı | Tanıtım sitesi (`landing/index.html` — SEO, Schema.org, GA4 & Meta Pixel kurgusu) ve `pazarlama/` klasöründeki rakip analizi (`01`), Google Ads/Meta/LinkedIn kampanya planları (`02`, `03`), 30 günlük içerik takvimi (`04`), sosyal medya tasarımları (`05`) ile A4 satış broşürü (`06`) |
| **5** | **Gemini 3.8 Flash (Medium)** | Antigravity IDE | Hızlı birim test üretimi, sözdizimi kontrolleri ve dokümantasyon doğrulaması | 15 senaryoluk otomatik birim test paketinin (`tests/run_tests.php`) oluşturulması, `php -l` ve `npx expo-doctor` doğrulama kontrolleri ile `README.md` ve teknik dokümantasyonların yapılandırılması |

*(Not: Proje içinde çalışan **Yapay Zekâ Patron Asistanı** (`ai_asistan.php`) harici bir LLM API'ye bağlı değildir; kota/kesinti riskine karşı tamamen yerel, kural tabanlı ve çift katmanlı salt okunur `SELECT` motoruyla çalışmaktadır.)*

---

## 2. Aşama Bazlı Yapay Zekâ Kullanım Dökümü

| Proje Aşaması | Kullanılan YZ Modeli | Hangi İş İçin Kullanıldı? | Geliştirici Denetimi ve Kararı |
|---|---|---|---|
| **1. Mimari & Veritabanı Tasarımı** | **Orchestrator / Gemini 4 Neon (High)** | 18 tablolu ilişkisel veritabanı mimarisi (`schema.sql`), hareket bazlı çoklu depo stok kurgusu (`stock_movements`), `audit_logs`, çift katmanlı salt okunur yerel YZ asistanı (`ai_asistan.php`) ve çevrimdışı `client_uuid` idempotency senkronizasyon tasarımının planlanması | Tüm tablo/sütun adları, yabancı anahtar ilişkileri, çoklu depo (`MERKEZ`/`OSB`) ve senkronizasyon iş mantığı geliştirici tarafından onaylandı. |
| **2. Arka Uç (Backend), Finans & Güvenlik** | **Claude Opus 5.5 (Medium)** | Kuruş hassasiyetli `%20/%10/%1` KDV ve satır/genel kademeli iskonto motoru (`includes/finance.php`), GİB `UBL-TR 1.2` e-Fatura XML üretimi (`efatura_xml.php`), TCMB EUR kur servisi (`includes/tcmb.php`), kirli CSV temizleme ve aktarım motoru (`import.php`, `migration_report.php`), RBAC/CSRF/XSS/PDO güvenlik denetimi (`includes/auth.php`, `api/sync.php`, `api/demo_request.php`) | Tüm finansal formüller, XML düğümleri, `upsert` kuralları ve HTTP 403 rol korumaları tek tek incelenip doğrulandı. |
| **3. Ön Yüz (Frontend), Mobil & Hata Ayıklama** | **Claude Sonnet 5.5 (Medium)** | Bootstrap 5 tabanlı ERP arayüzleri (`patron_paneli.php`, `demo_talepleri.php`, `includes/header.php` tek satır düzeni), React Native / Expo mobil saha satış uygulaması (`mobile-app/App.js`), Expo SDK 58 yükseltmesi (`npx expo install --fix`), klavye dokunuş (`keyboardShouldPersistTaps="handled"`) ve canlı sepet hata ayıklamaları | Tüm arayüzler ve mobil senaryolar canlı Railway sunucusu ile fiziksel iPhone (Expo Go SDK 58) ve Android APK üzerinde test edildi. |
| **4. Tanıtım Sitesi & Pazarlama Materyalleri** | **Gemini 4 Carbon (Medium)** | SEO + Schema.org (`SoftwareApplication`) + GA4 (`generate_lead`) + Meta Pixel (`Lead`) destekli tanıtım sayfası (`landing/index.html`) ve `pazarlama/` materyalleri: Rakip analizi (`01`), Google Ads (`02`), Meta & LinkedIn kampanya planı (`03`), 30 günlük içerik takvimi (`04`), 1080×1080 px sosyal medya tasarımları + 5 slayt LinkedIn carousel (`05`), A4 tek sayfa satış broşürü & demo e-postası (`06`), ilk 3 ay hedef/CAC planı (`07`) ve 45 sn demo video senaryosu (`08`) | Türkiye pazarı gerçek rakipleri (Logo, Mikro, Paraşüt), Sivas & bölge bütçe varsayımları ve A4 PDF tek sayfa baskı uyumu kontrol edildi. |
| **5. Birim Testleri, Doğrulama & Dokümantasyon** | **Gemini 3.8 Flash (Medium)** | 15 senaryoluk otomatik birim test paketi (`tests/run_tests.php`: KDV/iskonto, alacak yaşlandırma, çoklu depo stok), `php -l` sözdizimi ve `npx expo-doctor` sağlık kontrolleri ile `README.md`, `mobile-app/README_MOBILE.md` ve teknik dokümantasyonların yapılandırılması | 15/15 birim testi, `20/20 expo-doctor` kontrolü ve canlı bağlantılar (Railway, GitHub, EAS Android APK) bizzat teyit edildi. |
| **6. Bulut Yayın, Mobil Paketleme & Genel Denetim** | **Orchestrator / Gemini 4 Neon (High)** + **Claude Sonnet 5.5 (Medium)** | Railway PHP 8.2 + MySQL ortam değişkeni uyarlaması (`config/db.php`, `nixpacks.toml`, `Procfile`, `composer.json`), Expo EAS Android APK (`mobile-app/eas.json`, `app.json`) bulut derlemesi ve teslim öncesi uçtan uca proje denetimi | Geçici veritabanı kurulum dosyaları (`setup_railway_db.php`, `database_dump.sql`) güvenlik gerekçesiyle canlıya geçiş sonrası depodan kaldırıldı. |

---

## 3. Güvenlik, Doğrulama ve Sunum Sahipliği Beyanı

1. **Tam Teknik Hakimiyet:** Bu projede yapay zekâ desteğiyle üretilen her satır kod, SQL sorgusu, güvenlik kontrolü ve pazarlama metriği geliştirici tarafından incelenmiş, test edilmiş ve benimsenmiştir; sunum sırasında tüm mimari kararlar (hareket bazlı stok, `client_uuid` idempotency, çift katmanlı salt okunur SQL güvenliği, UBL-TR 1.2 XML yapısı, CAC/LTV hesabı) ayrıntılı olarak açıklanabilecek düzeydedir.
2. **Güvenlik Standartları:** Tüm formlarda CSRF token doğrulaması (`hash_equals`), HTML çıktılarında XSS koruması (`htmlspecialchars`), veritabanı sorgularında yalnızca PDO hazır ifadeleri (`ATTR_EMULATE_PREPARES => false`) ve rol bazlı sunucu tarafı erişim kontrolü (`requireRole` → HTTP 403) uygulanmıştır.
3. **Doğrulama Kayıtları:** Tüm PHP dosyaları `php -l` ile hatasız doğrulanmış; `tests/run_tests.php` (15/15), `npx expo-doctor` (20/20), A4 PDF baskı önizlemesi ve canlı Railway ortamı (`https://demirtas-app-production.up.railway.app`) test edilmiştir.
