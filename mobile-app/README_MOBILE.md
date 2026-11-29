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

> **Not:** Fiziksel Android/iOS cihazdan veya emülatörden yerel XAMPP sunucusuna bağlanmak için giriş ekranındaki **Sunucu API Adresi** alanına bilgisayarınızın yerel ağ IP adresini (örneğin `http://192.168.1.35/demirtas-erp/api/sync.php`) yazın. Android emülatör için varsayılan `10.0.2.2` adresi tanımlıdır.
