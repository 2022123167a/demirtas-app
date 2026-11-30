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

## Android APK İndirme & QR Kod
- **Doğrudan APK İndir (`v1.0.0`):** https://expo.dev/artifacts/eas/fJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk
- **EAS Build Sayfası:** https://expo.dev/accounts/a77sherif/projects/demirtas-saha-satis/builds/ac517e39-5f16-456a-9eb9-288a37a751b5

<p>
  <a href="https://expo.dev/artifacts/eas/fJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk">
    <img src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=https%3A%2F%2Fexpo.dev%2Fartifacts%2Feas%2FfJX37XvE8vWjOWlfGoE9iIxat9VbApmohZFJ-TLqhs4.apk" alt="Demirtaş Saha Satış Android APK QR Kodu" width="180" height="180">
  </a>
</p>
