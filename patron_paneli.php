<?php
/**
 * patron_paneli.php — Patron Yönetici Özeti ve 30 Günlük Nakit Akışı Tahmini
 *
 * Modül 07: Yalnızca 'patron' rolüne açıktır.
 * Bugünkü satış/tahsilat, vadesi geçmiş alacaklar, ürün bazında kârlılık
 * analizi ve önümüzdeki 30 günün nakit akışı tahmini (Chart.js + tablo).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron']);

/** @var PDO $pdo */
$pageTitle = 'Patron Paneli';
$eurInfo   = getLatestEurRate($pdo);
$eurRate   = (float) $eurInfo['selling_rate'];

// 1. Bugünkü toplam satış ve tahsilat
$todaySales = (float) $pdo->query(
    "SELECT COALESCE(SUM(grand_total * exchange_rate), 0)
     FROM invoices
     WHERE invoice_type = 'sales' AND invoice_date = CURDATE() AND status != 'cancelled'"
)->fetchColumn();

$todayCollections = (float) $pdo->query(
    "SELECT COALESCE(SUM(amount * exchange_rate), 0)
     FROM payments
     WHERE direction = 'in' AND payment_date = CURDATE()"
)->fetchColumn();

// 2. Vadesi geçmiş alacaklar toplamı
$overdueReceivables = (float) $pdo->query(
    "SELECT COALESCE(SUM((grand_total - paid_amount) * exchange_rate), 0)
     FROM invoices
     WHERE invoice_type = 'sales' AND status IN ('open', 'partial') AND due_date < CURDATE()"
)->fetchColumn();

// 3. Onay bekleyen sipariş sayısı
$pendingApprovalCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM orders WHERE status = 'pending_approval'"
)->fetchColumn();

// 4. Ürün bazında kârlılık analizi (en kârlı ilk 15 ürün)
$profitability = $pdo->query(
    "SELECT
         p.sku,
         p.name,
         p.sale_unit,
         p.purchase_price,
         p.sale_price,
         (p.sale_price - p.purchase_price) AS unit_profit,
         COALESCE(SUM(ii.quantity), 0) AS sold_qty,
         COALESCE(SUM((ii.unit_price * (1 - ii.discount_rate / 100) - p.purchase_price) * ii.quantity), 0) AS realized_profit
     FROM products p
     LEFT JOIN invoice_items ii ON ii.product_id = p.id
     LEFT JOIN invoices i ON i.id = ii.invoice_id AND i.invoice_type = 'sales' AND i.status != 'cancelled'
     WHERE p.is_active = 1 AND p.sale_price > 0
     GROUP BY p.id
     ORDER BY realized_profit DESC, unit_profit DESC
     LIMIT 15"
)->fetchAll(PDO::FETCH_ASSOC);

// 5. Önümüzdeki 30 günün nakit akışı tahmini (günlük bazda)
$cashFlowDays = [];
for ($d = 0; $d < 30; $d++) {
    $dateKey = date('Y-m-d', strtotime("+{$d} days"));
    $cashFlowDays[$dateKey] = [
        'date'       => $dateKey,
        'in_checks'  => 0.0,
        'in_inv'     => 0.0,
        'out_inv'    => 0.0,
        'net'        => 0.0,
    ];
}

$endDate30 = date('Y-m-d', strtotime('+29 days'));

// Portföydeki çeklerden beklenen girişler
$chkStmt = $pdo->prepare(
    "SELECT due_date, SUM(CASE WHEN currency = 'EUR' THEN amount * ? ELSE amount END) AS amt
     FROM checks
     WHERE status = 'portfolio' AND due_date BETWEEN CURDATE() AND ?
     GROUP BY due_date"
);
$chkStmt->execute([$eurRate, $endDate30]);
foreach ($chkStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (isset($cashFlowDays[$row['due_date']])) {
        $cashFlowDays[$row['due_date']]['in_checks'] += round((float) $row['amt'], 2);
    }
}

