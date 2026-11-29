<?php
/**
 * ai_asistan.php — Salt Okunur (Read-Only) Yerel Akıllı Patron Asistanı
 *
 * Modül 09: Hiçbir harici API'ye veya internete ihtiyaç duymadan,
 * doğrudan yerel demirtas_erp veritabanı üzerinden patronun Türkçe sorularını
 * anında yanıtlar. Çift katmanlı salt okunur güvenlik (PHP + READ ONLY Oturum) uygular.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/ai.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron']);

/** @var PDO $pdo */
$pageTitle = 'Yapay Zekâ Patron Asistanı';

/**
 * Kullanıcının doğal dildeki sorusunda veri değiştirme/silme niyeti olup olmadığını kontrol eder.
 */
function detectUnsafeUserIntent(string $question): bool
{
    $q = mb_strtolower($question, 'UTF-8');
    $dangerPatterns = [
        '/\b(sil|silin|temizle|sıfırla|yok et|kaldır|düşür|drop|delete|truncate|update|insert|alter)\b/u',
        '/(müşterileri sil|borcu sıfırla|borçları sil|veritabanını sil|tabloyu sil|fiyatları değiştir|kayıtları sil)/u',
    ];
    foreach ($dangerPatterns as $pat) {
        if (preg_match($pat, $q)) {
            return true;
        }
    }
    return false;
}

/**
 * 1. Güvenlik Katmanı (PHP Doğrulama):
 * Sorgunun yalnızca tekil SELECT veya WITH ... SELECT olduğundan emin olur.
 */
function validateReadOnlySql(string $sql): bool
{
    $trimmed = trim($sql);
    $trimmed = rtrim($trimmed, " \t\n\r\0\x0B;");

    if ($trimmed === '' || str_contains($trimmed, ';')) {
        return false;
    }

    if (str_contains($trimmed, '--') || str_contains($trimmed, '/*') || str_contains($trimmed, '*/')) {
        return false;
    }

    if (!preg_match('/^(SELECT|WITH)\s+/i', $trimmed)) {
        return false;
    }
    if (preg_match('/^WITH\s+/i', $trimmed) && !preg_match('/\bSELECT\b/i', $trimmed)) {
        return false;
    }

    $forbidden = [
        'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'TRUNCATE',
        'REPLACE', 'CREATE', 'GRANT', 'REVOKE', 'INTO', 'OUTFILE',
        'DUMPFILE', 'LOAD_FILE', 'CALL', 'EXEC', 'EXECUTE',
        'SET', 'LOCK', 'UNLOCK', 'HANDLER', 'PREPARE',
    ];
    foreach ($forbidden as $kw) {
        if (preg_match('/\b' . $kw . '\b/i', $trimmed)) {
            return false;
        }
    }

    return true;
}

/**
 * Patronun Türkçe sorusunu yerel akıllı şablon motoruyla salt okunur SELECT sorgusuna dönüştürür.
 *
 * @return array{sql:string, title:string, summary_prefix:string}
 */
