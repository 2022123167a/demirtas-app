# YapıPro ERP — Demirtaş Yapı Market SaaS Çözümü
### Ön Muhasebe, Çoklu Depo, e-Fatura ve Çevrimdışı Saha Satış Platformu

**YapıPro ERP**, Sivas ve çevre illerde faaliyet gösteren yapı market, nalburiye ve inşaat malzemesi toptancıları için sıfırdan tasarlanmış, bulut tabanlı (SaaS) uçtan uca ERP ve saha satış platformudur.

#### Çözdüğü Temel Sektör Problemleri
- **Excel'de Kaybolan Vadeli Alacaklar:** Geciken fatura ve portföy çek vadelerinin takip edilememesi nedeniyle oluşan nakit akışı körlüğü.
- **WhatsApp'tan Gelen ve Çiftlenen Saha Siparişleri:** Şantiyede internet kesildiğinde kaybolan ya da bağlantı gelince iki kez girilen plasiyer siparişleri.
- **Tutmayan Çoklu Depo Stokları (MERKEZ & OSB):** Çimento, demir ve seramikte torba/ton/kutu alınıp kilo/m² satılması yüzünden bozulan sayım ve maliyet hesapları.
- **Kâğıt Üzerinde Kalan Risk Limitleri:** Konkordato ilan eden veya kredi limitini aşan müşterilere kontrolsüz mal çıkılması.
- **Manuel Euro/TL Kur Farkı Hesapları:** Dövizli tedarikçi/müşteri bakiyelerinin güncel TCMB kuruyla anlık izlenememesi.

#### Sağladığı İş Değeri (SaaS Değer Önerisi)
- **İnternetsiz (Offline) Mobil Saha Satışı:** Plasiyerler şantiyede sıfır internetle bile cari riskini görüp sipariş alır; `client_uuid` idempotency korumasıyla çift sipariş oluşmadan tek tuşla merkeze senkronize edilir.
- **Otomatik Birim Dönüşümü & Çoklu Depo:** `Torba ↔ Kg`, `Ton ↔ Kg`, `Kutu ↔ m²` dönüşümleri ve `MERKEZ ↔ OSB` depo transferleri hareket bazlı stok defteriyle kuruşu kuruşuna yönetilir.
- **Tek Tıkla GİB UBL-TR 1.2 e-Fatura & Kısmi İrsaliye:** Karma `%20 / %10 / %1` KDV kırılımlı ve kademeli iskontolu e-Fatura XML belgeleri saniyeler içinde üretilir.
- **30 Günlük Nakit Akışı Tahmini & Salt Okunur Yerel YZ Patron Asistanı:** Çek portföyü, açık fatura vadeleri ve doğal Türkçe patron soruları veritabanına yazma riski olmadan anlık raporlanır.

#### Teslimat Kapsamı Özeti
- **10 Yazılım Modülü** (Eski Veri Aktarımı, RBAC & Audit Log, Cari/Risk/TCMB, Çoklu Depo & Birim Çevrimi, Sipariş/Patron Onayı, Kısmi İrsaliye, UBL-TR 1.2 e-Fatura, Tahsilat/Çek/Yaşlandırma, Patron Paneli & 30 Gün Nakit Akışı, Salt Okunur Yerel YZ Asistanı + Patron Demo Talepleri Yönetimi)
- **Çevrimdışı Android Uygulaması** (React Native / Expo SDK 58 + EAS Build kurulabilir `.apk`)
- **7+ B2B Pazarlama Çıktısı & Canlı Tanıtım Sitesi** (`landing/index.html` + `api/demo_request.php` lead yakalama, Rakip Analizi, Google Ads, Meta & LinkedIn, 30 Günlük Takvim, 1080×1080 Sosyal Medya & Carousel, A4 Satış Broşürü & Demo E-postası, İlk 3 Ay CAC Planı, 45 sn Demo Video Senaryosu)

---

## 1. Canlı Bağlantılar ve Test Kullanıcıları

