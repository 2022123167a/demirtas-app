<?php
/**
 * irsaliye_olustur.php — Kısmi İrsaliye Oluşturma ve Depo Stok Çıkışı
 *
 * Modül 04: Onaylı bir siparişten kalan miktarları göstererek kısmi sevk
 * yapılmasını sağlar. Seçilen depodan stock_movements tablosuna stok çıkışı işler.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/finance.php';

requireRole(['patron', 'depo']);

/** @var PDO $pdo */
$pageTitle = 'Kısmi İrsaliye / Sevk Oluştur';
$user      = currentUser();

$orderId = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT);
if (!$orderId) {
    setFlash('danger', 'Lütfen irsaliye kesilecek siparişi seçin.');
    header('Location: siparisler.php');
    exit;
}

$ordStmt = $pdo->prepare(
    'SELECT o.*, a.name AS customer_name, a.code AS customer_code
     FROM orders o
     INNER JOIN accounts a ON a.id = o.customer_id
     WHERE o.id = ? LIMIT 1'
);
$ordStmt->execute([$orderId]);
$order = $ordStmt->fetch(PDO::FETCH_ASSOC);

if (!$order || !in_array($order['status'], ['approved', 'partially_shipped'], true)) {
    setFlash('danger', 'Yalnızca onaylı veya kısmi sevk edilmiş siparişler için irsaliye oluşturulabilir.');
    header('Location: siparisler.php');
    exit;
}

