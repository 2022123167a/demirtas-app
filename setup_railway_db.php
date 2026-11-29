<?php
/**
 * setup_railway_db.php — Railway / Canlı Sunucu Tek Tık Veritabanı Kurulum Betiği
 *
 * `database_dump.sql` (tüm tablolar + aktarılmış güncel veriler) veya
 * `schema.sql` (yalnızca temiz şema + başlangıç kullanıcıları) dosyasını
 * bağlı MySQL veritabanına güvenli biçimde yükler.
 *
 * GÜVENLİK NOTU: Kurulum tamamlandıktan sonra bu dosyayı sunucudan silmeniz önerilir.
 */

declare(strict_types=1);

@set_time_limit(300);
@ini_set('memory_limit', '256M');

session_start();

require_once __DIR__ . '/config/db.php';

/** @var PDO $pdo */

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (empty($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['setup_csrf'];

/**
 * SQL dosyasını tırnak içi noktalı virgülleri (ör. JSON veya metin notları) bozmadan
 * tekil SQL ifadelerine ayırır.
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer     = '';
    $len        = strlen($sql);
    $inSingle   = false;
    $inDouble   = false;
    $inBacktick = false;
    $inLineCmt  = false;
    $inBlockCmt = false;

    for ($i = 0; $i < $len; $i++) {
        $ch   = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineCmt) {
            if ($ch === "\n") {
                $inLineCmt = false;
            }
            continue;
        }

        if ($inBlockCmt) {
            if ($ch === '*' && $next === '/') {
                $inBlockCmt = false;
                $i++;
            }
            continue;
        }

        // Satır içi -- veya # yorumları (tırnak dışındayken)
        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLineCmt = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $inLineCmt = true;
                continue;
            }
            // Normal blok yorumları atla; ancak /*! ... */ MySQL koşullu yorumlarını koru
            if ($ch === '/' && $next === '*' && ($i + 2 < $len && $sql[$i + 2] !== '!')) {
                $inBlockCmt = true;
                $i++;
                continue;
            }
        }

        // Kaçış karakteri
        if (($inSingle || $inDouble) && $ch === '\\' && $next !== '') {
            $buffer .= $ch . $next;
            $i++;
            continue;
        }

        // Tırnak durumları
        if ($ch === "'" && !$inDouble && !$inBacktick) {
            if ($inSingle && $next === "'") {
                $buffer .= "''";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
            $buffer  .= $ch;
            continue;
        }

        if ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
            $buffer  .= $ch;
            continue;
        }

        if ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
            $buffer    .= $ch;
            continue;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

/**
 * Mevcut tablo listesini döndürür.
 *
 * @return string[]
 */
function getExistingTables(PDO $pdo): array
{
    return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

$dumpPath   = __DIR__ . '/database_dump.sql';
$schemaPath = __DIR__ . '/schema.sql';
$hasDump    = is_file($dumpPath) && filesize($dumpPath) > 0;
$hasSchema  = is_file($schemaPath) && filesize($schemaPath) > 0;

$existingTables = getExistingTables($pdo);
$statusType     = '';
$statusMsg      = '';
$executedCount  = 0;
$tableCounts    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $mode       = (string) ($_POST['mode'] ?? 'dump');
    $confirm    = isset($_POST['confirm_overwrite']);

    if (!hash_equals($csrfToken, $postedCsrf)) {
        $statusType = 'danger';
        $statusMsg  = 'Güvenlik doğrulaması (CSRF) başarısız oldu. Sayfayı yenileyip tekrar deneyin.';
    } elseif (!empty($existingTables) && !$confirm) {
        $statusType = 'warning';
        $statusMsg  = 'Veritabanında zaten tablolar mevcut. Üzerine yazmak için onay kutusunu işaretleyin.';
    } else {
        $targetFile = ($mode === 'schema') ? $schemaPath : $dumpPath;
        if (!is_file($targetFile)) {
            $statusType = 'danger';
            $statusMsg  = 'Seçilen SQL dosyası sunucuda bulunamadı: ' . basename($targetFile);
        } else {
            try {
                $rawSql     = (string) file_get_contents($targetFile);
                $statements = splitSqlStatements($rawSql);

                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

                foreach ($statements as $stmt) {
                    // Bulut veritabanında yetki hatasına yol açan CREATE DATABASE / USE komutlarını atla
                    if (preg_match('/^(CREATE\s+DATABASE|USE\s+)/i', ltrim($stmt))) {
                        continue;
                    }
                    $pdo->exec($stmt);
                    $executedCount++;
                }

                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

                $existingTables = getExistingTables($pdo);
                $statusType     = 'success';
                $statusMsg      = sprintf(
                    '%s başarıyla yüklendi! Toplam %d SQL ifadesi çalıştırıldı (%d tablo hazır).',
                    basename($targetFile),
                    $executedCount,
                    count($existingTables)
                );
            } catch (Throwable $e) {
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                } catch (Throwable) {
                }
                $statusType = 'danger';
                $statusMsg  = 'Yükleme sırasında hata oluştu: ' . $e->getMessage();
            }
        }
    }
}

