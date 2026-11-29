<?php
/**
 * yaslandirma.php — Cari Yaşlandırma Raporu
 *
 * Modül 02: Açık alacaklar için 0-30 gün, 31-60 gün, 61-90 gün ve 90+ gün
 * vade dilimlerine göre yaşlandırma analizi ve dövizli carilerde TL karşılığı.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Cari Yaşlandırma Raporu';
$eurInfo   = getLatestEurRate($pdo);
$eurRate   = (float) $eurInfo['selling_rate'];

$search = trim((string) ($_GET['q'] ?? ''));

// Açık satış faturalarından + açılış borç hareketlerinden yaşlandırma dilimlerini hesapla
$sql = "SELECT
            a.id,
            a.code,
            a.name,
            a.currency,
            a.risk_limit,
            a.is_credit_blocked,
            COALESCE(inv_agg.b0_30, 0)  + COALESCE(op_agg.b0_30, 0)  AS bucket_0_30,
            COALESCE(inv_agg.b31_60, 0) + COALESCE(op_agg.b31_60, 0) AS bucket_31_60,
            COALESCE(inv_agg.b61_90, 0) + COALESCE(op_agg.b61_90, 0) AS bucket_61_90,
            COALESCE(inv_agg.b90_plus, 0) + COALESCE(op_agg.b90_plus, 0) AS bucket_90_plus
        FROM accounts a
        LEFT JOIN (
            SELECT
                account_id,
                SUM(CASE WHEN GREATEST(DATEDIFF(CURDATE(), due_date), 0) BETWEEN 0 AND 30 THEN (grand_total - paid_amount) ELSE 0 END) AS b0_30,
                SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 31 AND 60 THEN (grand_total - paid_amount) ELSE 0 END) AS b31_60,
                SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 61 AND 90 THEN (grand_total - paid_amount) ELSE 0 END) AS b61_90,
                SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) > 90 THEN (grand_total - paid_amount) ELSE 0 END) AS b90_plus
            FROM invoices
            WHERE invoice_type = 'sales' AND status IN ('open', 'partial')
            GROUP BY account_id
        ) inv_agg ON inv_agg.account_id = a.id
        LEFT JOIN (
            SELECT
                account_id,
                SUM(CASE WHEN GREATEST(DATEDIFF(CURDATE(), COALESCE(due_date, tx_date)), 0) BETWEEN 0 AND 30 THEN (debit - credit) ELSE 0 END) AS b0_30,
                SUM(CASE WHEN DATEDIFF(CURDATE(), COALESCE(due_date, tx_date)) BETWEEN 31 AND 60 THEN (debit - credit) ELSE 0 END) AS b31_60,
                SUM(CASE WHEN DATEDIFF(CURDATE(), COALESCE(due_date, tx_date)) BETWEEN 61 AND 90 THEN (debit - credit) ELSE 0 END) AS b61_90,
                SUM(CASE WHEN DATEDIFF(CURDATE(), COALESCE(due_date, tx_date)) > 90 THEN (debit - credit) ELSE 0 END) AS b90_plus
            FROM account_transactions
            WHERE doc_type = 'opening' AND debit > credit
            GROUP BY account_id
        ) op_agg ON op_agg.account_id = a.id
        WHERE a.is_active = 1";

$params = [];
if ($search !== '') {
    $sql .= ' AND (a.code LIKE ? OR a.name LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

$sql .= ' HAVING (bucket_0_30 + bucket_31_60 + bucket_61_90 + bucket_90_plus) > 0
          ORDER BY (bucket_0_30 + bucket_31_60 + bucket_61_90 + bucket_90_plus) DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Genel TL toplamları
$totalsTry = [
    'b0_30'    => 0.0,
    'b31_60'   => 0.0,
    'b61_90'   => 0.0,
    'b90_plus' => 0.0,
    'total'    => 0.0,
];

foreach ($rows as $r) {
    $curr = $r['currency'];
    $totalsTry['b0_30']    += convertToTry((float) $r['bucket_0_30'], $curr, $eurRate);
    $totalsTry['b31_60']   += convertToTry((float) $r['bucket_31_60'], $curr, $eurRate);
    $totalsTry['b61_90']   += convertToTry((float) $r['bucket_61_90'], $curr, $eurRate);
    $totalsTry['b90_plus'] += convertToTry((float) $r['bucket_90_plus'], $curr, $eurRate);
}
$totalsTry['total'] = $totalsTry['b0_30'] + $totalsTry['b31_60'] + $totalsTry['b61_90'] + $totalsTry['b90_plus'];

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-clock-history text-primary me-2"></i>Cari Yaşlandırma Raporu</h3>
        <small class="text-muted">Açık alacakların vade gün dilimlerine göre dağılımı (TCMB EUR: <?= number_format($eurRate, 4, ',', '.') ?> ₺)</small>
    </div>
    <button onclick="window.print()" class="btn btn-primary btn-sm">
        <i class="bi bi-printer me-1"></i>Yazdır / PDF
    </button>
</div>

<!-- Özet Kartları (TL Bazlı) -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card card-erp border-start border-4 border-success">
            <div class="card-body py-3">
                <div class="small text-muted">0–30 Gün (TL Karşılığı)</div>
                <div class="fs-4 fw-bold text-success"><?= number_format($totalsTry['b0_30'], 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card card-erp border-start border-4 border-info">
            <div class="card-body py-3">
                <div class="small text-muted">31–60 Gün (TL Karşılığı)</div>
                <div class="fs-4 fw-bold text-info"><?= number_format($totalsTry['b31_60'], 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card card-erp border-start border-4 border-warning">
            <div class="card-body py-3">
                <div class="small text-muted">61–90 Gün (TL Karşılığı)</div>
                <div class="fs-4 fw-bold text-warning"><?= number_format($totalsTry['b61_90'], 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card card-erp border-start border-4 border-danger">
            <div class="card-body py-3">
                <div class="small text-muted">90+ Gün (Gecikmiş Alacak)</div>
                <div class="fs-4 fw-bold text-danger"><?= number_format($totalsTry['b90_plus'], 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
</div>

<!-- Arama -->
<form method="get" class="card card-erp card-body mb-3 py-2 no-print">
    <div class="row g-2 align-items-center">
        <div class="col-md-5">
            <input type="text" name="q" value="<?= e($search) ?>" class="form-control form-control-sm"
                   placeholder="Cari kodu veya ünvan ara...">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-search me-1"></i>Filtrele</button>
            <a href="yaslandirma.php" class="btn btn-outline-secondary btn-sm">Temizle</a>
        </div>
    </div>
</form>

<!-- Yaşlandırma Tablosu -->
<div class="card card-erp">
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Cari Kodu</th>
                    <th>Ünvan</th>
                    <th class="text-center">Döviz</th>
                    <th class="text-end">0–30 Gün</th>
                    <th class="text-end">31–60 Gün</th>
                    <th class="text-end">61–90 Gün</th>
                    <th class="text-end">90+ Gün</th>
                    <th class="text-end">Toplam Alacak</th>
                    <th class="text-end">TL Karşılığı</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-5">Açık alacak kaydı bulunamadı.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rows as $r): ?>
                        <?php
                        $b0 = (float) $r['bucket_0_30'];
                        $b1 = (float) $r['bucket_31_60'];
                        $b2 = (float) $r['bucket_61_90'];
                        $b3 = (float) $r['bucket_90_plus'];
                        $rowTotal = $b0 + $b1 + $b2 + $b3;
                        $rowTry   = convertToTry($rowTotal, $r['currency'], $eurRate);
                        ?>
                        <tr class="<?= $b3 > 0 ? 'table-danger' : '' ?>">
                            <td class="font-monospace small">
                                <a href="cari_detay.php?id=<?= (int) $r['id'] ?>" class="text-decoration-none"><?= e($r['code']) ?></a>
                            </td>
                            <td class="small fw-semibold">
                                <a href="cari_detay.php?id=<?= (int) $r['id'] ?>" class="text-dark text-decoration-none"><?= e($r['name']) ?></a>
                                <?php if ((int) $r['is_credit_blocked'] === 1): ?>
                                    <span class="badge bg-danger ms-1">Blokeli</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center small"><?= e($r['currency']) ?></td>
                            <td class="text-end small"><?= number_format($b0, 2, ',', '.') ?></td>
                            <td class="text-end small"><?= number_format($b1, 2, ',', '.') ?></td>
                            <td class="text-end small"><?= number_format($b2, 2, ',', '.') ?></td>
                            <td class="text-end small fw-bold <?= $b3 > 0 ? 'text-danger' : '' ?>"><?= number_format($b3, 2, ',', '.') ?></td>
                            <td class="text-end small fw-bold"><?= number_format($rowTotal, 2, ',', '.') ?> <?= e($r['currency']) ?></td>
                            <td class="text-end small fw-semibold text-primary"><?= number_format($rowTry, 2, ',', '.') ?> ₺</td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($rows)): ?>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="8" class="text-end">Genel Toplam (TL Karşılığı):</td>
                    <td class="text-end text-primary"><?= number_format($totalsTry['total'], 2, ',', '.') ?> ₺</td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
