<?php
/**
 * import.php — Demirtaş ERP Veri Aktarım Scripti (v2 — Tam İdempotent)
 *
 * cariler.csv (312 satır) ve urunler.csv (498 satır) dosyalarını okuyarak
 * schema.sql'e uygun şekilde accounts, products ve stock_movements tablolarına aktarır.
 *
 * İdempotent yapı:
 *   - Tekrar çalıştırıldığında mevcut kayıtları çoğaltmaz.
 *   - accounts.name ve products.name üzerinden güncelleme (upsert) yapar.
 *   - accounts.code, products.sku ve products.barcode çakışmaları DB SELECTi ile
 *     tespit edilerek güvenli, benzersiz alternatif üretilir.
 *   - Her kayıt ayrı bir transaction içinde işlenir; hata olursa satır reddedilir,
 *     diğer satırlar etkilenmez.
 *
 * Desteklenen CSV özellikleri:
 *   - UTF-8 BOM otomatik tespiti ve atlanması
 *   - Virgül (,) ve noktalı virgül (;) ayırıcı otomatik tespiti
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

set_time_limit(300);
ini_set('memory_limit', '256M');

// ============================================================================
// YARDIMCI FONKSİYONLAR
// ============================================================================

/**
 * CSV dosyasının ayırıcısını (virgül veya noktalı virgül) otomatik tespit eder.
 */
function detectDelimiter(string $filePath): string
{
    $handle = fopen($filePath, 'r');
    if ($handle === false) {
        return ',';
    }
    // UTF-8 BOM atla
    $bom = fread($handle, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($handle);
    }
    $line = fgets($handle);
    fclose($handle);
    if ($line === false) {
        return ',';
    }
    return (substr_count($line, ';') > substr_count($line, ',')) ? ';' : ',';
}

/**
 * Türkçe/Avrupa sayı formatlarını PHP float'a çevirir.
 * Örnekler: "150.000,00", "₺49.745,87", "25 bin", "75.000 TL", "0,20", "%20"
 * "sorulacak", "-", "?" gibi geçersiz değerler için null döner.
 */
function parseTrNumber(mixed $val): ?float
{
    if ($val === null) {
        return null;
    }
    $s = trim((string) $val);
    if ($s === '' || $s === '-' || $s === '?') {
        return null;
    }
    if ($s === '0') {
        return 0.0;
    }
    $lower = mb_strtolower($s, 'UTF-8');
    if ($lower === 'yok' || $lower === 'bitti') {
        return null;
    }
    if (mb_stripos($s, 'sorulacak') !== false) {
        return null;
    }
    // Metinsel birimleri ve para simgelerini temizle
    $s = preg_replace('/\s*(TL|TRY|KDV\s*dahil|\+\s*KDV|KDV\s*hariç|EUR|USD|kg|adet|m²?)\s*/ui', '', $s);
    $s = str_replace(['₺', '€', '$', '%', ' '], '', $s);
    $s = trim($s);
    // "X bin" → X * 1000
    if (preg_match('/^([\d.,]+)\s*bin$/iu', $s, $m)) {
        $n = str_replace(['.', ','], ['', '.'], $m[1]);
        return (float) $n * 1000;
    }
    // "X.XXX,XX" (Türkçe: nokta binlik, virgül ondalık)
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $s)) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false) {
        $s = str_replace(',', '.', $s);
    }
    return is_numeric($s) ? (float) $s : null;
}

/**
 * Birim adlarını standartlaştırır.
 * trb → TORBA, ad. → ADET, mt → MT, m² → M2 vb.
 */
function normalizeUnit(string $u): string
{
    $u = mb_strtolower(trim($u), 'UTF-8');
    $map = [
        'torba'     => 'TORBA',
        'trb'       => 'TORBA',
        'adet'      => 'ADET',
        'ad'        => 'ADET',
        'ad.'       => 'ADET',
        'adt'       => 'ADET',
        'kg'        => 'KG',
        'kilo'      => 'KG',
        'ton'       => 'TON',
        'm'         => 'MT',
        'mt'        => 'MT',
        'metre'     => 'MT',
        'm2'        => 'M2',
        'm²'        => 'M2',
        'metrekare' => 'M2',
        'kova'      => 'KOVA',
        'kutu'      => 'KUTU',
        'kt'        => 'KUTU',
        'paket'     => 'PAKET',
        'pk'        => 'PAKET',
        'rulo'      => 'RULO',
    ];
    return $map[$u] ?? mb_strtoupper($u, 'UTF-8');
}

/**
 * Birim çevrim ifadesinden çarpanı ayrıştırır.
 * "1 torba = 50 kg" → 50.0
 * "1 kutu = 1,44 m²" → 1.44
 * "torba" (sadece birim adı) → 1.0
 */