// Açık satış faturalarından beklenen girişler
$inInvStmt = $pdo->prepare(
    "SELECT due_date, SUM((grand_total - paid_amount) * exchange_rate) AS amt
     FROM invoices
     WHERE invoice_type = 'sales' AND status IN ('open', 'partial') AND due_date BETWEEN CURDATE() AND ?
     GROUP BY due_date"
);
$inInvStmt->execute([$endDate30]);
foreach ($inInvStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (isset($cashFlowDays[$row['due_date']])) {
        $cashFlowDays[$row['due_date']]['in_inv'] += round((float) $row['amt'], 2);
    }
}

// Açık alış/tedarikçi faturalarından beklenen çıkışlar
$outInvStmt = $pdo->prepare(
    "SELECT due_date, SUM((grand_total - paid_amount) * exchange_rate) AS amt
     FROM invoices
     WHERE invoice_type = 'purchase' AND status IN ('open', 'partial') AND due_date BETWEEN CURDATE() AND ?
     GROUP BY due_date"
);
$outInvStmt->execute([$endDate30]);
foreach ($outInvStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (isset($cashFlowDays[$row['due_date']])) {
        $cashFlowDays[$row['due_date']]['out_inv'] += round((float) $row['amt'], 2);
    }
}

$totalIn30  = 0.0;
$totalOut30 = 0.0;
foreach ($cashFlowDays as &$cf) {
    $inSum  = $cf['in_checks'] + $cf['in_inv'];
    $cf['net'] = round($inSum - $cf['out_inv'], 2);
    $totalIn30  += $inSum;
    $totalOut30 += $cf['out_inv'];
}
unset($cf);

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-graph-up-arrow text-primary me-2"></i>Patron Paneli — Yönetici Özeti</h3>
        <small class="text-muted">Günlük finansal durum, kârlılık analizi ve 30 günlük nakit akışı tahmini</small>
    </div>
    <a href="ai_asistan.php" class="btn btn-dark btn-sm">
        <i class="bi bi-stars text-warning me-1"></i>Yapay Zekâ Asistanına Sor
    </a>
</div>

