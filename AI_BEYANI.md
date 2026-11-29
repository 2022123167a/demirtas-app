# Yapay Zekâ Kullanım Beyanı (`AI_BEYANI.md`)

Bu doküman, **Demirtaş Yapı Market ERP** projesinin geliştirilme sürecinde yapay zekâ araçlarının hangi kapsamda, hangi modüllerde ve nasıl kullanıldığını şeffaf biçimde açıklamak amacıyla hazırlanmıştır.

## 1. Kullanılan Yapay Zekâ Araçları
Proje geliştirme sürecinde **Antigravity IDE (Google Deepmind)** yapay zekâ destekli kodlama asistanı kullanılmıştır.

## 2. Modül Bazında Kullanım Alanları
- **Veri Aktarımı (`import.php`, `migration_report.php`):** Kirli CSV verilerinin (`cariler.csv`, `urunler.csv`) UTF-8 BOM, Türkçe sayı/birim biçimleri, KDV ayrıştırma ve veritabanı seviyesinde benzersizlik (`upsert`) kurallarının kodlanmasında kullanılmıştır.
- **Çekirdek ERP Modülleri (Modül 01–07):** PDO sorguları, RBAC (`includes/auth.php`), TCMB kur servisi (`includes/tcmb.php`), finans/KDV hesaplamaları (`includes/finance.php`), UBL-TR 1.2 XML üretimi (`efatura_xml.php`) ve Bootstrap 5 arayüzlerinin oluşturulmasında kullanılmıştır.
- **YZ Asistanı (`ai_asistan.php`):** Doğal dil → SQL dönüşümü için Gemini API entegrasyonu ve anahtarsız ortamlar için yerleşik güvenli `SELECT` şablonlarının hazırlanmasında kullanılmıştır.
- **Mobil Uygulama (`mobile-app/`) ve Tanıtım Sayfası (`landing/index.html`):** React Native / Expo çevrimdışı sipariş kuyruğu ve SEO/Schema.org uyumlu tanıtım sayfası iskeletinin hazırlanmasında kullanılmıştır.

## 3. İnsan Denetimi, Güvenlik ve Doğrulama
Yapay zekâ tarafından üretilen tüm kodlar aşağıdaki kontrollerden geçirilmiştir:
1. **Şema Uyumu:** Tüm SQL sorguları `schema.sql` tablo ve sütun adlarıyla birebir doğrulanmıştır.
2. **Güvenlik Kontrolleri:** Tüm formlarda CSRF token, çıktılarda `htmlspecialchars` (XSS koruması), PDO hazır ifadeleri (SQL enjeksiyonu koruması) ve `ai_asistan.php` için katı salt-okunur `SELECT` doğrulaması uygulanmıştır.
3. **Sözdizimi ve Birim Testleri:** Tüm PHP dosyaları `php -l` ile doğrulanmış, finansal KDV/iskonto, yaşlandırma ve depo stok hesaplamaları `tests/run_tests.php` (15/15 başarılı) ile test edilmiştir.
