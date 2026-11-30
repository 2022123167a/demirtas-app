# Yapay Zekâ Kullanım Beyanı (`AI_BEYANI.md`)

Bu doküman, **Demirtaş Yapı Market ERP (YapıPro ERP)** projesinin geliştirilme, pazarlama materyali üretimi, bulut dağıtımı ve mobil paketleme süreçlerinde yapay zekâ araçlarının hangi kapsamda, hangi modüllerde ve nasıl kullanıldığını şeffaf biçimde açıklamak amacıyla hazırlanmıştır.

---

## 1. Kullanılan Yapay Zekâ Araçları

- **Antigravity IDE (Google Deepmind — Gemini tabanlı kodlama ajanı):** Kod geliştirme, veritabanı şema tasarımı, hata ayıklama, pazarlama içerik ve HTML tasarım taslaklarının üretimi, Railway bulut dağıtımı ve Expo/EAS mobil derleme yapılandırması süreçlerinde yardımcı geliştirme aracı olarak kullanılmıştır.

---

## 2. Modül ve Süreç Bazında Kullanım Alanları

- **Veri Aktarımı (`import.php`, `migration_report.php`):** Kirli CSV verilerinin (`data/cariler.csv`, `data/urunler.csv`) UTF-8 BOM, Türkçe sayı/birim biçimleri, KDV ayrıştırma, konkordato/bloke tespiti ve veritabanı seviyesinde benzersizlik (`upsert`) kurallarının kodlanmasında kullanılmıştır.
- **Çekirdek ERP Modülleri (Modül 01–07):** PDO sorguları, RBAC (`includes/auth.php`), TCMB kur servisi (`includes/tcmb.php`), finans/KDV hesaplamaları (`includes/finance.php`), UBL-TR 1.2 XML üretimi (`efatura_xml.php`) ve Bootstrap 5 arayüzlerinin oluşturulmasında kullanılmıştır.
- **Yerel Akıllı Patron Asistanı (`ai_asistan.php`):** Doğal Türkçe patron sorularını harici API bağımlılığı olmadan yerel veritabanı üzerinde güvenli `SELECT` sorgularına dönüştüren kural tabanlı eşleştirme motoru (`analyzeQuestionLocally`) ile çift katmanlı salt okunur güvenlik doğrulamasının (`validateReadOnlySql` + `SET SESSION TRANSACTION READ ONLY`) kodlanmasında kullanılmıştır.
- **Tanıtım Sitesi ve Lead Backend (`landing/index.html`, `api/demo_request.php`):** SEO/Schema.org (`SoftwareApplication`) etiketleri, GA4 (`generate_lead`) ve Meta Pixel (`Lead`) dönüşüm olay kurgusu, fiyatlandırma bölümü ve demo taleplerini `demo_requests` tablosuna kaydeden REST uç noktasının geliştirilmesinde kullanılmıştır.
- **Pazarlama ve Satış Materyalleri (`pazarlama/`):** Rakip analizi ve konumlandırma (`01`), Google Ads arama kampanyası (`02`), Meta & LinkedIn kampanya planı (`03`), 30 günlük içerik takvimi (`04`), 1080×1080 px sosyal medya tasarımları ve 5 slaytlık LinkedIn carousel HTML şablonu (`05`), A4 satış broşürü ve demo davet e-postası (`06`), ilk 3 aylık hedef/CAC modeli (`07`) ve 45 saniyelik ürün demo videosu senaryosunun (`08`) hazırlanmasında kullanılmıştır.
- **Bulut Dağıtımı (Railway):** Ortam değişkenlerini (`MYSQLHOST`, `MYSQL_URL`, `DB_HOST` vb.) yerel XAMPP yedeğiyle birlikte okuyan `config/db.php` dönüşümü ile `nixpacks.toml`, `Procfile` ve `composer.json` Railway PHP 8.2 yapılandırmalarının hazırlanmasında kullanılmıştır.
- **Mobil Uygulama ve EAS Android APK Derlemesi (`mobile-app/`):** React Native / Expo SDK 58 uyumluluk yükseltmesi (`npx expo install --fix`, `npx expo-doctor`), `AsyncStorage` çevrimdışı sipariş kuyruğu ve UUID idempotency akışı (`App.js`), canlı Railway HTTPS API entegrasyonu ve `eas.json` / `app.json` Android APK (`"buildType": "apk"`) bulut derleme yapılandırmasında kullanılmıştır.

---

## 3. İnsan Denetimi, Güvenlik ve Doğrulama

Yapay zekâ desteğiyle üretilen tüm kodlar ve dokümanlar aşağıdaki doğrulamalardan geçirilmiştir:
1. **Şema ve Alan Uyumu:** Tüm SQL sorguları ve mobil API alan adları (`api/sync.php` ↔ `mobile-app/App.js`) gerçek `schema.sql` tablo/sütun yapısıyla birebir doğrulanmıştır.
2. **Güvenlik Kontrolleri:** Tüm formlarda CSRF token, çıktılarda `htmlspecialchars` (XSS koruması), PDO hazır ifadeleri (SQL enjeksiyonu koruması) ve `ai_asistan.php` için katı salt okunur `SELECT` doğrulaması uygulanmış; geçici kurulum dosyaları canlı ortamdan kaldırılmıştır.
3. **Sözdizimi, Sağlık ve Birim Testleri:** Tüm PHP dosyaları `php -l` ile, mobil proje `npx expo-doctor` (20/20 başarılı) ve iOS/Android Metro derleme kontrolleriyle, finansal KDV/iskonto/yaşlandırma/stok hesaplamaları ise `tests/run_tests.php` (15/15 başarılı) ile doğrulanmıştır.
4. **Canlı Ortam Doğrulaması:** Web ERP, tanıtım sayfası ve mobil saha satış uygulaması canlı Railway sunucusu (`https://demirtas-app-production.up.railway.app`) ve fiziksel cihaz üzerinde test edilmiştir.
