<?php
/**
 * api/demo_request.php — Tanıtım Sitesi Demo Talep Kayıt API'si
 *
 * `landing/index.html` üzerindeki Demo Talep Formundan gelen POST (JSON veya form-data)
 * verilerini doğrular, `demo_requests` tablosu yoksa otomatik oluşturur ve MySQL'e kaydeder.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * JSON yanıt üretip betiği sonlandırır.
 */
function demoJsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    demoJsonResponse([
        'success' => false,
        'message' => 'Yalnızca POST istekleri kabul edilmektedir.',
    ], 405);
}

/** @var PDO $pdo */

$rawBody = file_get_contents('php://input');
$decoded = json_decode((string) $rawBody, true);
$input   = is_array($decoded) ? $decoded : $_POST;

$adSoyad         = trim((string) ($input['ad_soyad'] ?? ''));
$firmaAdi        = trim((string) ($input['firma_adi'] ?? ''));
$telefon         = trim((string) ($input['telefon'] ?? ''));
$eposta          = trim((string) ($input['eposta'] ?? ''));
$kullaniciSayisi = trim((string) ($input['kullanici_sayisi'] ?? ''));
$il              = trim((string) ($input['il'] ?? ''));
$paket           = trim((string) ($input['paket'] ?? ''));

if ($adSoyad === '' || $firmaAdi === '' || $telefon === '') {
    demoJsonResponse([
        'success' => false,
        'message' => 'Ad Soyad, Firma Ünvanı ve Telefon alanları zorunludur.',
    ], 400);
}

if ($eposta !== '' && !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
    demoJsonResponse([
        'success' => false,
        'message' => 'Lütfen geçerli bir e-posta adresi girin.',
    ], 400);
}

$ipAdresi = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''));
if (str_contains($ipAdresi, ',')) {
    $ipAdresi = trim(explode(',', $ipAdresi)[0]);
}

try {
    // Tablo yoksa otomatik oluştur
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS demo_requests (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ad_soyad VARCHAR(120) NOT NULL,
            firma_adi VARCHAR(180) NOT NULL,
            telefon VARCHAR(40) NOT NULL,
            eposta VARCHAR(150) DEFAULT NULL,
            kullanici_sayisi VARCHAR(40) DEFAULT NULL,
            il VARCHAR(60) DEFAULT NULL,
            paket VARCHAR(60) DEFAULT NULL,
            durum VARCHAR(30) NOT NULL DEFAULT 'Yeni',
            ip_adresi VARCHAR(45) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $stmt = $pdo->prepare(
        'INSERT INTO demo_requests
         (ad_soyad, firma_adi, telefon, eposta, kullanici_sayisi, il, paket, ip_adresi)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        mb_substr($adSoyad, 0, 120),
        mb_substr($firmaAdi, 0, 180),
        mb_substr($telefon, 0, 40),
        $eposta !== '' ? mb_substr($eposta, 0, 150) : null,
        $kullaniciSayisi !== '' ? mb_substr($kullaniciSayisi, 0, 40) : null,
        $il !== '' ? mb_substr($il, 0, 60) : null,
        $paket !== '' ? mb_substr($paket, 0, 60) : null,
        $ipAdresi !== '' ? mb_substr($ipAdresi, 0, 45) : null,
    ]);

    $requestId = (int) $pdo->lastInsertId();

    demoJsonResponse([
        'success' => true,
        'id'      => $requestId,
        'message' => 'Demo talebiniz başarıyla kaydedildi! Satış uzmanımız en kısa sürede sizinle iletişime geçecektir.',
    ], 201);
} catch (PDOException $e) {
    error_log('Demo talep kayıt hatası: ' . $e->getMessage());
    demoJsonResponse([
        'success' => false,
        'message' => 'Talebiniz kaydedilirken sunucu hatası oluştu. Lütfen daha sonra tekrar deneyin.',
    ], 500);
}