| Servis / Kaynak | Bağlantı |
|---|---|
| **Canlı Web ERP (Railway)** | https://demirtas-app-production.up.railway.app |
| **Giriş Ekranı** | https://demirtas-app-production.up.railway.app/login.php |
| **Tanıtım Sitesi (Landing & Demo Formu)** | https://demirtas-app-production.up.railway.app/landing/ |
| **Eski Veri Aktarım Raporu** | https://demirtas-app-production.up.railway.app/migration_report.php |
| **Mobil Senkronizasyon API** | https://demirtas-app-production.up.railway.app/api/sync.php |
| **Demo Talep Kayıt API** | https://demirtas-app-production.up.railway.app/api/demo_request.php |
| **Android APK İndirme Bağlantısı** | https://expo.dev/artifacts/eas/fJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk |
| **EAS Build Sayfası (Android)** | https://expo.dev/accounts/a77sherif/projects/demirtas-saha-satis/builds/ac517e39-5f16-456a-9eb9-288a37a751b5 |
| **GitHub Deposu** | https://github.com/2022123167a/demirtas-app |

### Test Kullanıcıları (4 Rol)

| Rol | Kullanıcı Adı | E-posta | Varsayılan Test Şifresi | Yetki Kapsamı |
|---|---|---|---|---|
| **Patron** | `patron` | `patron@demirtasyapi.com` | `password` *(veya yerel kurulumda `123456`)* | Tüm modüller, Risk/Bloke sipariş onayı, Patron Paneli, Denetim Kaydı (`audit_logs`), YZ Asistanı |
| **Muhasebe** | `muhasebe` | `muhasebe@demirtasyapi.com` | `password` | Cariler, Bloke/Risk yönetimi, Yaşlandırma, Faturalar, Tahsilat/Çek, Stok görüntüleme |
| **Depo** | `depo` | `depo@demirtasyapi.com` | `password` | Anlık Stoklar, Depolar Arası Transfer (`MERKEZ` ↔ `OSB`), Kısmi İrsaliye, Stok Geçmişi |
| **Saha Satış** | `satisci` | `satisci@demirtasyapi.com` | `password` | Cariler, Sipariş Oluşturma, Mobil Saha Satış Uygulaması (`api/sync.php`) |

*(Not: `schema.sql` içindeki seed şifreleri bcrypt hash formatındadır; canlı müşteri geçişinde `password_hash()` ile güçlü şifrelerle değiştirilmelidir.)*

---

## 2. Kurulum Adımları (Yerel XAMPP)

1. **Veritabanını Oluşturun:**
   - XAMPP (Apache + MySQL/MariaDB) servislerini başlatın.
   - `schema.sql` dosyasını phpMyAdmin veya MySQL CLI üzerinden içe aktarın (`demirtas_erp` veritabanını, tabloları, depoları ve 4 test kullanıcısını oluşturur).
2. **Veritabanı Ayarları:**
   - `config/db.php` dosyası ortam değişkeni bulunmadığında otomatik olarak yerel XAMPP ayarlarına (`127.0.0.1`, port `3306`, veritabanı `demirtas_erp`, kullanıcı `root`, şifre `""`, `utf8mb4`) bağlanır.
