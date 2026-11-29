<?php
/**
 * config/db.php — Demirtaş ERP Veritabanı Bağlantı Yapılandırması
 *
 * Railway ortam değişkenlerini (MYSQLHOST/MYSQLPORT/MYSQLDATABASE/MYSQLUSER/MYSQLPASSWORD,
 * MYSQL_URL/DATABASE_URL veya DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS) otomatik okur;
 * bulunamazsa yerel XAMPP ayarlarına (127.0.0.1, 3306, demirtas_erp, root, "") düşer.
 */

declare(strict_types=1);

/**
 * Ortam değişkenini getenv / $_ENV / $_SERVER üzerinden güvenli biçimde okur.
 *
 * @param string[] $keys
 */
function erpReadEnv(array $keys, ?string $default = null): ?string
{
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string) $val;
        }
        if (isset($_ENV[$key]) && (string) $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && (string) $_SERVER[$key] !== '') {
            return (string) $_SERVER[$key];
        }
    }
    return $default;
}

/**
 * Şifre gibi boş değer alabilen ortam değişkenini (yalnızca tanımlı değilse varsayılana düşerek) okur.
 *
 * @param string[] $keys
 */
function erpReadEnvAllowEmpty(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        if (array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return (string) $_SERVER[$key];
        }
    }
    return $default;
}

$urlHost = null;
$urlPort = null;
$urlName = null;
$urlUser = null;
$urlPass = null;

$databaseUrl = erpReadEnv(['MYSQL_URL', 'MYSQL_PUBLIC_URL', 'DATABASE_URL']);
if ($databaseUrl !== null) {
    $parsed = parse_url($databaseUrl);
    if (is_array($parsed)) {
        $urlHost = isset($parsed['host']) ? (string) $parsed['host'] : null;
        $urlPort = isset($parsed['port']) ? (string) $parsed['port'] : null;
        $urlName = isset($parsed['path']) ? ltrim((string) $parsed['path'], '/') : null;
        $urlUser = isset($parsed['user']) ? rawurldecode((string) $parsed['user']) : null;
        $urlPass = isset($parsed['pass']) ? rawurldecode((string) $parsed['pass']) : null;
    }
}

define('DB_HOST',    erpReadEnv(['MYSQLHOST', 'DB_HOST'], $urlHost ?? '127.0.0.1') ?? '127.0.0.1');
define('DB_PORT',    erpReadEnv(['MYSQLPORT', 'DB_PORT'], $urlPort ?? '3306') ?? '3306');
define('DB_NAME',    erpReadEnv(['MYSQLDATABASE', 'DB_NAME'], $urlName ?? 'demirtas_erp') ?? 'demirtas_erp');
define('DB_USER',    erpReadEnv(['MYSQLUSER', 'DB_USER'], $urlUser ?? 'root') ?? 'root');
define('DB_PASS',    erpReadEnvAllowEmpty(['MYSQLPASSWORD', 'DB_PASS'], $urlPass ?? ''));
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
    error_log('Demirtaş ERP DB Bağlantı Hatası: ' . $e->getMessage());
    http_response_code(503);
    exit('Veritabanı bağlantısı kurulamadı. Lütfen sistem yöneticisiyle iletişime geçin.');
}
