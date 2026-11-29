<?php
/**
 * includes/tcmb.php — TCMB Günlük Döviz Kuru Servisi
 *
 * https://www.tcmb.gov.tr/kurlar/today.xml adresinden günlük EUR alış/satış kurunu çeker
 * ve exchange_rates tablosuna kaydeder. Bağlantı hatası durumunda veritabanındaki
 * son kuru veya varsayılan kuru döndürür.
 */

declare(strict_types=1);

/**
 * Güncel EUR kurunu döndürür. Bugünün kuru veritabanında yoksa TCMB'den çeker.
 *
 * @return array{rate_date:string, currency:string, buying_rate:float, selling_rate:float, source:string}
 */
function getLatestEurRate(PDO $pdo, bool $forceRefresh = false): array
{
    $today = date('Y-m-d');

    if (!$forceRefresh) {
        $stmt = $pdo->prepare(
            "SELECT rate_date, currency, buying_rate, selling_rate, source
             FROM exchange_rates
             WHERE currency = 'EUR' AND rate_date = ?
             LIMIT 1"
        );
        $stmt->execute([$today]);
        $todayRate = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($todayRate) {
            return [
                'rate_date'    => $todayRate['rate_date'],
                'currency'     => 'EUR',
                'buying_rate'  => (float) $todayRate['buying_rate'],
                'selling_rate' => (float) $todayRate['selling_rate'],
                'source'       => $todayRate['source'],
            ];
        }
    }

    // TCMB XML servisinden çekmeyi dene
    $tcmbRate = fetchEurFromTcmbXml();
    if ($tcmbRate !== null) {
        $upsert = $pdo->prepare(
            "INSERT INTO exchange_rates (rate_date, currency, buying_rate, selling_rate, source)
             VALUES (?, 'EUR', ?, ?, 'TCMB')
             ON DUPLICATE KEY UPDATE
                buying_rate = VALUES(buying_rate),
                selling_rate = VALUES(selling_rate),
                source = 'TCMB'"
        );
        $upsert->execute([
            $today,
            $tcmbRate['buying_rate'],
            $tcmbRate['selling_rate'],
        ]);

        return [
            'rate_date'    => $today,
            'currency'     => 'EUR',
            'buying_rate'  => $tcmbRate['buying_rate'],
            'selling_rate' => $tcmbRate['selling_rate'],
            'source'       => 'TCMB',
        ];
    }

    // Bağlantı hatası: Veritabanındaki son kayıtlı EUR kuruna dön
    $fallbackStmt = $pdo->query(
        "SELECT rate_date, currency, buying_rate, selling_rate, source
         FROM exchange_rates
         WHERE currency = 'EUR'
         ORDER BY rate_date DESC
         LIMIT 1"
    );
    $lastRate = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
    if ($lastRate) {
        return [
            'rate_date'    => $lastRate['rate_date'],
            'currency'     => 'EUR',
            'buying_rate'  => (float) $lastRate['buying_rate'],
            'selling_rate' => (float) $lastRate['selling_rate'],
            'source'       => $lastRate['source'] . ' (Önbellek)',
        ];
    }

    // Veritabanında hiç kayıt yoksa güvenli varsayılan kur
    return [
        'rate_date'    => $today,
        'currency'     => 'EUR',
        'buying_rate'  => 36.5000,
        'selling_rate' => 36.6500,
        'source'       => 'Varsayılan',
    ];
}

/**
 * TCMB today.xml dosyasından EUR ForexBuying ve ForexSelling değerlerini okur.
 *
 * @return array{buying_rate:float, selling_rate:float}|null
 */
function fetchEurFromTcmbXml(): ?array
{
    $url = 'https://www.tcmb.gov.tr/kurlar/today.xml';
    $xmlContent = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => 'DemirtasERP/1.0',
            ]);
            $res = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($res) && $httpCode >= 200 && $httpCode < 300) {
                $xmlContent = $res;
            }
        }
    }

    if ($xmlContent === null && ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 4,
                'header'  => "User-Agent: DemirtasERP/1.0\r\n",
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res) && $res !== '') {
            $xmlContent = $res;
        }
    }

    if ($xmlContent === null) {
        return null;
    }

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlContent);
    libxml_clear_errors();

    if ($xml === false) {
        return null;
    }

    foreach ($xml->Currency as $currencyNode) {
        $code = (string) ($currencyNode['CurrencyCode'] ?? '');
        if ($code === 'EUR') {
            $buying  = (float) str_replace(',', '.', (string) $currencyNode->ForexBuying);
            $selling = (float) str_replace(',', '.', (string) $currencyNode->ForexSelling);
            if ($buying > 0 && $selling > 0) {
                return [
                    'buying_rate'  => round($buying, 4),
                    'selling_rate' => round($selling, 4),
                ];
            }
        }
    }

    return null;
}

/**
 * Verilen tutarı belirtilen döviz cinsinden TL'ye çevirir.
 */
function convertToTry(float $amount, string $currency, float $eurRate): float
{
    if ($currency === 'EUR') {
        return round($amount * $eurRate, 2);
    }
    return round($amount, 2);
}
