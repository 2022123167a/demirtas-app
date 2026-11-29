<?php
/**
 * fatura_olustur.php — İrsaliyeden veya Siparişten Fatura Oluşturma
 *
 * Modül 04: KDV (%20, %10, %18, %1) kırılımlarını ve iskontoları hesaplar,
 * invoices + invoice_items tablolarına kaydeder ve cari hesaba borç işler.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron', 'muhasebe']);

/** @var PDO $pdo */
$pageTitle = 'Fatura Oluştur';
$user      = currentUser();

$shipmentId = filter_input(INPUT_GET, 'shipment_id', FILTER_VALIDATE_INT);
$orderId    = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT);

$shipment = null;
$order    = null;
$items    = [];
$defaultWhId = 1;

if ($shipmentId) {
    $sStmt = $pdo->prepare(
        'SELECT s.*, o.customer_id, o.general_discount_rate, o.order_no, a.name AS customer_name, a.currency
         FROM shipments s
         INNER JOIN orders o ON o.id = s.order_id
         INNER JOIN accounts a ON a.id = o.customer_id
         WHERE s.id = ? LIMIT 1'
    );
    $sStmt->execute([$shipmentId]);
    $shipment = $sStmt->fetch(PDO::FETCH_ASSOC);

    if (!$shipment) {
        setFlash('danger', 'İrsaliye bulunamadı.');
        header('Location: siparisler.php');
        exit;
    }
    if ($shipment['status'] === 'invoiced') {
        setFlash('warning', 'Bu irsaliye zaten faturalandırılmış.');
        header('Location: faturalar.php');
        exit;
    }

    $orderId     = (int) $shipment['order_id'];
    $defaultWhId = (int) $shipment['warehouse_id'];

    $siStmt = $pdo->prepare(
        'SELECT si.product_id, si.quantity, oi.unit_price, oi.discount_rate, oi.vat_rate,
                p.sku, p.name AS product_name, p.sale_unit
         FROM shipment_items si
         INNER JOIN order_items oi ON oi.id = si.order_item_id
         INNER JOIN products p ON p.id = si.product_id
         WHERE si.shipment_id = ?'
    );
    $siStmt->execute([$shipmentId]);
    $items = $siStmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($orderId) {
    $oStmt = $pdo->prepare(
        'SELECT o.*, a.name AS customer_name, a.currency
         FROM orders o
         INNER JOIN accounts a ON a.id = o.customer_id
         WHERE o.id = ? LIMIT 1'
    );
    $oStmt->execute([$orderId]);
    $order = $oStmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        setFlash('danger', 'Sipariş bulunamadı.');
        header('Location: siparisler.php');
        exit;
    }

    $oiStmt = $pdo->prepare(
        'SELECT oi.product_id, oi.quantity, oi.unit_price, oi.discount_rate, oi.vat_rate,
                p.sku, p.name AS product_name, p.sale_unit
         FROM order_items oi
         INNER JOIN products p ON p.id = oi.product_id
         WHERE oi.order_id = ?'
    );
    $oiStmt->execute([$orderId]);
    $items = $oiStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    setFlash('danger', 'Fatura oluşturmak için bir sipariş veya irsaliye seçin.');
    header('Location: siparisler.php');
    exit;
}

$accountId    = (int) ($shipment['customer_id'] ?? $order['customer_id']);
$customerName = (string) ($shipment['customer_name'] ?? $order['customer_name']);
$currency     = (string) ($shipment['currency'] ?? $order['currency']);
$genDiscRate  = (float) ($shipment['general_discount_rate'] ?? $order['general_discount_rate'] ?? 0);

$calc    = calculateDocumentTotals($items, $genDiscRate);
$eurInfo = getLatestEurRate($pdo);
$exRate  = ($currency === 'EUR') ? (float) $eurInfo['selling_rate'] : 1.0000;