$itemsStmt = $pdo->prepare(
    'SELECT oi.*, p.sku, p.name AS product_name, p.sale_unit, p.conversion_factor, p.purchase_price
     FROM order_items oi
     INNER JOIN products p ON p.id = oi.product_id
     WHERE oi.order_id = ?
     ORDER BY oi.id ASC'
);
$itemsStmt->execute([$orderId]);
$orderItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$warehouses = $pdo->query('SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY id ASC')
                  ->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $warehouseId = (int) ($_POST['warehouse_id'] ?? 0);
    $notes       = trim((string) ($_POST['notes'] ?? ''));
    $shipQtys    = $_POST['ship_qty'] ?? [];

    if ($warehouseId < 1) {
        setFlash('danger', 'Lütfen sevkiyat deposunu seçin.');
        header('Location: irsaliye_olustur.php?order_id=' . $orderId);
        exit;
    }

    $toShip = [];
    foreach ($orderItems as $oi) {
        $oiId      = (int) $oi['id'];
        $remaining = round((float) $oi['quantity'] - (float) $oi['shipped_quantity'], 3);
        $reqQty    = round((float) str_replace(',', '.', (string) ($shipQtys[$oiId] ?? '0')), 3);
        if ($reqQty > 0) {
            if ($reqQty > $remaining) {
                setFlash('danger', $oi['product_name'] . ' için kalan miktardan (' . $remaining . ') fazla sevk edilemez.');
                header('Location: irsaliye_olustur.php?order_id=' . $orderId);
                exit;
            }
            $toShip[] = ['order_item' => $oi, 'qty' => $reqQty];
        }
    }

    if (empty($toShip)) {
        setFlash('danger', 'Sevk edilecek en az bir ürün miktarı girmelisiniz.');
        header('Location: irsaliye_olustur.php?order_id=' . $orderId);
        exit;
    }

    // Seçilen depoda yeterli stok var mı kontrol et
    $stockCheckStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(quantity_sale_unit), 0) FROM stock_movements WHERE product_id = ? AND warehouse_id = ?'
    );
    foreach ($toShip as $entry) {
        $oi = $entry['order_item'];
        $stockCheckStmt->execute([(int) $oi['product_id'], $warehouseId]);
        $avail = (float) $stockCheckStmt->fetchColumn();
        if ($entry['qty'] > $avail) {
            setFlash('danger', sprintf(
                '%s için seçilen depoda yeterli stok yok (Mevcut: %.2f, İstenen: %.2f).',
                $oi['product_name'],
                $avail,
                $entry['qty']
            ));
            header('Location: irsaliye_olustur.php?order_id=' . $orderId);
            exit;
        }
    }

    $shipmentNo = generateDocumentNo($pdo, 'shipments', 'shipment_no', 'IRS');

    try {
        $pdo->beginTransaction();

        $shipStmt = $pdo->prepare(
            "INSERT INTO shipments (shipment_no, order_id, warehouse_id, shipment_date, status, notes, created_by)
             VALUES (?, ?, ?, NOW(), 'shipped', ?, ?)"
        );
        $shipStmt->execute([
            $shipmentNo,
            $orderId,
            $warehouseId,
            $notes !== '' ? $notes : null,
            (int) $user['id'],
        ]);
        $shipmentId = (int) $pdo->lastInsertId();

        $siStmt = $pdo->prepare(
            'INSERT INTO shipment_items (shipment_id, order_item_id, product_id, quantity) VALUES (?, ?, ?, ?)'
        );
        $updOiStmt = $pdo->prepare(
            'UPDATE order_items SET shipped_quantity = shipped_quantity + ? WHERE id = ?'
        );
        $movStmt = $pdo->prepare(
            "INSERT INTO stock_movements
             (product_id, warehouse_id, movement_type, quantity_sale_unit, quantity_base_unit,
              unit_cost, ref_type, ref_id, movement_date, note, created_by)
             VALUES (?, ?, 'sale', ?, ?, ?, 'shipment', ?, NOW(), ?, ?)"
        );

        foreach ($toShip as $entry) {
            $oi     = $entry['order_item'];
            $qty    = $entry['qty'];
            $factor = (float) $oi['conversion_factor'];
            $baseQ  = round($qty * $factor, 3);
            $cost   = (float) $oi['purchase_price'] > 0 ? (float) $oi['purchase_price'] : null;

            $siStmt->execute([$shipmentId, (int) $oi['id'], (int) $oi['product_id'], $qty]);
            $updOiStmt->execute([$qty, (int) $oi['id']]);
            $movStmt->execute([
                (int) $oi['product_id'],
                $warehouseId,
                -$qty,
                -$baseQ,
                $cost,
                $shipmentId,
                "İrsaliye sevkiyatı ({$shipmentNo})",
                (int) $user['id'],
            ]);
        }

        // Siparişin tüm kalemleri sevk edildi mi?
        $remStmt = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = ? AND (quantity - shipped_quantity) > 0.0001');
        $remStmt->execute([$orderId]);
        $hasRemaining = (int) $remStmt->fetchColumn() > 0;
        $newOrderStatus = $hasRemaining ? 'partially_shipped' : 'completed';

        $pdo->prepare('UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$newOrderStatus, $orderId]);

        logAudit($pdo, 'create', 'shipments', $shipmentId, null, [
            'shipment_no'  => $shipmentNo,
            'order_id'     => $orderId,
            'warehouse_id' => $warehouseId,
            'order_status' => $newOrderStatus,
        ]);

        $pdo->commit();
        setFlash('success', "{$shipmentNo} numaralı irsaliye oluşturuldu ve stok düşümü yapıldı.");
        header('Location: fatura_olustur.php?shipment_id=' . $shipmentId);
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlash('danger', 'İrsaliye kaydedilirken hata oluştu: ' . $e->getMessage());
        header('Location: irsaliye_olustur.php?order_id=' . $orderId);
        exit;
    }
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-truck text-warning me-2"></i>Kısmi İrsaliye Oluştur</h3>
        <small class="text-muted">Sipariş: <strong><?= e($order['order_no']) ?></strong> — <?= e($order['customer_name']) ?></small>
    </div>
    <a href="siparisler.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Siparişlere Dön</a>
</div>

<form method="post" action="irsaliye_olustur.php?order_id=<?= $orderId ?>">
    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

    <div class="card card-erp mb-3">
        <div class="card-body row g-3">
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Çıkış Yapılacak Depo *</label>
                <select name="warehouse_id" class="form-select form-select-sm" required>
                    <?php foreach ($warehouses as $wh): ?>
                        <option value="<?= (int) $wh['id'] ?>"><?= e($wh['name']) ?> (<?= e($wh['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-8">
                <label class="form-label small fw-semibold">İrsaliye / Sevkiyat Notu</label>
                <input type="text" name="notes" class="form-control form-control-sm" placeholder="Plaka, şoför veya teslimat açıklaması...">
            </div>
        </div>
    </div>

    <div class="card card-erp mb-3">
        <div class="card-header bg-white py-2">
            <h6 class="mb-0 fw-bold">Sipariş Kalemleri ve Kalan Sevk Miktarları</h6>
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-erp table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Stok Kodu</th>
                        <th>Ürün Adı</th>
                        <th>Birim</th>
                        <th class="text-end">Sipariş Miktarı</th>
                        <th class="text-end">Önceki Sevk</th>
                        <th class="text-end">Kalan Miktar</th>
                        <th style="width: 160px;">Bugün Sevk Edilecek</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orderItems as $oi): ?>
                        <?php $remaining = max(0.0, round((float) $oi['quantity'] - (float) $oi['shipped_quantity'], 3)); ?>
                        <tr>
                            <td class="font-monospace small"><?= e($oi['sku']) ?></td>
                            <td class="small fw-semibold"><?= e($oi['product_name']) ?></td>
                            <td class="small"><?= e($oi['unit_used']) ?></td>
                            <td class="text-end small"><?= number_format((float) $oi['quantity'], 2, ',', '.') ?></td>
                            <td class="text-end small text-muted"><?= number_format((float) $oi['shipped_quantity'], 2, ',', '.') ?></td>
                            <td class="text-end small fw-bold text-primary"><?= number_format($remaining, 2, ',', '.') ?></td>
                            <td>
                                <?php if ($remaining > 0): ?>
                                    <input type="number" step="0.001" min="0" max="<?= $remaining ?>"
                                           name="ship_qty[<?= (int) $oi['id'] ?>]"
                                           value="<?= $remaining ?>"
                                           class="form-control form-control-sm text-end">
                                <?php else: ?>
                                    <span class="badge bg-success w-100">Tamamlandı</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="text-end">
        <button type="submit" class="btn btn-warning fw-semibold px-4">
            <i class="bi bi-check2-circle me-1"></i>İrsaliyeyi Kes ve Stoktan Düş
        </button>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