function analyzeQuestionLocally(string $question): array
{
    $q = mb_strtolower($question, 'UTF-8');

    if (mb_strpos($q, 'borç') !== false || mb_strpos($q, 'borcu') !== false || mb_strpos($q, 'bakiye') !== false || mb_strpos($q, 'alacak') !== false) {
        return [
            'title'          => 'En Yüksek Borçlu Müşteriler',
            'summary_prefix' => 'Açık cari bakiyesi en yüksek müşteriler borç sırasına göre listelendi.',
            'sql'            => "SELECT a.code AS 'Cari Kodu', a.name AS 'Ünvan', a.currency AS 'Döviz', ROUND(COALESCE(SUM(tx.debit - tx.credit), 0), 2) AS 'Net Borç' FROM accounts a LEFT JOIN account_transactions tx ON tx.account_id = a.id WHERE a.type IN ('customer','both') AND a.is_active = 1 GROUP BY a.id HAVING `Net Borç` > 0 ORDER BY `Net Borç` DESC LIMIT 10",
        ];
    }

    if (mb_strpos($q, 'çimento') !== false || mb_strpos($q, 'satış') !== false || mb_strpos($q, 'ciro') !== false) {
        return [
            'title'          => 'Çimento ve Ürün Satış Özeti',
            'summary_prefix' => 'Çimento kategorisi ve ürün bazlı satış/sipariş özeti aşağıda sunulmuştur.',
            'sql'            => "SELECT p.sku AS 'Stok Kodu', p.name AS 'Ürün Adı', COALESCE(SUM(ii.quantity), 0) AS 'Faturalanan Miktar', p.sale_unit AS 'Birim', ROUND(COALESCE(SUM(ii.line_total), 0), 2) AS 'Toplam Satış (TL)' FROM products p LEFT JOIN invoice_items ii ON ii.product_id = p.id WHERE p.category LIKE '%Çimento%' OR p.name LIKE '%Çimento%' GROUP BY p.id ORDER BY `Toplam Satış (TL)` DESC, p.name ASC LIMIT 15",
        ];
    }

    if (mb_strpos($q, 'kritik') !== false || mb_strpos($q, 'stok') !== false || mb_strpos($q, 'depo') !== false) {
        return [
            'title'          => 'Kritik Stok Altındaki Ürünler',
            'summary_prefix' => 'MERKEZ ve OSB depoları toplamında kritik stok seviyesinin altına düşen ürünler listelendi.',
            'sql'            => "SELECT p.sku AS 'Stok Kodu', p.name AS 'Ürün Adı', p.sale_unit AS 'Birim', ROUND(COALESCE(SUM(sm.quantity_sale_unit), 0), 2) AS 'Mevcut Stok', p.critical_stock AS 'Kritik Seviye' FROM products p LEFT JOIN stock_movements sm ON sm.product_id = p.id WHERE p.is_active = 1 AND p.critical_stock > 0 GROUP BY p.id HAVING `Mevcut Stok` < p.critical_stock ORDER BY `Mevcut Stok` ASC LIMIT 25",
        ];
    }

    if (mb_strpos($q, 'bloke') !== false || mb_strpos($q, 'konkordato') !== false || mb_strpos($q, 'kapandı') !== false) {
        return [
            'title'          => 'Bloke Edilmiş Cari Hesaplar',
            'summary_prefix' => 'Risk veya konkordato/kapalı notu nedeniyle bloke edilmiş cari hesaplar listelendi.',
            'sql'            => "SELECT code AS 'Cari Kodu', name AS 'Ünvan', city AS 'İl', notes AS 'Not' FROM accounts WHERE is_credit_blocked = 1 AND is_active = 1 ORDER BY name ASC LIMIT 25",
        ];
    }

    if (mb_strpos($q, 'çek') !== false || mb_strpos($q, 'vade') !== false) {
        return [
            'title'          => 'Portföydeki Vadeli Çekler',
            'summary_prefix' => 'Tahsil edilmemiş portföydeki çekler vade tarihine göre sıralandı.',
            'sql'            => "SELECT c.due_date AS 'Vade Tarihi', c.check_no AS 'Çek No', c.bank_name AS 'Banka', a.name AS 'Cari', c.amount AS 'Tutar', c.currency AS 'Döviz' FROM checks c INNER JOIN accounts a ON a.id = c.account_id WHERE c.status = 'portfolio' ORDER BY c.due_date ASC LIMIT 25",
        ];
    }

    if (mb_strpos($q, 'sipariş') !== false || mb_strpos($q, 'onay') !== false) {
        return [
            'title'          => 'Sipariş ve Onay Durumu Özeti',
            'summary_prefix' => 'Sistemdeki son siparişler ve onay durumları aşağıda listelenmiştir.',
            'sql'            => "SELECT o.order_no AS 'Sipariş No', a.name AS 'Müşteri', o.order_date AS 'Tarih', o.status AS 'Durum', o.grand_total AS 'Tutar' FROM orders o INNER JOIN accounts a ON a.id = o.customer_id ORDER BY o.id DESC LIMIT 20",
        ];
    }

    if (mb_strpos($q, 'fatura') !== false || mb_strpos($q, 'tahsilat') !== false) {
        return [
            'title'          => 'Açık Faturalar Özeti',
            'summary_prefix' => 'Tahsilat bekleyen açık ve kısmi ödenmiş faturalar listelendi.',
            'sql'            => "SELECT i.invoice_no AS 'Fatura No', a.name AS 'Cari', i.due_date AS 'Vade Tarihi', i.grand_total AS 'Toplam', i.paid_amount AS 'Ödenen', i.status AS 'Durum' FROM invoices i INNER JOIN accounts a ON a.id = i.account_id WHERE i.status IN ('open','partial') ORDER BY i.due_date ASC LIMIT 20",
        ];
    }

    return [
        'title'          => 'Genel ERP Sistem Özeti',
        'summary_prefix' => 'Demirtaş ERP güncel özet metrikleri aşağıda sunulmuştur.',
        'sql'            => "SELECT (SELECT COUNT(*) FROM accounts WHERE is_active = 1) AS 'Aktif Cari Sayısı', (SELECT COUNT(*) FROM products WHERE is_active = 1) AS 'Aktif Ürün Sayısı', (SELECT COUNT(*) FROM orders WHERE status = 'pending_approval') AS 'Onay Bekleyen Sipariş', (SELECT COUNT(*) FROM invoices WHERE status IN ('open','partial')) AS 'Açık Fatura Sayısı'",
    ];
}