function parseConversionFactor(string $raw): float
{
    if ($raw === '') {
        return 1.0;
    }
    if (preg_match('/=\s*([\d.,]+)/u', $raw, $m)) {
        return parseTrNumber($m[1]) ?? 1.0;
    }
    $v = parseTrNumber($raw);
    return ($v !== null && $v > 0) ? $v : 1.0;
}

/**
 * Türkçe büyük/küçük harf duyarsız dizi içerme kontrolü.
 */
function mbContainsAny(string $haystack, array $needles): bool
{
    foreach ($needles as $needle) {
        if (mb_stripos($haystack, $needle, 0, 'UTF-8') !== false) {
            return true;
        }
    }
    return false;
}

/**
 * migration_logs tablosuna bir satır kaydı ekler.
 * Şema: run_id, sheet_name, excel_row_num, record_key, status, reason, raw_payload
 */
function logMigration(
    PDO $pdo,
    int $runId,
    string $sheetName,
    int $rowNum,
    ?string $recordKey,
    string $status,
    string $reason,
    array $raw
): void {
    static $stmt = null;
    if ($stmt === null) {
        $stmt = $pdo->prepare(
            'INSERT INTO migration_logs
             (run_id, sheet_name, excel_row_num, record_key, status, reason, raw_payload)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
    }
    $stmt->execute([
        $runId,
        $sheetName,
        $rowNum,
        $recordKey,
        $status,
        $reason,
        json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

/**
 * CSV dosyasını UTF-8 BOM ve ayırıcı otomatik tespiti ile açar.
 * Döndürür: [dosya tanıtıcısı|false, başlık dizisi, ayırıcı]
 *
 * @return array{0: resource|false, 1: string[], 2: string}
 */
function openCsv(string $filePath): array
{
    $delim = detectDelimiter($filePath);
    $fh    = fopen($filePath, 'r');
    if ($fh === false) {
        return [false, [], $delim];
    }
    $bom = fread($fh, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fh);
    }
    $headers = fgetcsv($fh, 0, $delim);
    if ($headers === false) {
        fclose($fh);
        return [false, [], $delim];
    }
    $headers = array_map('trim', $headers);
    return [$fh, $headers, $delim];
}

// ============================================================================
// VERİTABANI SEVİYESİ BENZERSİZLİK YARDIMCILARI
// ============================================================================

/**
 * Verilen accounts.code değerinin veritabanında var olup olmadığını kontrol eder.
 * Opsiyonel olarak belirtilen $excludeId bu kayıt dışında tutulur (güncelleme senaryosu).
 */
function codeExistsInDb(PDO $pdo, string $code, ?int $excludeId = null): bool
{
    if ($excludeId !== null) {
        $st = $pdo->prepare('SELECT 1 FROM accounts WHERE code = ? AND id != ? LIMIT 1');
        $st->execute([$code, $excludeId]);
    } else {
        $st = $pdo->prepare('SELECT 1 FROM accounts WHERE code = ? LIMIT 1');
        $st->execute([$code]);
    }
    return (bool) $st->fetchColumn();
}

/**
 * Verilen products.sku değerinin veritabanında var olup olmadığını kontrol eder.
 */
function skuExistsInDb(PDO $pdo, string $sku, ?int $excludeId = null): bool
{
    if ($excludeId !== null) {
        $st = $pdo->prepare('SELECT 1 FROM products WHERE sku = ? AND id != ? LIMIT 1');
        $st->execute([$sku, $excludeId]);
    } else {
        $st = $pdo->prepare('SELECT 1 FROM products WHERE sku = ? LIMIT 1');
        $st->execute([$sku]);
    }
    return (bool) $st->fetchColumn();
}

/**
 * Verilen products.barcode değerinin veritabanında var olup olmadığını kontrol eder.
 */
function barcodeExistsInDb(PDO $pdo, string $barcode, ?int $excludeId = null): bool
{
    if ($excludeId !== null) {
        $st = $pdo->prepare('SELECT 1 FROM products WHERE barcode = ? AND id != ? LIMIT 1');
        $st->execute([$barcode, $excludeId]);
    } else {
        $st = $pdo->prepare('SELECT 1 FROM products WHERE barcode = ? LIMIT 1');
        $st->execute([$barcode]);
    }
    return (bool) $st->fetchColumn();
}

/**
 * accounts.code için DB'de kesinlikle bulunmayan benzersiz bir kod üretir.
 * Önce önerilen prefix + sayaç kombinasyonunu dener; çakışırsa sayacı artırır.
 *
 * @param array<string, true> $sessionCodes Bu oturumda zaten kullanılan kodlar (hızlı kontrol)
 */
function generateUniqueCode(PDO $pdo, string $prefix, array &$sessionCodes): string
{
    $counter = 1;
    do {
        $candidate = $prefix . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
        $counter++;
    } while (
        isset($sessionCodes[$candidate])
        || codeExistsInDb($pdo, $candidate)
    );
    return $candidate;
}

/**
 * products.sku için DB'de kesinlikle bulunmayan benzersiz bir SKU üretir.
 *
 * @param array<string, true> $sessionSkus Bu oturumda zaten kullanılan SKU'lar
 */
function generateUniqueSku(PDO $pdo, string $prefix, array &$sessionSkus): string
{
    $counter = 1;
    do {
        $candidate = $prefix . str_pad((string) $counter, 5, '0', STR_PAD_LEFT);
        $counter++;
    } while (
        isset($sessionSkus[$candidate])
        || skuExistsInDb($pdo, $candidate)
    );
    return $candidate;
}

// ============================================================================
// GÖÇ ÇALIŞTIRILMASI BAŞLAT — migration_runs
// ============================================================================

/** @var PDO $pdo */

// Yeni çalıştırma kaydı oluştur
$stmtRun = $pdo->prepare(
    'INSERT INTO migration_runs (file_name, total_rows, started_at)
     VALUES (?, 0, NOW())'
);
$stmtRun->execute(['cariler.csv + urunler.csv']);
$runId = (int) $pdo->lastInsertId();

$stats = ['imported' => 0, 'fixed' => 0, 'rejected' => 0, 'total' => 0];

// ============================================================================
// 1. CARİLER AKTARIMI
// ============================================================================

$carilerFile = __DIR__ . '/data/cariler.csv';

if (file_exists($carilerFile)) {
    [$fhC, $headersC, $delimC] = openCsv($carilerFile);

    if ($fhC !== false) {
        $rowNum      = 1;  // 1 = başlık satırı; döngü 2'den başlar
        $sessionCodes = []; // Bu oturumda kullanılan kodlar (hızlı arama)

        while (($row = fgetcsv($fhC, 0, $delimC)) !== false) {
            $rowNum++;
            if (count($row) < count($headersC)) {
                continue; // Eksik sütunlu satırı atla
            }
            $data  = array_combine($headersC, $row);
            $fixes = [];

            // ── Ünvan kontrolü ───────────────────────────────────────────────
            $unvan = trim($data['Ünvan'] ?? '');
            if ($unvan === '') {
                logMigration($pdo, $runId, 'Cariler', $rowNum, null, 'rejected',
                    'Ünvan alanı boş; satır reddedildi.', $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            // ── Cari Tipi standartlaştırma ───────────────────────────────────
            $tipRaw = mb_strtolower(trim($data['Tipi'] ?? ''), 'UTF-8');
            if (in_array($tipRaw, ['t', 'tedarikci', 'tedarikçi', 'tedari̇kçi'], true)) {
                $type = 'supplier';
            } elseif (in_array($tipRaw, ['both', 'her ikisi'], true)) {
                $type = 'both';
            } else {
                $type = 'customer';
            }

            // ── Cari Kodu — DB seviyesinde benzersizlik kontrolü ─────────────
            $rawCode = trim($data['Cari Kodu'] ?? '');

            // Mevcut kaydı bul (upsert için — name üzerinden)
            $checkName = $pdo->prepare('SELECT id, code FROM accounts WHERE name = ?');
            $checkName->execute([$unvan]);
            $existing = $checkName->fetch(PDO::FETCH_ASSOC);
            $existingId = $existing ? (int) $existing['id'] : null;

            // Kod belirleme mantığı:
            //   1. Boşsa → yeni kod üret
            //   2. Bu oturumda zaten kullanıldıysa → yeni kod üret (aynı CSV'de mükerrer)
            //   3. DB'de BAŞKA bir kayda aitse → yeni kod üret
            //   4. DB'de AYNI kayda (mevcut $existingId) aitse → güvenli, kullan
            //   5. DB'de hiç yoksa → güvenli, kullan

            $codeIsClean = false;
            if ($rawCode === '') {
                $fixes[] = 'Cari Kodu boş; otomatik benzersiz kod üretildi.';
            } elseif (isset($sessionCodes[$rawCode])) {
                $fixes[] = "Cari Kodu '$rawCode' bu aktarım oturumunda mükerrer; otomatik benzersiz kod üretildi.";
            } else {
                // DB'de bu kod başka bir kayda ait mi?
                $checkCode = $pdo->prepare('SELECT id FROM accounts WHERE code = ? LIMIT 1');
                $checkCode->execute([$rawCode]);
                $ownerOfCode = $checkCode->fetchColumn();

                if ($ownerOfCode === false) {
                    // DB'de hiç yok → temiz
                    $codeIsClean = true;
                } elseif ($existingId !== null && (int) $ownerOfCode === $existingId) {
                    // Zaten bu kayda ait → güncelleme senaryosu, güvenli
                    $codeIsClean = true;
                } else {
                    // Başka bir kayda ait → yeni kod üret
                    $fixes[] = "Cari Kodu '$rawCode' veritabanında başka bir kayda ait; otomatik benzersiz kod üretildi.";
                }
            }

            if ($codeIsClean) {
                $code = $rawCode;
            } else {
                $prefix = ($type === 'supplier') ? '320.99.' : '120.99.';
                $code   = generateUniqueCode($pdo, $prefix, $sessionCodes);
            }
            $sessionCodes[$code] = true;

            // ── Döviz standartlaştırma ───────────────────────────────────────
            $dovizRaw = mb_strtoupper(trim($data['Döviz'] ?? ''), 'UTF-8');
            if (in_array($dovizRaw, ['EUR', 'EURO', '€'], true)) {
                $currency = 'EUR';
            } else {
                $currency = 'TRY';
                if ($dovizRaw === '') {
                    $fixes[] = 'Döviz boş; TRY varsayıldı.';
                }
            }

            // ── Risk Limiti dönüşümü ─────────────────────────────────────────
            $riskRaw = mb_strtolower(trim($data['Risk Limiti'] ?? ''), 'UTF-8');
            if ($riskRaw === 'limitsiz' || $riskRaw === '') {
                $riskLimit = null; // NULL = limitsiz (şema yorumu: risk_limit NULL = sınırsız)
            } else {
                $riskLimit = parseTrNumber($riskRaw);
                if ($riskLimit === null) {
                    $fixes[] = "Risk Limiti '$riskRaw' sayıya çevrilemedi; NULL (limitsiz) atandı.";
                }
            }

            // ── Açılış Bakiyesi ve B/A ───────────────────────────────────────
            $balanceRaw = preg_replace('/\(.*?\)/', '', trim($data['Açılış Bakiyesi'] ?? ''));
            $bal        = parseTrNumber($balanceRaw) ?? 0.0;
            $baRaw      = mb_strtolower(trim($data['B/A'] ?? ''), 'UTF-8');
            // A/Alacak/alacaklı → biz borçluyuz (credit); diğerleri → müşteri borçlu (debit)
            $isCredit  = in_array($baRaw, ['a', 'alacak', 'alacaklı'], true);
            $debitBal  = $isCredit ? 0.0 : abs($bal);
            $creditBal = $isCredit ? abs($bal) : 0.0;

            // ── E-posta doğrulama ────────────────────────────────────────────
            $email = trim($data['E-posta'] ?? '');
            if ($email === '' || $email === '-') {
                $email = null;
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $fixes[] = "Geçersiz e-posta temizlendi ('$email').";
                $email   = null;
            }

            // ── Not / Bloke kontrolü ─────────────────────────────────────────
            $note      = trim($data['Not'] ?? '');
            $isBlocked = (
                mbContainsAny($note, ['konkordato', 'kapandı', 'kapandi', 'kapalı', 'kapali', 'peşin çalış', 'pesin calis'])
                || mbContainsAny(mb_strtolower($unvan, 'UTF-8'), ['kapandı', 'kapandi'])
            ) ? 1 : 0;
            if ($isBlocked) {
                $fixes[] = "Not/Ünvan incelemesi sonucu hesap bloke edildi (not: '$note').";
            }

            // ── Yardımcı alanlar ────────────────────────────────────────────
            $salesRepRaw = trim($data['Satışçı'] ?? '');
            $taxNo       = preg_replace('/\s+/', '', trim($data['VKN / TCKN'] ?? ''));
            $city        = mb_convert_case(trim($data['İl']    ?? ''), MB_CASE_TITLE, 'UTF-8');
            $district    = mb_convert_case(trim($data['İlçe']  ?? ''), MB_CASE_TITLE, 'UTF-8');
            $taxOffice   = trim($data['Vergi Dairesi'] ?? '');
            $phone       = trim($data['Telefon'] ?? '');

            // ── TRANSACTION: Her satır kendi içinde güvenli ──────────────────
            try {
                $pdo->beginTransaction();

                if ($existingId !== null) {
                    // ── Mevcut kaydı güncelle ────────────────────────────────
                    $upd = $pdo->prepare(
                        'UPDATE accounts SET
                             code = ?, type = ?, tax_no = ?, tax_office = ?,
                             phone = ?, email = ?, city = ?, district = ?,
                             currency = ?, risk_limit = ?,
                             is_credit_blocked = ?, sales_rep_raw = ?, notes = ?,
                             updated_at = NOW()
                         WHERE id = ?'
                    );
                    $upd->execute([
                        $code, $type,
                        $taxNo ?: null, $taxOffice ?: null, $phone ?: null, $email,
                        $city ?: null, $district ?: null,
                        $currency, $riskLimit,
                        $isBlocked, $salesRepRaw ?: null, $note ?: null,
                        $existingId,
                    ]);
                    $fixes[] = 'Mevcut kayıt güncellendi (upsert).';
                    // Açılış bakiyesi hareketi yalnızca ilk ekleme sırasında oluşturulur.

                } else {
                    // ── Yeni kayıt ekle ──────────────────────────────────────
                    $ins = $pdo->prepare(
                        'INSERT INTO accounts
                         (code, name, type, tax_no, tax_office, phone, email,
                          city, district, currency, risk_limit,
                          is_credit_blocked, sales_rep_raw, notes, is_active)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
                    );
                    $ins->execute([
                        $code, $unvan, $type,
                        $taxNo ?: null, $taxOffice ?: null, $phone ?: null, $email,
                        $city ?: null, $district ?: null,
                        $currency, $riskLimit,
                        $isBlocked, $salesRepRaw ?: null, $note ?: null,
                    ]);
                    $accId = (int) $pdo->lastInsertId();

                    // ── Açılış bakiyesi hareketi — account_transactions ──────
                    if ($bal != 0.0) {
                        $pdo->prepare(
                            'INSERT INTO account_transactions
                             (account_id, doc_type, doc_no, tx_date,
                              debit, credit, currency,
                              exchange_rate, try_debit, try_credit, description)
                             VALUES (?, "opening", ?, CURDATE(), ?, ?, ?, 1.0000, ?, ?, ?)'
                        )->execute([
                            $accId,
                            'AÇ-' . $code,
                            $debitBal,
                            $creditBal,
                            $currency,
                            $debitBal,
                            $creditBal,
                            'CSV aktarımı — açılış bakiyesi',
                        ]);
                    }
                }

                $pdo->commit();

            } catch (PDOException $e) {
                // Transaction başarısız → geri al, satırı reddet
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $hata = 'Veritabanı hatası — satır reddedildi: ' . $e->getMessage();
                logMigration($pdo, $runId, 'Cariler', $rowNum, "$code — $unvan", 'rejected', $hata, $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            $status = count($fixes) > 0 ? 'fixed' : 'imported';
            $stats[$status]++;
            $stats['total']++;
            logMigration(
                $pdo, $runId, 'Cariler', $rowNum,
                "$code — $unvan",
                $status,
                implode(' | ', $fixes) ?: 'Başarıyla aktarıldı.',
                $data
            );
        }
        fclose($fhC);
    }
}

// ============================================================================
// 2. ÜRÜNLER AKTARIMI
// ============================================================================

$urunlerFile = __DIR__ . '/data/urunler.csv';

// Depo ID'lerini al (schema'da MERKEZ ve OSB seed edilmiş)
$warehouseMap = [];
$whRows = $pdo->query('SELECT code, id FROM warehouses')->fetchAll(PDO::FETCH_ASSOC);
foreach ($whRows as $wh) {
    $warehouseMap[$wh['code']] = (int) $wh['id'];
}
$merkezWh = $warehouseMap['MERKEZ'] ?? 1;
$osbWh    = $warehouseMap['OSB']    ?? 2;

if (file_exists($urunlerFile)) {
    [$fhU, $headersU, $delimU] = openCsv($urunlerFile);

    if ($fhU !== false) {
        $rowNum      = 1;
        $sessionSkus = []; // Bu oturumda kullanılan SKU'lar

        while (($row = fgetcsv($fhU, 0, $delimU)) !== false) {
            $rowNum++;
            if (count($row) < count($headersU)) {
                continue;
            }
            $data  = array_combine($headersU, $row);
            $fixes = [];

            // ── Ürün Adı kontrolü ────────────────────────────────────────────
            $name = trim($data['Ürün Adı'] ?? '');
            if ($name === '') {
                logMigration($pdo, $runId, 'Ürünler', $rowNum, null, 'rejected',
                    'Ürün Adı boş; satır reddedildi.', $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            // ── KDV oranı standartlaştırma ───────────────────────────────────
            $kdvRaw = str_replace(['%', ' '], '', trim((string) ($data['KDV'] ?? '20')));
            $kdvRaw = str_replace(',', '.', $kdvRaw);
            $kdv    = (float) $kdvRaw;
            if ($kdv > 0 && $kdv < 1) {
                $kdv = round($kdv * 100); // 0.20 → 20
            }
            $kdv = (int) round($kdv);
            if (!in_array($kdv, [0, 1, 10, 18, 20], true)) {
                $validRates = [0, 1, 10, 18, 20];
                $closest    = $validRates[0];
                foreach ($validRates as $r) {
                    if (abs($r - $kdv) < abs($closest - $kdv)) {
                        $closest = $r;
                    }
                }
                $fixes[] = "KDV oranı '$kdvRaw' standart değil; %$closest olarak düzeltildi.";
                $kdv = $closest;
            }

            // ── Alış Fiyatı ──────────────────────────────────────────────────
            $buyRaw   = trim((string) ($data['Alış Fiyatı'] ?? ''));
            $buyPrice = parseTrNumber($buyRaw);
            if ($buyPrice === null || $buyPrice < 0) {
                $buyPrice = 0.0;
                $fixes[]  = $buyRaw === '' || $buyRaw === '-'
                    ? 'Alış fiyatı boş; 0 atandı.'
                    : "Alış fiyatı '$buyRaw' geçersiz; 0 atandı.";
            }

            // ── Satış Fiyatı ─────────────────────────────────────────────────
            $sellRaw = trim((string) ($data['Satış Fiyatı'] ?? ''));
            if ($sellRaw === '' || $sellRaw === '-'
                || mb_stripos($sellRaw, 'sorulacak') !== false) {
                logMigration($pdo, $runId, 'Ürünler', $rowNum, $name, 'rejected',
                    "Satış fiyatı geçersiz veya belirsiz ('$sellRaw'); ürün reddedildi.", $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            $sellPrice = parseTrNumber($sellRaw);
            if ($sellPrice === null || $sellPrice <= 0) {
                logMigration($pdo, $runId, 'Ürünler', $rowNum, $name, 'rejected',
                    "Satış fiyatı hesaplanamadı ('$sellRaw'); ürün reddedildi.", $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            // "KDV dahil" veya "+ KDV" yazıyorsa KDV hariç fiyata çevir
            if (mb_stripos($sellRaw, 'kdv dahil') !== false
                || mb_stripos($sellRaw, '+ kdv')    !== false) {
                $divisor   = 1 + ($kdv / 100);
                $sellPrice = $divisor > 0 ? round($sellPrice / $divisor, 2) : $sellPrice;
                $fixes[]   = "KDV dahil satış fiyatı KDV hariç fiyata çevrildi (%$kdv).";
            }

            // Alış >= Satış uyarısı
            if ($buyPrice > 0 && $buyPrice >= $sellPrice) {
                $fixes[] = sprintf(
                    'Uyarı: Alış fiyatı (%.2f) satış fiyatından (%.2f) yüksek veya eşit; kontrol edin.',
                    $buyPrice, $sellPrice
                );
            }

            // ── Stok Kodu — DB seviyesinde benzersizlik kontrolü ─────────────
            $rawSku = trim($data['Stok Kodu'] ?? '');

            // Mevcut ürünü bul (upsert — name üzerinden)
            $checkProdName = $pdo->prepare('SELECT id FROM products WHERE name = ?');
            $checkProdName->execute([$name]);
            $existingProdId = $checkProdName->fetchColumn();
            $existingProdId = $existingProdId !== false ? (int) $existingProdId : null;

            // SKU benzersizlik mantığı (accounts.code ile aynı strateji):
            //   1. Boşsa → yeni SKU üret
            //   2. Bu oturumda kullanıldıysa → yeni SKU üret
            //   3. DB'de BAŞKA bir kayda aitse → yeni SKU üret
            //   4. DB'de AYNI kayda aitse → güvenli
            //   5. DB'de hiç yoksa → güvenli

            $skuIsClean = false;
            if ($rawSku === '') {
                $fixes[] = 'Stok Kodu boş; otomatik benzersiz SKU üretildi.';
            } elseif (isset($sessionSkus[$rawSku])) {
                $fixes[] = "Stok Kodu '$rawSku' bu aktarım oturumunda mükerrer; otomatik benzersiz SKU üretildi.";
            } else {
                $checkSku = $pdo->prepare('SELECT id FROM products WHERE sku = ? LIMIT 1');
                $checkSku->execute([$rawSku]);
                $ownerOfSku = $checkSku->fetchColumn();

                if ($ownerOfSku === false) {
                    $skuIsClean = true;
                } elseif ($existingProdId !== null && (int) $ownerOfSku === $existingProdId) {
                    $skuIsClean = true;
                } else {
                    $fixes[] = "Stok Kodu '$rawSku' veritabanında başka bir ürüne ait; otomatik benzersiz SKU üretildi.";
                }
            }

            if ($skuIsClean) {
                $sku = $rawSku;
            } else {
                $sku = generateUniqueSku($pdo, 'STK-', $sessionSkus);
            }
            $sessionSkus[$sku] = true;

            // ── Barkod — DB seviyesinde mükerrer kontrolü ───────────────────
            $barcodeRaw = trim($data['Barkod'] ?? '');
            // Bilimsel notasyonu (8,60E+12) normal sayıya çevir
            if (preg_match('/^([\d,]+)[eE]\+(\d+)$/', str_replace(' ', '', $barcodeRaw), $bm)) {
                $base    = str_replace(',', '.', $bm[1]);
                $barcode = (string) (int) round((float) ($base . 'e+' . $bm[2]));
            } else {
                $barcode = preg_replace('/[^0-9]/', '', $barcodeRaw);
            }
            $barcode = ($barcode !== '' && strlen($barcode) >= 8) ? $barcode : null;

            // Barkod DB'de başka ürüne ait mi?
            if ($barcode !== null) {
                $checkBarcode = $pdo->prepare('SELECT id FROM products WHERE barcode = ? LIMIT 1');
                $checkBarcode->execute([$barcode]);
                $ownerOfBarcode = $checkBarcode->fetchColumn();

                if ($ownerOfBarcode !== false
                    && !($existingProdId !== null && (int) $ownerOfBarcode === $existingProdId)) {
                    $fixes[]  = "Barkod '$barcode' veritabanında başka bir ürüne ait; mükerrer barkod temizlendi.";
                    $barcode  = null;
                }
            }

            // ── Birim ve Birim Çevrim ─────────────────────────────────────────
            $saleUnit   = normalizeUnit($data['Birim'] ?? 'ADET');
            $convRaw    = trim($data['Birim Çevrim'] ?? '');
            $convFactor = parseConversionFactor($convRaw);

            // base_unit: çevrim açıklamasından tespit et ("1 torba = 50 kg" → KG)
            $baseUnit = $saleUnit;
            if (preg_match('/=\s*[\d.,]+\s*([a-zA-ZığüşöçİĞÜŞÖÇ²]+)/u', $convRaw, $bum)) {
                $baseUnit = normalizeUnit($bum[1]);
            }

            // ── Stok miktarları ──────────────────────────────────────────────
            $merkezRaw = trim((string) ($data['Merkez Depo'] ?? ''));
            $osbRaw    = trim((string) ($data['OSB Depo']    ?? ''));
            $merkezQty = parseTrNumber($merkezRaw) ?? 0.0;
            $osbQty    = parseTrNumber($osbRaw)    ?? 0.0;

            if ($merkezQty < 0 || $osbQty < 0) {
                $fixes[] = sprintf(
                    'Negatif stok tespit edildi (Merkez: %.3f, OSB: %.3f); sıfır olarak düzeltildi.',
                    $merkezQty, $osbQty
                );
                $merkezQty = max(0.0, $merkezQty);
                $osbQty    = max(0.0, $osbQty);
            }

            $critStock = parseTrNumber($data['Kritik Stok'] ?? '') ?? 0.0;

            // ── Kategori standartlaştırma ────────────────────────────────────
            $category = mb_convert_case(trim($data['Kategori'] ?? 'Genel'), MB_CASE_TITLE, 'UTF-8');

            // ── Tedarikçi — accounts tablosundaki kayda bağla ────────────────
            $supplierRaw = trim($data['Tedarikçi'] ?? '');
            $supplierId  = null;
            if ($supplierRaw !== '') {
                $suppCheck = $pdo->prepare(
                    "SELECT id FROM accounts WHERE name LIKE ? AND type IN ('supplier','both') LIMIT 1"
                );
                $suppCheck->execute(['%' . $supplierRaw . '%']);
                $suppRow = $suppCheck->fetchColumn();
                if ($suppRow !== false) {
                    $supplierId = (int) $suppRow;
                }
            }

            // ── TRANSACTION: Her satır kendi içinde güvenli ──────────────────
            try {
                $pdo->beginTransaction();

                if ($existingProdId !== null) {
                    // ── Mevcut ürünü güncelle ────────────────────────────────
                    $upd = $pdo->prepare(
                        'UPDATE products SET
                             sku = ?, barcode = ?, category = ?,
                             base_unit = ?, sale_unit = ?,
                             conversion_factor = ?,
                             purchase_price = ?, sale_price = ?,
                             vat_rate = ?, critical_stock = ?,
                             supplier_id = ?, supplier_raw = ?,
                             updated_at = NOW()
                         WHERE id = ?'
                    );
                    $upd->execute([
                        $sku, $barcode, $category,
                        $baseUnit, $saleUnit,
                        $convFactor,
                        $buyPrice, $sellPrice,
                        $kdv, $critStock,
                        $supplierId, $supplierRaw ?: null,
                        $existingProdId,
                    ]);
                    $fixes[] = 'Mevcut ürün güncellendi (upsert).';

                    // Açılış stok hareketi yalnızca ilk eklemede oluşur → mükerrer engelle
                    $smCheck = $pdo->prepare(
                        "SELECT COUNT(*) FROM stock_movements
                         WHERE product_id = ? AND movement_type = 'opening' AND ref_type = 'migration'"
                    );
                    $smCheck->execute([$existingProdId]);
                    if ((int) $smCheck->fetchColumn() === 0) {
                        insertOpeningStockMovements(
                            $pdo, $existingProdId,
                            $merkezWh, $osbWh,
                            $merkezQty, $osbQty,
                            $buyPrice, $convFactor
                        );
                    }

                } else {
                    // ── Yeni ürün ekle ────────────────────────────────────────
                    $ins = $pdo->prepare(
                        'INSERT INTO products
                         (sku, barcode, name, category, base_unit, sale_unit,
                          conversion_factor, purchase_price, sale_price,
                          vat_rate, critical_stock, supplier_id, supplier_raw, is_active)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
                    );
                    $ins->execute([
                        $sku, $barcode, $name, $category,
                        $baseUnit, $saleUnit,
                        $convFactor,
                        $buyPrice, $sellPrice,
                        $kdv, $critStock,
                        $supplierId, $supplierRaw ?: null,
                    ]);
                    $prodId = (int) $pdo->lastInsertId();

                    insertOpeningStockMovements(
                        $pdo, $prodId,
                        $merkezWh, $osbWh,
                        $merkezQty, $osbQty,
                        $buyPrice, $convFactor
                    );
                }

                $pdo->commit();

            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $hata = 'Veritabanı hatası — satır reddedildi: ' . $e->getMessage();
                logMigration($pdo, $runId, 'Ürünler', $rowNum, "$sku — $name", 'rejected', $hata, $data);
                $stats['rejected']++;
                $stats['total']++;
                continue;
            }

            $status = count($fixes) > 0 ? 'fixed' : 'imported';
            $stats[$status]++;
            $stats['total']++;
            logMigration(
                $pdo, $runId, 'Ürünler', $rowNum,
                "$sku — $name",
                $status,
                implode(' | ', $fixes) ?: 'Başarıyla aktarıldı.',
                $data
            );
        }
        fclose($fhU);
    }
}

// ============================================================================
// YARDIMCI: Açılış stok hareketleri ekle
// ============================================================================

/**
 * Merkez ve OSB deposu için açılış stok hareketlerini ekler.
 * Yalnızca miktar > 0 olduğunda hareket oluşturulur.
 * NOT: Bu fonksiyon transaction içinde çağrılmalıdır.
 */
function insertOpeningStockMovements(
    PDO $pdo,
    int $prodId,
    int $merkezWh,
    int $osbWh,
    float $merkezQty,
    float $osbQty,
    float $unitCost,
    float $convFactor
): void {
    $movStmt = $pdo->prepare(
        "INSERT INTO stock_movements
         (product_id, warehouse_id, movement_type,
          quantity_sale_unit, quantity_base_unit, unit_cost,
          ref_type, movement_date, note)
         VALUES (?, ?, 'opening', ?, ?, ?, 'migration', NOW(), 'Açılış stoğu — CSV aktarımı')"
    );
    if ($merkezQty > 0) {
        $movStmt->execute([
            $prodId, $merkezWh,
            $merkezQty,
            round($merkezQty * $convFactor, 3),
            $unitCost > 0 ? $unitCost : null,
        ]);
    }
    if ($osbQty > 0) {
        $movStmt->execute([
            $prodId, $osbWh,
            $osbQty,
            round($osbQty * $convFactor, 3),
            $unitCost > 0 ? $unitCost : null,
        ]);
    }
}

// ============================================================================
// ÇALIŞTIRILMAYI TAMAMLA — migration_runs güncelle
// ============================================================================

$pdo->prepare(
    'UPDATE migration_runs SET
         total_rows = ?, imported_count = ?, fixed_count = ?, rejected_count = ?,
         finished_at = NOW()
     WHERE id = ?'
)->execute([
    $stats['total'],
    $stats['imported'],
    $stats['fixed'],
    $stats['rejected'],
    $runId,
]);

// Aktarım raporuna yönlendir
header('Location: migration_report.php?run_id=' . $runId);
exit;
