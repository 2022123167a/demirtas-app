# Yapay Zekâ Kullanım Beyanı (`AI_BEYANI.md`)

Bu doküman, **Demirtaş Yapı Market ERP (YapıPro ERP)** projesinin tüm geliştirme aşamalarında hangi yapay zekâ araçlarının, hangi aşamada ve hangi somut iş için kullanıldığını şeffaf biçimde beyan etmek amacıyla hazırlanmıştır.

---

## 1. Kullanılan Yapay Zekâ Araçları

| Yapay Zekâ Aracı | Sağlayıcı / Model Ailesi | Kullanım Rolü |
|---|---|---|
| **Antigravity IDE (Kodlama Ajanı)** | Google Deepmind (Gemini) | Kod yazımı, veritabanı şeması, birim testleri, hata ayıklama (debugging), pazarlama metin/HTML üretimi, Railway ve Expo/EAS dağıtım yapılandırması |

*(Not: Proje içinde çalışan **Yapay Zekâ Patron Asistanı** (`ai_asistan.php`) harici bir LLM API'ye bağlı değildir; kota/kesinti riskine karşı tamamen yerel, kural tabanlı ve çift katmanlı salt okunur `SELECT` motoruyla çalışmaktadır.)*

---

## 2. Aşama Bazlı Yapay Zekâ Kullanım Dökümü

| Proje Aşaması | Kullanılan YZ Aracı | Hangi İş İçin Kullanıldı? | Geliştirici Denetimi ve Kararı |
|---|---|---|---|
| **1. Mimari & Veritabanı Tasarımı** | Antigravity IDE (Gemini) | `schema.sql` (18 tablo, indeksler, yabancı anahtarlar, `audit_logs`, `stock_movements` hareket tabanlı stok ve `client_uuid` idempotency yapısı) tasarımı | Tüm tablo/sütun adları, KDV/iskonto kuralları ve çoklu depo (`MERKEZ`/`OSB`) iş mantığı geliştirici tarafından onaylandı. |
| **2. Kod Yazımı (Backend & Arayüz)** | Antigravity IDE (Gemini) | • Veri aktarımı (`import.php`, `migration_report.php`)<br>• Çekirdek ERP modülleri (`cariler.php`, `stoklar.php`, `depo_transfer.php`, `siparis_yeni.php`, `irsaliye_olustur.php`, `fatura_olustur.php`, `efatura_xml.php`, `tahsilatlar.php`, `yaslandirma.php`, `patron_paneli.php`)<br>• RBAC & güvenlik (`includes/auth.php`, `includes/header.php`) ve TCMB kuru (`includes/tcmb.php`)<br>• Yerel akıllı patron asistanı (`ai_asistan.php`)<br>• Tanıtım sitesi, demo talep API'si ve patron yönetim ekranı (`landing/index.html`, `api/demo_request.php`, `demo_talepleri.php`)<br>• React Native / Expo mobil uygulama (`mobile-app/App.js`, `api/sync.php`) | Her modül gerçek iş senaryolarına göre gözden geçirildi; CSRF, XSS (`e()`), PDO prepared statements ve HTTP 403 rol korumaları doğrulandı. |
| **3. Test ve Doğrulama** | Antigravity IDE (Gemini) | `tests/run_tests.php` birim test paketinin yazımı (15 otomatik test: karma `%20/%10/%1` KDV, satır + genel iskonto kuruş hassasiyeti, `0-30-60-90+` alacak yaşlandırma, çoklu depo bakiye hesaplaması); `php -l` sözdizimi ve `npx expo-doctor` / Metro derleme testlerinin çalıştırılması | 15/15 birim testi, `20/20 expo-doctor` kontrolü ve canlı Railway + mobil cihaz uçtan uca testleri bizzat doğrulandı. |
| **4. Hata Ayıklama (Debugging)** | Antigravity IDE (Gemini) | • Harici Gemini API 503/timeout hataları sonrası `ai_asistan.php`'nin yerel salt okunur motora geçirilmesi<br>• Mobil uygulamanın iPhone Expo Go uyumluluk çökmesinin teşhisi (SDK 51 → SDK 58 yükseltme, `npx expo install --fix`)<br>• Mobilde klavye açıkken `"+ Ekle"` butonunun tepki vermemesi ve sepetin ekran altında kalması sorununun çözümü (`keyboardShouldPersistTaps="handled"`, canlı sepet kartı, alan adı normalizasyonu)<br>• Railway ortam değişkeni bağlantısı (`config/db.php`), rol kontrolü normalizasyonu ve üst menü tek satır CSS düzenlemesi (`includes/header.php`) | Her hata gerçek cihaz ve canlı sunucu çıktılarıyla (terminal logları, `curl` HTTP başlıkları, PDF önizleme) teyit edilerek kapatıldı. |
| **5. Pazarlama Metinleri & Görsel Materyaller** | Antigravity IDE (Gemini) | `pazarlama/` klasöründeki tüm dokümanların hazırlanması: Rakip analizi (`01`), Google Ads planı (`02`), Meta & LinkedIn stratejisi (`03`), 30 günlük içerik takvimi (`04`), 1080×1080 px sosyal medya tasarımları + 5 slayt LinkedIn carousel (`05`), A4 kurumsal satış broşürü + demo davet e-postası (`06`), ilk 3 ay hedef/CAC modeli (`07`) ve 45 saniyelik demo video senaryosu (`08`) | Türkiye pazarı gerçek rakipleri (Logo, Mikro, Paraşüt), Sivas & bölge fiyat/bütçe varsayımları ve A4 tek sayfa PDF baskı uyumu kontrol edildi. |
| **6. Bulut Yayın & Mobil Paketleme** | Antigravity IDE (Gemini) | Railway PHP 8.2 + MySQL dağıtım dosyaları (`nixpacks.toml`, `Procfile`, `composer.json`, `config/db.php`) ile Expo EAS Android APK (`mobile-app/eas.json`, `app.json`) bulut derleme yapılandırması | Geçici veritabanı kurulum dosyaları (`setup_railway_db.php`, `database_dump.sql`) güvenlik gerekçesiyle canlıya geçiş sonrası depodan kaldırıldı. |

---

## 3. Güvenlik, Doğrulama ve Sunum Sahipliği Beyanı

1. **Tam Teknik Hakimiyet:** Bu projede yapay zekâ desteğiyle üretilen her satır kod, SQL sorgusu, güvenlik kontrolü ve pazarlama metriği geliştirici tarafından incelenmiş, test edilmiş ve benimsenmiştir; sunum sırasında tüm mimari kararlar (hareket bazlı stok, `client_uuid` idempotency, çift katmanlı salt okunur SQL güvenliği, UBL-TR 1.2 XML yapısı, CAC/LTV hesabı) ayrıntılı olarak açıklanabilecek düzeydedir.
2. **Güvenlik Standartları:** Tüm formlarda CSRF token doğrulaması (`hash_equals`), HTML çıktılarında XSS koruması (`htmlspecialchars`), veritabanı sorgularında yalnızca PDO hazır ifadeleri (`ATTR_EMULATE_PREPARES => false`) ve rol bazlı sunucu tarafı erişim kontrolü (`requireRole` → HTTP 403) uygulanmıştır.
3. **Doğrulama Kayıtları:** Tüm PHP dosyaları `php -l` ile hatasız doğrulanmış; `tests/run_tests.php` (15/15), `npx expo-doctor` (20/20), A4 PDF baskı önizlemesi ve canlı Railway ortamı (`https://demirtas-app-production.up.railway.app`) test edilmiştir.
