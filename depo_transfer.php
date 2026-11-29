<?php
/**
 * depo_transfer.php — Depolar Arası Stok Transferi (MERKEZ ↔ OSB)
 *
 * Modül 03: İki depo arasında çıkış (transfer_out) ve giriş (transfer_in)
 * hareketlerini transaction içinde işler ve logAudit ile kaydeder.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'depo']);

/** @var PDO $pdo */
$pageTitle = 'Depolar Arası Stok Transferi';
$user      = currentUser();

$warehouses = $pdo->query('SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY id ASC')
                  ->fetchAll(PDO::FETCH_ASSOC);

$products = $pdo->query(
    'SELECT p.id, p.sku, p.name, p.sale_unit, p.base_unit, p.conversion_factor,
            COALESCE(SUM(CASE WHEN w.code = "MERKEZ" THEN sm.quantity_sale_unit ELSE 0 END), 0) AS merkez_qty,
            COALESCE(SUM(CASE WHEN w.code = "OSB"    THEN sm.quantity_sale_unit ELSE 0 END), 0) AS osb_qty
     FROM products p
     LEFT JOIN stock_movements sm ON sm.product_id = p.id
     LEFT JOIN warehouses w ON w.id = sm.warehouse_id
     WHERE p.is_active = 1
     GROUP BY p.id
     ORDER BY p.name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $productId   = (int) ($_POST['product_id'] ?? 0);
    $sourceWhId  = (int) ($_POST['source_warehouse_id'] ?? 0);
    $targetWhId  = (int) ($_POST['target_warehouse_id'] ?? 0);
    $qtyRaw      = str_replace(',', '.', trim((string) ($_POST['quantity'] ?? '0')));
    $qty         = is_numeric($qtyRaw) ? round((float) $qtyRaw, 3) : 0.0;
    $note        = trim((string) ($_POST['note'] ?? ''));

    if ($productId < 1 || $sourceWhId < 1 || $targetWhId < 1) {
        setFlash('danger', 'Lütfen ürün, kaynak depo ve hedef depo seçimlerini eksiksiz yapın.');
        header('Location: depo_transfer.php');
        exit;
    }

    if ($sourceWhId === $targetWhId) {
        setFlash('danger', 'Kaynak depo ile hedef depo aynı olamaz.');
        header('Location: depo_transfer.php');
        exit;
    }

    if ($qty <= 0) {
        setFlash('danger', 'Transfer miktarı sıfırdan büyük olmalıdır.');
        header('Location: depo_transfer.php');
        exit;
    }

    $prodStmt = $pdo->prepare('SELECT id, sku, name, sale_unit, base_unit, conversion_factor, purchase_price FROM products WHERE id = ? AND is_active = 1');
    $prodStmt->execute([$productId]);
    $product = $prodStmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        setFlash('danger', 'Seçilen ürün bulunamadı.');
        header('Location: depo_transfer.php');
        exit;
    }

    // Kaynak depodaki mevcut stoku kontrol et
    $stockStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(quantity_sale_unit), 0)
         FROM stock_movements
         WHERE product_id = ? AND warehouse_id = ?'
    );
    $stockStmt->execute([$productId, $sourceWhId]);
    $availableQty = (float) $stockStmt->fetchColumn();

    if ($qty > $availableQty) {
        setFlash('danger', sprintf(
            'Yetersiz stok! Kaynak depoda yalnızca %.3f %s mevcut.',
            $availableQty,
            $product['sale_unit']
        ));
        header('Location: depo_transfer.php');
        exit;
    }

    $convFactor = (float) $product['conversion_factor'];
    $baseQty    = round($qty * $convFactor, 3);
    $unitCost   = (float) $product['purchase_price'] > 0 ? (float) $product['purchase_price'] : null;
    $transferNote = $note !== '' ? $note : 'Depolar arası stok transferi';

    try {
        $pdo->beginTransaction();

        // 1. Kaynak depodan çıkış (transfer_out)
        $outStmt = $pdo->prepare(
            "INSERT INTO stock_movements
             (product_id, warehouse_id, movement_type, quantity_sale_unit, quantity_base_unit,
              unit_cost, ref_type, movement_date, note, created_by)
             VALUES (?, ?, 'transfer_out', ?, ?, ?, 'transfer', NOW(), ?, ?)"
        );
        $outStmt->execute([
            $productId,
            $sourceWhId,
            -$qty,
            -$baseQty,
            $unitCost,
            $transferNote,
            (int) $user['id'],
        ]);
        $outId = (int) $pdo->lastInsertId();

        // 2. Hedef depoya giriş (transfer_in)
        $inStmt = $pdo->prepare(
            "INSERT INTO stock_movements
             (product_id, warehouse_id, movement_type, quantity_sale_unit, quantity_base_unit,
              unit_cost, ref_type, ref_id, movement_date, note, created_by)
             VALUES (?, ?, 'transfer_in', ?, ?, ?, 'transfer', ?, NOW(), ?, ?)"
        );
        $inStmt->execute([
            $productId,
            $targetWhId,
            $qty,
            $baseQty,
            $unitCost,
            $outId,
            $transferNote,
            (int) $user['id'],
        ]);
        $inId = (int) $pdo->lastInsertId();

        // Çıkış kaydına karşılıklı ref_id bağla
        $pdo->prepare('UPDATE stock_movements SET ref_id = ? WHERE id = ?')->execute([$inId, $outId]);

        logAudit($pdo, 'create', 'stock_movements', $outId, null, [
            'product_id'          => $productId,
            'sku'                 => $product['sku'],
            'source_warehouse_id' => $sourceWhId,
            'target_warehouse_id' => $targetWhId,
            'quantity_sale_unit'  => $qty,
            'quantity_base_unit'  => $baseQty,
            'note'                => $transferNote,
        ]);

        $pdo->commit();
        setFlash('success', sprintf(
            '%s (%s) için %.2f %s transfer işlemi başarıyla tamamlandı.',
            $product['name'],
            $product['sku'],
            $qty,
            $product['sale_unit']
        ));
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlash('danger', 'Transfer sırasında veritabanı hatası oluştu: ' . $e->getMessage());
    }

    header('Location: depo_transfer.php');
    exit;
}