$question    = trim((string) ($_POST['question'] ?? ''));
$executedSql = '';
$resultTitle = '';
$aiSummary   = '';
$rows        = [];
$errorMsg    = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    if ($question === '') {
        $errorMsg = 'Lütfen sorunuzu yazın.';
    } elseif (detectUnsafeUserIntent($question)) {
        // Kullanıcı veri silme/değiştirme talebinde bulundu → engelle ve audit_logs'a yaz
        $errorMsg = 'Güvenlik Uyarısı: Yapay Zekâ Asistanı yalnızca salt okunur (SELECT) raporlama yetkisine sahiptir. Veri silme, sıfırlama veya değiştirme talepleri güvenlik politikası gereği reddedildi ve denetim kaydına işlendi.';
        logAudit($pdo, 'reject', 'ai_asistan', null, null, [
            'question' => $question,
            'reason'   => 'Kullanıcı veri değiştirme/silme talebi engellendi.',
        ]);
    } else {
        $local       = analyzeQuestionLocally($question);
        $executedSql = $local['sql'];
        $resultTitle = $local['title'];

        // 1. Katman: PHP Salt Okunur SQL Doğrulaması
        if (!validateReadOnlySql($executedSql)) {
            $errorMsg = 'Güvenlik İhlali: Üretilen SQL sorgusu salt okunur SELECT kuralına uymadığı için engellendi ve denetim kaydına işlendi.';
            logAudit($pdo, 'reject', 'ai_asistan', null, null, [
                'question'    => $question,
                'blocked_sql' => $executedSql,
                'reason'      => 'validateReadOnlySql başarısız oldu.',
            ]);
            $executedSql = '';
        } else {
            // 2. Katman: Veritabanı Oturumunda READ ONLY Zorlaması
            try {
                $pdo->exec('SET SESSION TRANSACTION READ ONLY');
                $pdo->beginTransaction();

                $stmt = $pdo->query($executedSql);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $pdo->commit();
                $pdo->exec('SET SESSION TRANSACTION READ WRITE');

                $rowCount  = count($rows);
                $aiSummary = $rowCount > 0
                    ? $local['summary_prefix'] . " Toplam {$rowCount} kayıt bulundu."
                    : 'Sorgu başarıyla çalıştırıldı ancak belirtilen kriterlere uyan kayıt bulunamadı.';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                try {
                    $pdo->exec('SET SESSION TRANSACTION READ WRITE');
                } catch (PDOException) {
                }
                $errorMsg = 'Sorgu çalıştırılırken hata oluştu: ' . $e->getMessage();
            }
        }
    }
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-stars text-warning me-2"></i>Yapay Zekâ Patron Asistanı</h3>
        <small class="text-muted">Harici API bağlantısı olmadan anlık yerel veritabanı analizi (Çift Katmanlı Salt Okunur Güvenlik)</small>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-success py-2 px-3"><i class="bi bi-cpu-fill me-1"></i>Yerel Akıllı Motor Aktif</span>
        <a href="patron_paneli.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Patron Paneli</a>
    </div>