$checkTables = ['users', 'warehouses', 'accounts', 'products', 'stock_movements', 'orders', 'invoices', 'checks'];
foreach ($checkTables as $tbl) {
    if (in_array($tbl, $existingTables, true)) {
        try {
            $tableCounts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        } catch (Throwable) {
            $tableCounts[$tbl] = -1;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Railway Veritabanı Kurulumu — Demirtaş ERP</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head>
<body class="bg-light py-4">
<div class="container" style="max-width: 760px;">
    <div class="card shadow-sm border-0">
        <div class="card-header bg-primary text-white py-3">
            <h5 class="mb-0 fw-bold">Demirtaş ERP — Tek Tık Veritabanı Kurulumu (Railway / Bulut)</h5>
        </div>
        <div class="card-body p-4">
            <div class="alert alert-secondary small mb-3">
                <div><strong>Bağlı Sunucu:</strong> <code><?= h(DB_HOST) ?>:<?= h(DB_PORT) ?></code></div>
                <div><strong>Veritabanı:</strong> <code><?= h(DB_NAME) ?></code></div>
                <div><strong>Mevcut Tablo Sayısı:</strong> <span class="badge bg-dark"><?= count($existingTables) ?></span></div>
            </div>

            <?php if ($statusMsg !== ''): ?>
                <div class="alert alert-<?= h($statusType) ?>"><?= h($statusMsg) ?></div>
            <?php endif; ?>

            <form method="post" class="mb-4">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

                <div class="mb-3">
                    <label class="form-label fw-semibold">Kurulum Kaynağı Seçin:</label>
                    <?php if ($hasDump): ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="mode" id="modeDump" value="dump" checked>
                            <label class="form-check-label" for="modeDump">
                                <strong>Tam Yedek (<code>database_dump.sql</code>)</strong> — Önerilen: Tüm tablolar, cariler, ürünler, stoklar, faturalar ve kullanıcılar tek tıkla yüklenir.
                            </label>
                        </div>
                    <?php endif; ?>
                    <?php if ($hasSchema): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="mode" id="modeSchema" value="schema" <?= !$hasDump ? 'checked' : '' ?>>
                            <label class="form-check-label" for="modeSchema">
                                <strong>Sadece Temiz Şema (<code>schema.sql</code>)</strong> — Tablolar ve test kullanıcıları kurulur; ardından <a href="import.php">import.php</a> ile CSV aktarımı yapabilirsiniz.
                            </label>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($existingTables)): ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirm_overwrite" id="confirmOverwrite" value="1">
                        <label class="form-check-label text-danger fw-semibold" for="confirmOverwrite">
                            Mevcut <?= count($existingTables) ?> tablonun silinip yeniden yüklenmesini onaylıyorum.
                        </label>
                    </div>
                <?php endif; ?>

                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary fw-semibold px-4">Veritabanını Şimdi Kur</button>
                    <a href="login.php" class="btn btn-success fw-semibold px-4">Giriş Ekranına Git (login.php)</a>
                    <a href="import.php" class="btn btn-outline-secondary">CSV Aktarımı (import.php)</a>
                </div>
            </form>

            <?php if (!empty($tableCounts)): ?>
                <h6 class="fw-bold mb-2">Güncel Tablo Kayıt Sayıları</h6>
                <div class="row g-2 mb-3">
                    <?php foreach ($tableCounts as $tName => $cnt): ?>
                        <div class="col-6 col-md-3">
                            <div class="border rounded p-2 bg-white text-center">
                                <div class="small text-muted"><code><?= h($tName) ?></code></div>
                                <div class="fs-5 fw-bold text-primary"><?= number_format($cnt, 0, ',', '.') ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="alert alert-warning small mb-0">
                <strong>Güvenlik Hatırlatması:</strong> Kurulum tamamlandıktan sonra yetkisiz sıfırlamaları önlemek için <code>setup_railway_db.php</code> ve <code>database_dump.sql</code> dosyalarını canlı ortamdan kaldırmanız önerilir.
            </div>
        </div>
    </div>
</div>
</body>
</html>
