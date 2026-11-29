# Meta (Facebook / Instagram) ve LinkedIn Reklam Kampanyası Planı

## 1. Hedef Kitle Tanımları

### A. Meta (Facebook & Instagram) Hedef Kitlesi
- **Konum:** Sivas, Kayseri, Tokat, Erzincan, Yozgat, Malatya (+25 km ticaret havzası)
- **Yaş & Dil:** 28–60 yaş, Türkçe
- **İlgi Alanları & Davranışlar:**
  - Küçük/Orta İşletme Sahipleri (Facebook Business Page Admins)
  - İnşaat Malzemeleri, Yapı Market, Hırdavat, Nalburiye, Toptan Ticaret
  - Ön Muhasebe, E-Fatura, Ticari Yazılımlar
- **Yerleşimler:** Instagram Akış/Reels/Hikâye + Facebook Akış

### B. LinkedIn Hedef Kitlesi
- **Konum:** Türkiye (Öncelikli İç Anadolu & Doğu Anadolu ticaret merkezleri: Sivas, Kayseri, Malatya, Tokat)
- **Unvanlar (Job Titles):** Şirket Sahibi, Genel Müdür, Finans/Muhasebe Müdürü, Ön Muhasebe Sorumlusu, Satış Müdürü, Depo ve Lojistik Yöneticisi
- **Sektörler:** Building Materials (İnşaat Malzemeleri), Wholesale (Toptan Ticaret), Construction (İnşaat)
- **Şirket Büyüklüğü:** 11–50 ve 51–200 çalışan

---

## 2. Kreatif Stratejisi ve Bütçe Dağılımı (Aylık 10.000 TL)

| Kanal | Aylık Bütçe | Format / Kreatif Fikri | Ana Mesaj |
|---|---:|---|---|
| **Instagram & Facebook (Lead + Trafik)** | 6.000 TL | 1080x1080 Kare Görseller + 15 sn Reels ("Şantiyede İnternet Yokken Sipariş") | *"Eski programda torba-kilo hesabı yapmaktan bıktınız mı? 24 saatte YapıPro'ya geçin."* |
| **LinkedIn (Sponsored Content & Carousel)** | 4.000 TL | 5 Slaytlık PDF/Carousel ("Toptancılarda Kârlılığı Artıran 5 Adım") | *"Risk limiti aşan müşteriye yanlışlıkla mal çıkmayın; 30 günlük nakit akışını görün."* |

---

## 3. Dönüşüm Ölçüm ve UTM Takip Planı

1. **Web Sitesi (https://demirtas-app-production.up.railway.app/landing/ — `landing/index.html`) İzleme Kodları:**
   - **Google Analytics 4 (`gtag`):** Demo Talep Formu gönderildiğinde `generate_lead` olayı tetiklenir.
   - **Meta Pixel:** Sayfa açılışında `PageView`, form gönderiminde `fbq('track', 'Lead')` dönüşüm olayı ateşlenir.
2. **UTM Parametre Standardı:**
   - **Meta Reklamları:** `?utm_source=meta&utm_medium=paid_social&utm_campaign=yapipro_sivas_bolge&utm_content=kreatif_1`
   - **LinkedIn Reklamları:** `?utm_source=linkedin&utm_medium=paid_social&utm_campaign=yapipro_patron_carousel&utm_content=carousel_5slayt`
   - **Google Ads:** `?utm_source=google&utm_medium=cpc&utm_campaign=yapipro_arama`
3. **Haftalık Optimizasyon Kuralı:**
   - Lead başı maliyeti (CPL) 350 TL'nin üzerine çıkan kreatifler duraklatılır; dönüşüm oranı %4'ün üzerindeki reklamlara bütçe kaydırılır.
