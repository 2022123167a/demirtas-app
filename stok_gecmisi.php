<?php
/**
 * stok_gecmisi.php — Geriye Dönük Stok Durumu ve Hareket Geçmişi Raporu
 *
 * Modül 03: Seçilen bir tarihe kadar hangi depoda hangi üründen kaç adet
 * bulunduğunu geriye dönük sorgulamaya imkan verir.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'muhasebe', 'depo']);

/** @var PDO $pdo */
$pageTitle = 'Stok Hareket Geçmişi';

$asOfDate = trim((string) ($_GET['tarih'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfDate)) {
    $asOfDate = date('Y-m-d');
}
$endDatetime = $asOfDate . ' 23:59:59';

$warehouseId = (int) ($_GET['depo_id'] ?? 0);
$q           = trim((string) ($_GET['q'] ?? ''));

$warehouses = $pdo->query('SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY id ASC')
                  ->fetchAll(PDO::FETCH_ASSOC);

// 1. Seçilen tarihe kadar depo bazlı ürün stok özeti
$where  = ['p.is_active = 1'];
$params = [$endDatetime];

if ($q !== '') {
    $where[] = '(p.sku LIKE ? OR p.name LIKE ?)';
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}

$whFilterSql = '';
if ($warehouseId > 0) {
    $whFilterSql = ' AND sm.warehouse_id = ?';
    $params[]    = $warehouseId;
}

$whereSql = implode(' AND ', $where);

$summarySql = "SELECT
                   p.id, p.sku, p.name, p.category, p.sale_unit, p.base_unit, p.conversion_factor,
                   COALESCE(SUM(CASE WHEN w.code = 'MERKEZ' THEN sm.quantity_sale_unit ELSE 0 END), 0) AS merkez_qty,
                   COALESCE(SUM(CASE WHEN w.code = 'OSB'    THEN sm.quantity_sale_unit ELSE 0 END), 0) AS osb_qty,
                   COALESCE(SUM(sm.quantity_sale_unit), 0) AS total_qty,
                   COALESCE(SUM(sm.quantity_base_unit), 0) AS total_base_qty
               FROM products p
               LEFT JOIN stock_movements sm
                   ON sm.product_id = p.id
                  AND sm.movement_date <= ?
                  {$whFilterSql}
               LEFT JOIN warehouses w ON w.id = sm.warehouse_id
               WHERE {$whereSql}
               GROUP BY p.id
               HAVING total_qty != 0
               ORDER BY p.name ASC
               LIMIT 200";

$sumStmt = $pdo->prepare($summarySql);
$sumStmt->execute($params);
$stockSnapshot = $sumStmt->fetchAll(PDO::FETCH_ASSOC);

// 2. Seçilen tarihe kadarki son 100 stok hareketi
$movWhere  = ['sm.movement_date <= ?'];
$movParams = [$endDatetime];

if ($warehouseId > 0) {
    $movWhere[]  = 'sm.warehouse_id = ?';
    $movParams[] = $warehouseId;
}
if ($q !== '') {
    $movWhere[]  = '(p.sku LIKE ? OR p.name LIKE ?)';
    $movParams[] = '%' . $q . '%';
    $movParams[] = '%' . $q . '%';
}

$movSql = "SELECT sm.*, p.sku, p.name AS product_name, p.sale_unit, p.base_unit,
                  w.name AS warehouse_name, u.full_name
           FROM stock_movements sm
           INNER JOIN products p ON p.id = sm.product_id
           INNER JOIN warehouses w ON w.id = sm.warehouse_id
           LEFT JOIN users u ON u.id = sm.created_by
           WHERE " . implode(' AND ', $movWhere) . "
           ORDER BY sm.movement_date DESC, sm.id DESC
           LIMIT 100";

$movStmt = $pdo->prepare($movSql);
$movStmt->execute($movParams);
$movements = $movStmt->fetchAll(PDO::FETCH_ASSOC);

function movementTypeLabel(string $type): string
{
    return match ($type) {
        'opening'      => '<span class="badge bg-secondary">Açılış</span>',
        'purchase'     => '<span class="badge bg-primary">Alış</span>',
        'sale'         => '<span class="badge bg-info text-dark">Satış</span>',
        'transfer_in'  => '<span class="badge bg-success">Transfer Giriş</span>',
        'transfer_out' => '<span class="badge bg-warning text-dark">Transfer Çıkış</span>',
        'adjustment'   => '<span class="badge bg-dark">Sayım / Düzeltme</span>',
        'return'       => '<span class="badge bg-danger">İade</span>',
        default        => '<span class="badge bg-light text-dark">' . e($type) . '</span>',
    };
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-calendar-check text-primary me-2"></i>Stok Hareket Geçmişi &amp; Tarihli Envanter</h3>
        <small class="text-muted">Seçilen tarih sonu itibarıyla geriye dönük depo stok miktarları</small>
    </div>
    <button onclick="window.print()" class="btn btn-primary btn-sm">
        <i class="bi bi-printer me-1"></i>Yazdır / PDF
    </button>
</div>

<!-- Filtre -->
<form method="get" class="card card-erp card-body mb-4 py-2 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1 fw-semibold">Hedef Tarih (Gün Sonu)</label>
            <input type="date" name="tarih" value="<?= e($asOfDate) ?>" class="form-control form-control-sm">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1 fw-semibold">Depo</label>
            <select name="depo_id" class="form-select form-select-sm">
                <option value="0">Tüm Depolar</option>
                <?php foreach ($warehouses as $wh): ?>
                    <option value="<?= (int) $wh['id'] ?>" <?= $warehouseId === (int) $wh['id'] ? 'selected' : '' ?>>
                        <?= e($wh['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-4">
            <label class="form-label small mb-1 fw-semibold">Ürün Ara (Stok Kodu / Ad)</label>
            <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Örn: CMN-0001">
        </div>
        <div class="col-12 col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-fill">
                <i class="bi bi-search me-1"></i>Sorgula
            </button>
            <a href="stok_gecmisi.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
        </div>
    </div>
</form>

<!-- Tarih İtibarıyla Stok Özeti -->
<div class="card card-erp mb-4">
    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-bold text-primary">
            <i class="bi bi-archive me-2"></i><?= date('d.m.Y', strtotime($asOfDate)) ?> Tarihi İtibarıyla Depo Stokları
        </h6>
        <span class="badge bg-light text-dark border"><?= count($stockSnapshot) ?> ürün</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Stok Kodu</th>
                    <th>Ürün Adı</th>
                    <th>Kategori</th>
                    <th class="text-end">Merkez Depo</th>
                    <th class="text-end">OSB Depo</th>
                    <th class="text-end">Toplam (Satış Birimi)</th>
                    <th class="text-end">Toplam (Temel Birim)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($stockSnapshot)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">Seçilen tarihte stok bakiyesi bulunan ürün yok.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($stockSnapshot as $row): ?>
                        <tr>
                            <td class="font-monospace small fw-semibold"><?= e($row['sku']) ?></td>
                            <td class="small fw-semibold"><?= e($row['name']) ?></td>
                            <td class="small text-muted"><?= e($row['category']) ?></td>
                            <td class="text-end small"><?= number_format((float) $row['merkez_qty'], 2, ',', '.') ?></td>
                            <td class="text-end small"><?= number_format((float) $row['osb_qty'], 2, ',', '.') ?></td>
                            <td class="text-end small fw-bold"><?= number_format((float) $row['total_qty'], 2, ',', '.') ?> <?= e($row['sale_unit']) ?></td>
                            <td class="text-end small text-muted"><?= number_format((float) $row['total_base_qty'], 2, ',', '.') ?> <?= e($row['base_unit']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Detaylı Hareket Dökümü -->
<div class="card card-erp">
    <div class="card-header bg-white py-2">
        <h6 class="mb-0 fw-bold"><i class="bi bi-list-check me-2 text-primary"></i>Stok Hareket Kayıtları (Son 100 Hareket)</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Tarih / Saat</th>
                    <th>Depo</th>
                    <th>Stok Kodu — Ürün</th>
                    <th>Hareket Türü</th>
                    <th class="text-end">Miktar</th>
                    <th>Açıklama</th>
                    <th>Kullanıcı</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($movements)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">Seçilen kriterlere uygun stok hareketi bulunamadı.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($movements as $m): ?>
                        <?php $qSale = (float) $m['quantity_sale_unit']; ?>
                        <tr>
                            <td class="small text-muted"><?= e($m['movement_date']) ?></td>
                            <td class="small"><?= e($m['warehouse_name']) ?></td>
                            <td class="small">
                                <span class="font-monospace fw-semibold"><?= e($m['sku']) ?></span> — <?= e($m['product_name']) ?>
                            </td>
                            <td><?= movementTypeLabel($m['movement_type']) ?></td>
                            <td class="text-end small fw-bold <?= $qSale >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= ($qSale >= 0 ? '+' : '') . number_format($qSale, 2, ',', '.') ?> <?= e($m['sale_unit']) ?>
                            </td>
                            <td class="small text-muted"><?= e($m['note'] ?: '—') ?></td>
                            <td class="small text-muted"><?= e($m['full_name'] ?: 'Sistem') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
