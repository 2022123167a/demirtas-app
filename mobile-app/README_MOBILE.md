# Demirtaş Saha Satış — React Native / Expo Mobil Uygulaması

Sahadaki satış temsilcilerinin şantiyelerde veya internet çekmeyen bölgelerde **çevrimdışı (offline)** sipariş alabilmesi ve bağlantı geldiğinde merkez ERP ile **mükerrer kayıt oluşturmadan (`client_uuid` idempotency)** senkronize olabilmesi için geliştirilmiştir.

## Özellikler
- **Satışçı Girişi:** `api/sync.php?action=login` üzerinden güvenli `password_verify` ve HMAC Bearer token kimlik doğrulaması.
- **Müşteri & Risk Göstergesi:** Müşterinin anlık bakiyesi, kredi/risk limiti ve bloke durumu ekranda gösterilir.
- **Çoklu Birim & KDV:** Ürün listesi ve `MERKEZ` / `OSB` stok miktarları çevrimdışı önbelleğe (`AsyncStorage`) alınır.
- **Çevrimdışı Sipariş Kuyruğu & UUID v4:** İnternet yokken alınan her siparişe benzersiz `client_uuid` atanarak cihaz hafızasına kaydedilir.
- **Tek Tuşla Senkronizasyon:** "Bekleyen Siparişleri Senkronize Et" butonu ile siparişler `api/sync.php` ucuna gönderilir; aynı `client_uuid` ikinci kez gönderilirse sunucu `already_synced` yanıtı vererek çift siparişi engeller.

## Kurulum ve Çalıştırma
```bash
cd mobile-app
npm install
npx expo start
```

> **Canlı API Adresi:** Uygulama varsayılan olarak canlı Railway sunucusuna (`https://demirtas-app-production.up.railway.app/api/sync.php`) bağlanır. Android APK derlemek için `npx eas-cli build -p android --profile preview` komutunu kullanabilirsiniz.