// Son 20 transfer hareketi
$recentTransfers = $pdo->query(
    "SELECT sm.id, sm.movement_date, sm.movement_type, sm.quantity_sale_unit, sm.quantity_base_unit,
            sm.note, p.sku, p.name AS product_name, p.sale_unit, p.base_unit,
            w.name AS warehouse_name, u.full_name
     FROM stock_movements sm
     INNER JOIN products p ON p.id = sm.product_id
     INNER JOIN warehouses w ON w.id = sm.warehouse_id
     LEFT JOIN users u ON u.id = sm.created_by
     WHERE sm.movement_type IN ('transfer_in', 'transfer_out')
     ORDER BY sm.id DESC
     LIMIT 20"
)->fetchAll(PDO::FETCH_ASSOC);

$csrfToken = generateCsrfToken();

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-arrow-left-right text-primary me-2"></i>Depolar Arası Stok Transferi</h3>
        <small class="text-muted">MERKEZ &harr; OSB depoları arasında anlık stok sevkiyatı</small>
    </div>
    <a href="stoklar.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-box-seam me-1"></i>Anlık Stoklara Dön
    </a>
</div>

<div class="row g-4">
    <!-- Transfer Formu -->
    <div class="col-lg-5">
        <div class="card card-erp">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold"><i class="bi bi-truck me-2 text-warning"></i>Yeni Transfer Emri</h6>
            </div>
            <div class="card-body">
                <form method="post" action="depo_transfer.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Ürün Seçin *</label>
                        <select name="product_id" id="transfer_product_id" class="form-select form-select-sm" required onchange="updateStockPreview()">
                            <option value="">-- Ürün Seçiniz --</option>
                            <?php foreach ($products as $pr): ?>
                                <option value="<?= (int) $pr['id'] ?>"
                                        data-merkez="<?= (float) $pr['merkez_qty'] ?>"
                                        data-osb="<?= (float) $pr['osb_qty'] ?>"
                                        data-unit="<?= e($pr['sale_unit']) ?>">
                                    <?= e($pr['sku']) ?> — <?= e($pr['name']) ?> (M: <?= number_format((float) $pr['merkez_qty'], 1, ',', '.') ?> / OSB: <?= number_format((float) $pr['osb_qty'], 1, ',', '.') ?> <?= e($pr['sale_unit']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="stock_preview" class="form-text text-primary fw-semibold mt-1"></div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Kaynak Depo *</label>
                            <select name="source_warehouse_id" class="form-select form-select-sm" required>
                                <?php foreach ($warehouses as $wh): ?>
                                    <option value="<?= (int) $wh['id'] ?>"><?= e($wh['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Hedef Depo *</label>
                            <select name="target_warehouse_id" class="form-select form-select-sm" required>
                                <?php foreach ($warehouses as $idx => $wh): ?>
                                    <option value="<?= (int) $wh['id'] ?>" <?= $idx === 1 ? 'selected' : '' ?>><?= e($wh['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Transfer Miktarı *</label>
                        <input type="number" step="0.001" min="0.001" name="quantity" class="form-control form-control-sm" required placeholder="Örn: 10">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Açıklama / İrsaliye Notu</label>
                        <input type="text" name="note" class="form-control form-control-sm" placeholder="Örn: Şube talebi üzerine sevk">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i>Transferi Gerçekleştir
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Son Transfer Hareketleri -->
    <div class="col-lg-7">
        <div class="card card-erp">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold"><i class="bi bi-clock-history me-2 text-primary"></i>Son Depo Transfer Hareketleri</h6>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-erp table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Tarih</th>
                            <th>Ürün</th>
                            <th>Depo</th>
                            <th>İşlem</th>
                            <th class="text-end">Miktar</th>
                            <th>İşlemi Yapan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentTransfers)): ?>
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">Henüz depo transfer kaydı bulunmamaktadır.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentTransfers as $tr): ?>
                                <tr>
                                    <td class="small text-muted"><?= e($tr['movement_date']) ?></td>
                                    <td class="small">
                                        <span class="font-monospace fw-semibold"><?= e($tr['sku']) ?></span><br>
                                        <?= e($tr['product_name']) ?>
                                    </td>
                                    <td class="small"><?= e($tr['warehouse_name']) ?></td>
                                    <td>
                                        <?php if ($tr['movement_type'] === 'transfer_in'): ?>
                                            <span class="badge bg-success">Giriş (+)</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Çıkış (-)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end small fw-bold">
                                        <?= number_format((float) $tr['quantity_sale_unit'], 2, ',', '.') ?> <?= e($tr['sale_unit']) ?>
                                    </td>
                                    <td class="small text-muted"><?= e($tr['full_name'] ?: 'Sistem') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function updateStockPreview() {
    const sel = document.getElementById('transfer_product_id');
    const opt = sel.options[sel.selectedIndex];
    const box = document.getElementById('stock_preview');
    if (!opt || !opt.value) {
        box.textContent = '';
        return;
    }
    const m = parseFloat(opt.getAttribute('data-merkez') || '0').toLocaleString('tr-TR');
    const o = parseFloat(opt.getAttribute('data-osb') || '0').toLocaleString('tr-TR');
    const u = opt.getAttribute('data-unit') || '';
    box.textContent = `Mevcut Stok — Merkez: ${m} ${u} | OSB: ${o} ${u}`;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
