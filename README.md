# Demirtaş Yapı Market ERP — Ön Muhasebe, Çoklu Depo ve Saha Satış Sistemi

Sivas ve çevre illerde faaliyet gösteren yapı market ve hırdavat toptancıları için geliştirilmiş; veri aktarımı, rol bazlı yetkilendirme, çoklu depo stok takibi, GİB UBL-TR 1.2 e-Fatura, çek/nakit akışı yönetimi, salt okunur yapay zekâ asistanı ve çevrimdışı mobil saha satış uygulamasını içeren uçtan uca ERP çözümü.

> **Canlı Demo (Railway):** https://demirtas-app-production.up.railway.app  
> **Giriş Ekranı:** https://demirtas-app-production.up.railway.app/login.php  
> **Tanıtım Sayfası (Landing):** https://demirtas-app-production.up.railway.app/landing/  
> **Mobil Senkronizasyon API:** https://demirtas-app-production.up.railway.app/api/sync.php

---

## 1. Kurulum Adımları

1. **Veritabanını Oluşturun:**
   - XAMPP (Apache + MySQL/MariaDB) servislerini başlatın.
   - `schema.sql` dosyasını phpMyAdmin veya MySQL CLI üzerinden içe aktarın (`demirtas_erp` veritabanını, tabloları, depoları ve 4 test kullanıcısını oluşturur).
2. **Veritabanı Ayarları:**
   - `config/db.php` dosyası `127.0.0.1`, kullanıcı `root`, şifre `""` ve `utf8mb4` ayarlarıyla hazırdır.
3. **Eski Verilerin Aktarımı (CSV Migration):**
   - Tarayıcıdan canlı ortamda `https://demirtas-app-production.up.railway.app/import.php` (yerel XAMPP'ta `http://localhost/demirtas-erp/import.php`) adresini çalıştırın.
   - `data/cariler.csv` (312 satır) ve `data/urunler.csv` (498 satır) temizlenip aktarıldıktan sonra otomatik olarak `migration_report.php` rapor ekranına yönlendirileceksiniz.
4. **Sisteme Giriş:**
   - `login.php` üzerinden aşağıdaki deneme kullanıcılarıyla giriş yapabilirsiniz.

---

## 2. Deneme Kullanıcıları

| Rol | Kullanıcı Adı | Yetki Kapsamı |
|---|---|---|
| **Patron** | `patron` | Tüm modüller, Risk/Bloke sipariş onayı, Patron Paneli, Denetim Kaydı (`audit_logs`), YZ Asistanı |
| **Muhasebe** | `muhasebe` | Cariler, Bloke/Risk yönetimi, Yaşlandırma, Faturalar, Tahsilat/Çek, Stok görüntüleme |
| **Depo** | `depo` | Anlık Stoklar, Depolar Arası Transfer (`MERKEZ` ↔ `OSB`), Kısmi İrsaliye, Stok Geçmişi |
| **Saha Satış** | `satisci` | Cariler, Sipariş Oluşturma, Mobil Saha Satış API (`api/sync.php`) |

*(Not: `schema.sql` içindeki seed şifreleri bcrypt formatındadır; gerekirse `password_hash('123456', PASSWORD_DEFAULT)` ile güncelleyebilirsiniz.)*

---

## 3. Mimari Kararlar

- **Rol Bazlı Yetkilendirme (RBAC) & Güvenlik:** Tüm sayfalarda `includes/auth.php` ile sunucu tarafı rol kontrolü (`requireRole` → HTTP 403), CSRF token doğrulaması (`hash_equals`), XSS için `e()` (`htmlspecialchars`) ve her kritik işlemde `audit_logs` kaydı uygulanır.
- **Hareket Bazlı Çoklu Depo Stoğu:** Ürün stokları statik bir kolonda değil, `stock_movements` tablosundaki imzalı (`+/-`) hareketlerin toplamından dinamik hesaplanır. Böylece `stok_gecmisi.php` üzerinden herhangi bir geçmiş tarihteki envanter birebir çıkarılabilir.
- **Kuruş Hassasiyeti & UBL-TR 1.2 XML:** `includes/finance.php` satır ve fatura altı genel iskontoyu oransal dağıtarak `%20`, `%10`, `%18`, `%1` KDV kırılımlarını kuruş hassasiyetinde hesaplar; `efatura_xml.php` geçerli GİB UBL-TR 1.2 XML belgesi üretir.
- **Çevrimdışı Mobil Senkronizasyon (Idempotency):** Mobil uygulama (`mobile-app/`) internet yokken `AsyncStorage` içine UUID v4 (`client_uuid`) ile sipariş kaydeder. `api/sync.php` aynı `client_uuid` değerini tekrar aldığında mükerrer sipariş oluşturmaz, `already_synced` döner.
- **Salt Okunur (Read-Only) Yapay Zekâ Güvenliği:** `ai_asistan.php` üretilen SQL'i çalıştırmadan önce `validateReadOnlySql()` ile denetler; yalnızca tekil `SELECT` sorgularına izin verir, `INSERT`/`UPDATE`/`DELETE`/`DROP`/`;` ifadelerini kesinlikle engeller.

---

## 4. Veri Aktarım Özeti ve Varsayımlar

- **Cariler (`data/cariler.csv` — 312 satır):** Eksik/mükerrer cari kodları veritabanı seviyesinde kontrol edilerek otomatik benzersiz kodlara dönüştürülür; `Not` sütununda `Konkordato`, `KAPANDI`, `kapalı` geçen cariler otomatik bloke edilir (`is_credit_blocked = 1`).
- **Ürünler (`data/urunler.csv` — 498 satır):** `"KDV dahil"` satış fiyatları KDV oranına bölünerek KDV hariç tutara çevrilir; `"sorulacak"` veya `"-"` olanlar `rejected` olarak loglanır; negatif stoklar `0` olarak düzeltilip `fixed` statüsüyle raporlanır; `1 torba = 50 kg` gibi ifadeler `conversion_factor` ve `base_unit` alanlarına ayrıştırılır.
- **Otomatik Testler:** `C:\xampp\php\php.exe tests\run_tests.php` komutu ile KDV, iskonto, yaşlandırma ve depo stok hesaplamaları doğrulanabilir (15/15 test başarılı).