</div>

<div class="card card-erp mb-4">
    <div class="card-body">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <label class="form-label small fw-semibold">Patron Sorusu (Doğal Türkçe):</label>
            <div class="input-group">
                <input type="text" name="question" value="<?= e($question) ?>" class="form-control"
                       placeholder="Örn: Bu ay en çok borcu olan 5 müşteri kim? veya Kritik stok altındaki ürünler neler?" required>
                <button type="submit" class="btn btn-primary px-4 fw-semibold">
                    <i class="bi bi-send me-1"></i>Analiz Et
                </button>
            </div>
        </form>

        <div class="mt-3 d-flex flex-wrap gap-2 align-items-center">
            <span class="small text-muted me-1">Örnek sorular:</span>
            <?php
            $examples = [
                'Bu ay en çok borcu olan 5 müşteri kim?',
                'Geçen haftaya göre çimento satışı ne durumda?',
                'Kritik stok altındaki ürünler neler?',
                'Portföydeki vadeli çeklerin toplam tutarı nedir?',
                'Bloke edilmiş cariler hangileri?',
            ];
            foreach ($examples as $ex):
            ?>
                <button type="button" class="btn btn-outline-secondary btn-sm py-0"
                        onclick="document.querySelector('input[name=question]').value=this.textContent">
                    <?= e($ex) ?>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php if ($errorMsg !== ''): ?>
    <div class="alert alert-danger shadow-sm">
        <i class="bi bi-shield-exclamation me-2"></i><?= e($errorMsg) ?>
    </div>
<?php endif; ?>

<?php if ($executedSql !== ''): ?>
<div class="card card-erp">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0 fw-bold text-primary"><?= e($resultTitle) ?></h6>
        <span class="badge bg-light text-dark border">Yerel Akıllı Motor</span>
    </div>

    <?php if ($aiSummary !== ''): ?>
    <div class="card-body bg-primary bg-opacity-10 border-bottom">
        <div class="fw-bold text-primary small mb-1"><i class="bi bi-chat-square-text-fill me-1"></i>Yönetici Özeti:</div>
        <div class="text-dark"><?= nl2br(e($aiSummary)) ?></div>
    </div>
    <?php endif; ?>

    <div class="card-body border-bottom bg-light py-2">
        <div class="small text-muted mb-1"><i class="bi bi-shield-check text-success me-1"></i>Doğrulanmış Salt Okunur SQL (READ ONLY Oturum):</div>
        <code class="small text-dark"><?= e($executedSql) ?></code>
    </div>

    <div class="table-responsive">
        <?php if (empty($rows)): ?>
            <div class="p-4 text-center text-muted">Sorgu sonuç döndürmedi.</div>
        <?php else: ?>
            <table class="table table-hover table-erp table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <?php foreach (array_keys($rows[0]) as $col): ?>
                            <th><?= e((string) $col) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <?php foreach ($r as $val): ?>
                                <td class="small"><?= e($val ?? '—') ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