3. **Eski Verilerin Aktarımı (CSV Migration):**
   - Tarayıcıdan canlı ortamda `https://demirtas-app-production.up.railway.app/import.php` (yerel XAMPP'ta `http://localhost/demirtas-erp/import.php`) adresini çalıştırın.
   - `data/cariler.csv` (312 satır) ve `data/urunler.csv` (498 satır) temizlenip aktarıldıktan sonra otomatik olarak `migration_report.php` rapor ekranına yönlendirileceksiniz.
4. **Sisteme Giriş:**
   - `login.php` üzerinden yukarıdaki deneme kullanıcılarıyla giriş yapabilirsiniz.

---

## 3. Bulut Yayın (Railway) ve Mobil APK Derleme Adımları

### A. Railway (PHP 8.2 + MySQL) Dağıtımı
Proje kök dizinindeki `nixpacks.toml`, `Procfile` ve `composer.json` dosyaları Railway üzerinde PHP 8.2 ve gerekli eklentileri (`pdo_mysql`, `mysqli`, `mbstring`, `xml`) otomatik etkinleştirerek `php -S 0.0.0.0:$PORT -t .` komutuyla sunucuyu başlatır.

1. Railway projesinde GitHub deposunu (`2022123167a/demirtas-app`) bağlayın.
2. **+ New → Database → Add MySQL** ile MySQL veritabanı servisi ekleyin.
3. Web servisinin **Variables** sekmesinde MySQL ortam değişkenlerini bağlayın:
   - `MYSQLHOST=${{MySQL.MYSQLHOST}}`
   - `MYSQLPORT=${{MySQL.MYSQLPORT}}`
   - `MYSQLDATABASE=${{MySQL.MYSQLDATABASE}}`
   - `MYSQLUSER=${{MySQL.MYSQLUSER}}`
   - `MYSQLPASSWORD=${{MySQL.MYSQLPASSWORD}}`
   - *(Alternatif olarak `MYSQL_URL=${{MySQL.MYSQL_URL}}` veya `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` değişkenleri de `config/db.php` tarafından desteklenir.)*
4. Veritabanı şemasını aktardıktan sonra `import.php` ile CSV verilerini yükleyin. *(Kurulum tamamlandıktan sonra geçici kurulum betikleri güvenlik amacıyla depodan kaldırılmıştır.)*

### B. Mobil Uygulama (`mobile-app/`) ve Android APK İndirme / Derleme (Expo EAS)
Mobil uygulama **Expo SDK 58** (`react-native@0.88.1`) ile yapılandırılmıştır ve varsayılan olarak canlı `https://demirtas-app-production.up.railway.app/api/sync.php` ucuna bağlanır.

#### Android APK Doğrudan İndirme & QR Kod
- **Doğrudan APK İndir (`v1.0.0`):** https://expo.dev/artifacts/eas/fJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk
- **EAS Build Sayfası:** https://expo.dev/accounts/a77sherif/projects/demirtas-saha-satis/builds/ac517e39-5f16-456a-9eb9-288a37a751b5

<p>
  <a href="https://expo.dev/artifacts/eas/fJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk">
    <img src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=https%3A%2F%2Fexpo.dev%2Fartifacts%2Feas%2FfJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk" alt="Demirtaş Saha Satış Android APK QR Kodu" width="180" height="180">
  </a>
</p>

*(Android cihaz kameranızla yukarıdaki QR kodu okutarak `.apk` dosyasını doğrudan indirip kurabilirsiniz.)*

```bash
cd mobile-app
npm install

# Yerel test (iOS / Android Expo Go SDK 58)
npx expo start -c

# Kurulabilir Android APK derlemesi (EAS Build — eas.json preview profili: buildType=apk)
npx eas-cli login
npx eas-cli build -p android --profile preview
```

---

## 4. Mimari Kararlar

- **Rol Bazlı Yetkilendirme (RBAC) & Güvenlik:** Tüm sayfalarda `includes/auth.php` ile sunucu tarafı rol kontrolü (`requireRole` → HTTP 403), CSRF token doğrulaması (`hash_equals`), XSS için `e()` (`htmlspecialchars`) ve her kritik işlemde `audit_logs` kaydı uygulanır.
- **Hareket Bazlı Çoklu Depo Stoğu:** Ürün stokları statik bir kolonda değil, `stock_movements` tablosundaki imzalı (`+/-`) hareketlerin toplamından dinamik hesaplanır. Böylece `stok_gecmisi.php` üzerinden herhangi bir geçmiş tarihteki envanter birebir çıkarılabilir.
- **Kuruş Hassasiyeti & UBL-TR 1.2 XML:** `includes/finance.php` satır ve fatura altı genel iskontoyu oransal dağıtarak `%20`, `%10`, `%18`, `%1` KDV kırılımlarını kuruş hassasiyetinde hesaplar; `efatura_xml.php` geçerli GİB UBL-TR 1.2 XML belgesi üretir.
- **Çevrimdışı Mobil Senkronizasyon (Idempotency):** Mobil uygulama (`mobile-app/`) internet yokken `AsyncStorage` içine UUID v4 (`client_uuid`) ile sipariş kaydeder. `api/sync.php` aynı `client_uuid` değerini tekrar aldığında mükerrer sipariş oluşturmaz, `already_synced` döner.
- **Salt Okunur (Read-Only) Yerel Akıllı Patron Asistanı:** `ai_asistan.php` harici API/kota kesintilerinden etkilenmeden yerel veritabanında kural tabanlı akıllı Türkçe → SQL analizi yapar; `validateReadOnlySql()` + `SET SESSION TRANSACTION READ ONLY` çift katmanlı güvenliği ile `SELECT` dışındaki tüm işlemleri engeller.
- **Tanıtım Sitesi ve Lead Yakalama:** `landing/index.html` üzerindeki demo formu `api/demo_request.php` ucuna POST ile bağlanarak talepleri `demo_requests` MySQL tablosuna kaydeder ve ardından GA4 (`generate_lead`) ile Meta Pixel (`Lead`) olaylarını tetikler.

---

## 5. Veri Aktarım Özeti ve Otomatik Testler

- **Cariler (`data/cariler.csv` — 312 satır):** Eksik/mükerrer cari kodları veritabanı seviyesinde kontrol edilerek otomatik benzersiz kodlara dönüştürülür; `Not` sütununda `Konkordato`, `KAPANDI`, `kapalı` geçen cariler otomatik bloke edilir (`is_credit_blocked = 1`).
- **Ürünler (`data/urunler.csv` — 498 satır):** `"KDV dahil"` satış fiyatları KDV oranına bölünerek KDV hariç tutara çevrilir; `"sorulacak"` veya `"-"` olanlar `rejected` olarak loglanır; negatif stoklar `0` olarak düzeltilip `fixed` statüsüyle raporlanır; `1 torba = 50 kg` gibi ifadeler `conversion_factor` ve `base_unit` alanlarına ayrıştırılır.
- **Veri Aktarım Raporu:** `migration_report.php` ekranından çalıştırma bazlı özet, filtreleme, **CSV dışa aktarma** ve **PDF yazdırma** alınabilir.
- **Otomatik Testler:** `C:\xampp\php\php.exe tests\run_tests.php` komutu ile KDV, iskonto, yaşlandırma ve depo stok hesaplamaları doğrulanabilir (15/15 test başarılı).

---

## 6. Yarım Kalan Kısımlar, Bilinen Sınırlar ve Varsayımlar

1. **GİB e-Fatura Özel Entegratör Gönderimi:** `efatura_xml.php` GİB şemasına uygun geçerli **UBL-TR 1.2 XML** çıktısı üretir ve indirilebilir hale getirir; ancak gerçek mali mühür / özel entegratör SOAP/REST servisine (QNB, Uyumsoft, Foriba vb.) canlı gönderim adımı ticari sözleşme gerektirdiğinden kapsam dışında bırakılmıştır.
2. **GA4 ve Meta Pixel Ölçüm Kimlikleri:** `landing/index.html` içerisinde Google Analytics 4 (`generate_lead`) ve Meta Pixel (`Lead`) dönüşüm olayları teknik olarak tam entegredir; ancak kullanılan `G-YAPIPROERP1` ve `123456789012345` kimlikleri **demo/test kimlikleridir** — canlı reklam yayını öncesinde firmanın gerçek ölçüm ID'leriyle değiştirilmelidir.
3. **Yapay Zekâ Patron Asistanı (`ai_asistan.php`):** Harici LLM API servislerindeki yoğunluk/kota hataları nedeniyle sistem, internet veya API anahtarı gerektirmeyen **yerel kural tabanlı akıllı SQL motoruna** geçirilmiştir; serbest uçlu her soruyu değil, tanımlı temel ERP sorgu kategorilerini (borç, çimento/satış, kritik stok, bloke cari, vadeli çek, sipariş, fatura, genel özet) yanıtlar.
4. **Mobil Uygulama Mağaza Yayını:** Mobil uygulama **Expo Go (SDK 58)** üzerinde canlı test edilebilir ve **EAS Build** ile doğrudan kurulabilir Android `.apk` üretimi yapılandırılmıştır; Google Play Store / Apple App Store mağaza yayın süreçleri (geliştirici hesap onayı) kapsam dışıdır.
5. **Ürün Demo Videosu ve Senaryosu:** 45 saniyelik sahne-sahne tanıtım videosu senaryosu ve seslendirme metni `pazarlama/08_Demo_Video_Senaryosu.md` dosyasında hazırlanmış olup, canlı sistem ve mobil uygulamaya ait ekran kaydı demo videoları dosya boyutu nedeniyle Git deposu yerine **Google Drive teslim klasörüne** eklenmiştir.
6. **Güvenlik Varsayımı (Test Şifreleri):** Demo ve değerlendirme kolaylığı için başlangıç kullanıcılarında basit test şifreleri tutulmuştur; gerçek üretim kurulumunda tüm kullanıcı şifrelerinin değiştirilmesi ve `import.php` erişiminin yalnızca yönetici oturumuyla kısıtlanması önerilir.