$warehouses = $pdo->query('SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY id ASC')
                  ->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $invoiceDate = trim((string) ($_POST['invoice_date'] ?? date('Y-m-d')));
    $dueDate     = trim((string) ($_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days'))));
    $warehouseId = (int) ($_POST['warehouse_id'] ?? $defaultWhId);
    $invoiceNo   = generateDocumentNo($pdo, 'invoices', 'invoice_no', 'FAT');

    try {
        $pdo->beginTransaction();

        $invStmt = $pdo->prepare(
            "INSERT INTO invoices
             (invoice_no, invoice_type, order_id, shipment_id, warehouse_id, account_id,
              invoice_date, due_date, currency, exchange_rate,
              subtotal, line_discount_total, general_discount_rate, general_discount_amount,
              vat_1_amount, vat_10_amount, vat_18_amount, vat_20_amount,
              vat_total, grand_total, paid_amount, status, created_by)
             VALUES (?, 'sales', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'open', ?)"
        );
        $invStmt->execute([
            $invoiceNo,
            $orderId,
            $shipmentId ?: null,
            $warehouseId,
            $accountId,
            $invoiceDate,
            $dueDate,
            $currency,
            $exRate,
            $calc['subtotal'],
            $calc['line_discount_total'],
            $calc['general_discount_rate'],
            $calc['general_discount_amount'],
            $calc['vat_1_amount'],
            $calc['vat_10_amount'],
            $calc['vat_18_amount'],
            $calc['vat_20_amount'],
            $calc['vat_total'],
            $calc['grand_total'],
            (int) $user['id'],
        ]);
        $invoiceId = (int) $pdo->lastInsertId();

        $iiStmt = $pdo->prepare(
            'INSERT INTO invoice_items
             (invoice_id, product_id, quantity, unit_price, discount_rate, discount_amount,
              net_amount, vat_rate, vat_amount, line_total)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($calc['lines'] as $line) {
            $iiStmt->execute([
                $invoiceId,
                (int) $line['product_id'],
                $line['quantity'],
                $line['unit_price'],
                $line['discount_rate'],
                $line['discount_amount'],
                $line['net_amount'],
                $line['vat_rate'],
                $line['vat_amount'],
                $line['line_total'],
            ]);
        }

        // Müşterinin cari hesabına borç işle (account_transactions)
        $tryDebit = round($calc['grand_total'] * $exRate, 2);
        $pdo->prepare(
            "INSERT INTO account_transactions
             (account_id, doc_type, doc_id, doc_no, tx_date, due_date,
              debit, credit, currency, exchange_rate, try_debit, try_credit, description, created_by)
             VALUES (?, 'invoice', ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, ?, ?)"
        )->execute([
            $accountId,
            $invoiceId,
            $invoiceNo,
            $invoiceDate,
            $dueDate,
            $calc['grand_total'],
            $currency,
            $exRate,
            $tryDebit,
            "Satış faturası ({$invoiceNo})",
            (int) $user['id'],
        ]);

        if ($shipmentId) {
            $pdo->prepare("UPDATE shipments SET status = 'invoiced' WHERE id = ?")->execute([$shipmentId]);
        }

        logAudit($pdo, 'create', 'invoices', $invoiceId, null, [
            'invoice_no'  => $invoiceNo,
            'account_id'  => $accountId,
            'grand_total' => $calc['grand_total'],
            'currency'    => $currency,
        ]);

        $pdo->commit();
        setFlash('success', "{$invoiceNo} numaralı satış faturası kesildi ve cari hesaba borç işlendi.");
        header('Location: faturalar.php');
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlash('danger', 'Fatura kesilirken hata oluştu: ' . $e->getMessage());
    }
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-receipt text-primary me-2"></i>Fatura Oluştur</h3>
        <small class="text-muted">Müşteri: <strong><?= e($customerName) ?></strong> (<?= e($currency) ?>)</small>
    </div>
    <a href="faturalar.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Faturalara Dön</a>
</div>

<form method="post">
    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

    <div class="card card-erp mb-3">
        <div class="card-body row g-3">
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Fatura Tarihi *</label>
                <input type="date" name="invoice_date" value="<?= date('Y-m-d') ?>" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Vade Tarihi *</label>
                <input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+30 days')) ?>" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Depo</label>
                <select name="warehouse_id" class="form-select form-select-sm">
                    <?php foreach ($warehouses as $wh): ?>
                        <option value="<?= (int) $wh['id'] ?>" <?= (int) $wh['id'] === $defaultWhId ? 'selected' : '' ?>>
                            <?= e($wh['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </div>

    <div class="card card-erp mb-3">
        <div class="table-responsive">
            <table class="table table-sm table-erp align-middle mb-0">
                <thead>
                    <tr>
                        <th>Stok Kodu</th>
                        <th>Ürün Adı</th>
                        <th class="text-end">Miktar</th>
                        <th class="text-end">Birim Fiyat</th>
                        <th class="text-end">İskonto</th>
                        <th class="text-end">Net Matrah</th>
                        <th class="text-center">KDV</th>
                        <th class="text-end">Satır Toplamı</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($calc['lines'] as $l): ?>
                        <tr>
                            <td class="font-monospace small"><?= e($l['sku']) ?></td>
                            <td class="small fw-semibold"><?= e($l['product_name']) ?></td>
                            <td class="text-end small"><?= number_format((float) $l['quantity'], 2, ',', '.') ?></td>
                            <td class="text-end small"><?= number_format((float) $l['unit_price'], 2, ',', '.') ?></td>
                            <td class="text-end small text-muted">%<?= number_format((float) $l['discount_rate'], 2, ',', '.') ?></td>
                            <td class="text-end small"><?= number_format((float) $l['net_amount'], 2, ',', '.') ?></td>
                            <td class="text-center small">%<?= (int) $l['vat_rate'] ?></td>
                            <td class="text-end small fw-bold"><?= number_format((float) $l['line_total'], 2, ',', '.') ?> <?= e($currency) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-white">
            <div class="row justify-content-end">
                <div class="col-md-4 small">
                    <div class="d-flex justify-content-between"><span>Ara Toplam:</span><strong><?= number_format($calc['subtotal'], 2, ',', '.') ?> <?= e($currency) ?></strong></div>
                    <div class="d-flex justify-content-between text-muted"><span>Toplam İskonto:</span><span><?= number_format($calc['line_discount_total'] + $calc['general_discount_amount'], 2, ',', '.') ?> <?= e($currency) ?></span></div>
                    <?php if ($calc['vat_1_amount'] > 0): ?><div class="d-flex justify-content-between text-muted"><span>KDV %1:</span><span><?= number_format($calc['vat_1_amount'], 2, ',', '.') ?> <?= e($currency) ?></span></div><?php endif; ?>
                    <?php if ($calc['vat_10_amount'] > 0): ?><div class="d-flex justify-content-between text-muted"><span>KDV %10:</span><span><?= number_format($calc['vat_10_amount'], 2, ',', '.') ?> <?= e($currency) ?></span></div><?php endif; ?>
                    <?php if ($calc['vat_18_amount'] > 0): ?><div class="d-flex justify-content-between text-muted"><span>KDV %18:</span><span><?= number_format($calc['vat_18_amount'], 2, ',', '.') ?> <?= e($currency) ?></span></div><?php endif; ?>
                    <?php if ($calc['vat_20_amount'] > 0): ?><div class="d-flex justify-content-between text-muted"><span>KDV %20:</span><span><?= number_format($calc['vat_20_amount'], 2, ',', '.') ?> <?= e($currency) ?></span></div><?php endif; ?>
                    <hr class="my-1">
                    <div class="d-flex justify-content-between fs-5 fw-bold text-primary">
                        <span>Genel Toplam:</span>
                        <span><?= number_format($calc['grand_total'], 2, ',', '.') ?> <?= e($currency) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-end">
        <button type="submit" class="btn btn-primary px-4 fw-semibold">
            <i class="bi bi-check2-circle me-1"></i>Faturayı Kes ve Cariye İşle
        </button>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
