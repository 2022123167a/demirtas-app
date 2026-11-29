<?php
/**
 * config/db.php — Demirtaş ERP Veritabanı Bağlantı Yapılandırması
 *
 * PDO ile demirtas_erp veritabanına güvenli, UTF-8 uyumlu bağlantı kurar.
 * ERRMODE_EXCEPTION aktif; hazır ifade öykünmesi devre dışıdır (SQL enjeksiyonuna karşı).
 */

declare(strict_types=1);

define('DB_HOST',    '127.0.0.1');
define('DB_PORT',    '3306');
define('DB_NAME',    'demirtas_erp');
define('DB_USER',    'root');
define('DB_PASS',    '');
define('DB_CHARSET', 'utf8mb4');

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
    DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
);

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,     // Hatalar istisna fırlatır
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,           // Dizi olarak dön
    PDO::ATTR_EMULATE_PREPARES   => false,                      // Gerçek hazır ifade kullan
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    // Üretim ortamında bağlantı bilgilerini açığa çıkarma
    http_response_code(503);
    exit('Veritabanı bağlantısı kurulamadı. Lütfen sistem yöneticisiyle iletişime geçin.');
}