<!-- Üst Özet Kartları -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card card-erp border-start border-4 border-primary h-100">
            <div class="card-body">
                <div class="small text-muted">Bugünkü Satışlar</div>
                <div class="fs-3 fw-bold text-primary"><?= number_format($todaySales, 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card card-erp border-start border-4 border-success h-100">
            <div class="card-body">
                <div class="small text-muted">Bugünkü Tahsilatlar</div>
                <div class="fs-3 fw-bold text-success"><?= number_format($todayCollections, 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card card-erp border-start border-4 border-danger h-100">
            <div class="card-body">
                <div class="small text-muted">Vadesi Geçmiş Alacak</div>
                <div class="fs-3 fw-bold text-danger"><?= number_format($overdueReceivables, 2, ',', '.') ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <a href="siparisler.php?status=pending_approval" class="text-decoration-none">
            <div class="card card-erp border-start border-4 border-warning h-100">
                <div class="card-body">
                    <div class="small text-muted">Onay Bekleyen Sipariş</div>
                    <div class="fs-3 fw-bold text-warning"><?= number_format($pendingApprovalCount) ?></div>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- 30 Günlük Nakit Akışı Tahmini (Grafik + Özet) -->
<div class="card card-erp mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0 fw-bold"><i class="bi bi-cash-stack text-success me-2"></i>Önümüzdeki 30 Günün Nakit Akışı Tahmini (TL)</h6>
        <div class="small">
            <span class="badge bg-success me-2">Beklenen Giriş: <?= number_format($totalIn30, 2, ',', '.') ?> ₺</span>
            <span class="badge bg-danger">Beklenen Çıkış: <?= number_format($totalOut30, 2, ',', '.') ?> ₺</span>
        </div>
    </div>
    <div class="card-body">
        <canvas id="cashFlowChart" height="90"></canvas>
    </div>
    <div class="table-responsive" style="max-height: 280px;">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-light sticky-top">
                <tr>
                    <th>Tarih</th>
                    <th class="text-end">Çek Girişi</th>
                    <th class="text-end">Fatura Tahsilat Beklentisi</th>
                    <th class="text-end">Tedarikçi Ödeme Çıkışı</th>
                    <th class="text-end">Günlük Net Nakit</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($cashFlowDays as $cf): ?>
                    <?php if ($cf['in_checks'] == 0 && $cf['in_inv'] == 0 && $cf['out_inv'] == 0) continue; ?>
                    <tr>
                        <td class="small fw-semibold"><?= date('d.m.Y', strtotime($cf['date'])) ?></td>
                        <td class="text-end small text-success"><?= number_format($cf['in_checks'], 2, ',', '.') ?> ₺</td>
                        <td class="text-end small text-primary"><?= number_format($cf['in_inv'], 2, ',', '.') ?> ₺</td>
                        <td class="text-end small text-danger"><?= number_format($cf['out_inv'], 2, ',', '.') ?> ₺</td>
                        <td class="text-end small fw-bold <?= $cf['net'] >= 0 ? 'text-success' : 'text-danger' ?>">
                            <?= number_format($cf['net'], 2, ',', '.') ?> ₺
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Ürün Bazında Kârlılık Analizi -->
<div class="card card-erp">
    <div class="card-header bg-white py-3">
        <h6 class="mb-0 fw-bold"><i class="bi bi-bar-chart-fill text-primary me-2"></i>Ürün Bazında Kârlılık Analizi (İlk 15)</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Stok Kodu</th>
                    <th>Ürün Adı</th>
                    <th class="text-end">Alış Fiyatı</th>
                    <th class="text-end">Satış Fiyatı</th>
                    <th class="text-end">Birim Kâr</th>
                    <th class="text-end">Satılan Miktar</th>
                    <th class="text-end">Toplam Kâr</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($profitability as $pr): ?>
                    <?php $uProfit = (float) $pr['unit_profit']; ?>
                    <tr>
                        <td class="font-monospace small"><?= e($pr['sku']) ?></td>
                        <td class="small fw-semibold"><?= e($pr['name']) ?></td>
                        <td class="text-end small text-muted"><?= number_format((float) $pr['purchase_price'], 2, ',', '.') ?> ₺</td>
                        <td class="text-end small"><?= number_format((float) $pr['sale_price'], 2, ',', '.') ?> ₺</td>
                        <td class="text-end small fw-semibold <?= $uProfit >= 0 ? 'text-success' : 'text-danger' ?>">
                            <?= number_format($uProfit, 2, ',', '.') ?> ₺
                        </td>
                        <td class="text-end small"><?= number_format((float) $pr['sold_qty'], 2, ',', '.') ?> <?= e($pr['sale_unit']) ?></td>
                        <td class="text-end small fw-bold text-primary"><?= number_format((float) $pr['realized_profit'], 2, ',', '.') ?> ₺</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
const cfData = <?= json_encode(array_values($cashFlowDays)) ?>;
new Chart(document.getElementById('cashFlowChart'), {
    type: 'bar',
    data: {
        labels: cfData.map(d => d.date.slice(5).split('-').reverse().join('.')),
        datasets: [
            {
                label: 'Beklenen Giriş (Çek + Fatura)',
                data: cfData.map(d => +(d.in_checks + d.in_inv).toFixed(2)),
                backgroundColor: 'rgba(25, 135, 84, 0.75)'
            },
            {
                label: 'Beklenen Çıkış (Tedarikçi)',
                data: cfData.map(d => +d.out_inv.toFixed(2)),
                backgroundColor: 'rgba(220, 53, 69, 0.75)'
            }
        ]
    },
    options: {
        responsive: true,
        scales: { y: { beginAtZero: true } }
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
