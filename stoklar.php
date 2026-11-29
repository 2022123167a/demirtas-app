<?php
/**
 * stoklar.php — Anlık Stok Durumu, Çoklu Depo (MERKEZ / OSB) ve Birim Dönüşümü
 *
 * Modül 03: stock_movements üzerinden dinamik depo bakiyeleri, kritik stok
 * uyarıları ve birim çevrim bilgileri (örn: 1 TORBA = 50 KG).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'muhasebe', 'depo', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Anlık Stok Durumu';

$q        = trim((string) ($_GET['q'] ?? ''));
$category = trim((string) ($_GET['category'] ?? ''));
$onlyCrit = isset($_GET['kritik']) && $_GET['kritik'] === '1';
$page     = max(1, (int) ($_GET['page'] ?? 1));
$perPage  = 50;
$offset   = ($page - 1) * $perPage;

// Kategorileri filtre için çek
$categories = $pdo->query("SELECT DISTINCT category FROM products WHERE is_active = 1 ORDER BY category ASC")
                  ->fetchAll(PDO::FETCH_COLUMN);

$where  = ['p.is_active = 1'];
$params = [];

if ($q !== '') {
    $where[] = '(p.sku LIKE ? OR p.name LIKE ? OR p.barcode LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
if ($category !== '') {
    $where[]  = 'p.category = ?';
    $params[] = $category;
}

$whereSql  = implode(' AND ', $where);
$havingSql = $onlyCrit ? 'HAVING p.critical_stock > 0 AND total_qty < p.critical_stock' : '';

// Toplam satır sayısı
$countSql = "SELECT COUNT(*) FROM (
                SELECT p.id, p.critical_stock, COALESCE(SUM(sm.quantity_sale_unit), 0) AS total_qty
                FROM products p
                LEFT JOIN stock_movements sm ON sm.product_id = p.id
                WHERE {$whereSql}
                GROUP BY p.id, p.critical_stock
                {$havingSql}
             ) cnt";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$sql = "SELECT
            p.*,
            COALESCE(SUM(CASE WHEN w.code = 'MERKEZ' THEN sm.quantity_sale_unit ELSE 0 END), 0) AS merkez_qty,
            COALESCE(SUM(CASE WHEN w.code = 'OSB'    THEN sm.quantity_sale_unit ELSE 0 END), 0) AS osb_qty,
            COALESCE(SUM(sm.quantity_sale_unit), 0) AS total_qty,
            COALESCE(SUM(sm.quantity_base_unit), 0) AS total_base_qty
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        LEFT JOIN warehouses w ON w.id = sm.warehouse_id
        WHERE {$whereSql}
        GROUP BY p.id
        {$havingSql}
        ORDER BY p.name ASC
        LIMIT {$perPage} OFFSET {$offset}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-box-seam-fill text-primary me-2"></i>Anlık Stok Durumu</h3>
        <small class="text-muted">Toplam <?= number_format($totalRows) ?> ürün listeleniyor (MERKEZ ve OSB depoları)</small>
    </div>
    <div class="d-flex gap-2">
        <?php if (hasRole(['patron', 'depo'])): ?>
        <a href="depo_transfer.php" class="btn btn-warning btn-sm fw-semibold">
            <i class="bi bi-arrow-left-right me-1"></i>Depo Transferi Yap
        </a>
        <?php endif; ?>
        <?php if (hasRole(['patron', 'muhasebe', 'depo'])): ?>
        <a href="stok_gecmisi.php" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-calendar-check me-1"></i>Stok Geçmişi
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Filtre Çubuğu -->
<form method="get" class="card card-erp card-body mb-3 py-2">
    <div class="row g-2 align-items-end">
        <div class="col-12 col-md-4">
            <label class="form-label small mb-1">Ürün Ara (Stok Kodu / Ad / Barkod)</label>
            <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm"
                   placeholder="Örn: CMN-0001 veya Çimento...">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1">Kategori</label>
            <select name="category" class="form-select form-select-sm">
                <option value="">Tüm Kategoriler</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= e($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-3 d-flex align-items-center pb-1">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="kritik" value="1" id="kritikCheck"
                       <?= $onlyCrit ? 'checked' : '' ?>>
                <label class="form-check-label small fw-semibold text-danger" for="kritikCheck">
                    Sadece Kritik Stok Altındakiler
                </label>
            </div>
        </div>
        <div class="col-12 col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-fill">
                <i class="bi bi-search me-1"></i>Filtrele
            </button>
            <a href="stoklar.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
        </div>
    </div>
</form>

<!-- Stok Tablosu -->
<div class="card card-erp">
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Stok Kodu</th>
                    <th>Ürün Adı</th>
                    <th>Kategori</th>
                    <th>Birim &amp; Çevrim</th>
                    <th class="text-end">Merkez Depo</th>
                    <th class="text-end">OSB Depo</th>
                    <th class="text-end">Toplam Stok</th>
                    <th class="text-end">Kritik Stok</th>
                    <th class="text-end">Satış Fiyatı (KDV Hariç)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($products)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-5">Kriterlere uygun ürün bulunamadı.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($products as $p): ?>
                        <?php
                        $merkez    = (float) $p['merkez_qty'];
                        $osb       = (float) $p['osb_qty'];
                        $total     = (float) $p['total_qty'];
                        $totalBase = (float) $p['total_base_qty'];
                        $crit      = (float) $p['critical_stock'];
                        $isCrit    = ($crit > 0 && $total < $crit);
                        $conv      = (float) $p['conversion_factor'];
                        ?>
                        <tr class="<?= $isCrit ? 'table-danger' : '' ?>">
                            <td class="font-monospace small fw-semibold"><?= e($p['sku']) ?></td>
                            <td>
                                <div class="fw-semibold small"><?= e($p['name']) ?></div>
                                <?php if (!empty($p['barcode'])): ?>
                                    <div class="text-muted" style="font-size: 0.74rem;">Barkod: <?= e($p['barcode']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?= e($p['category']) ?></td>
                            <td class="small">
                                <span class="badge bg-light text-dark border"><?= e($p['sale_unit']) ?></span>
                                <?php if ($conv != 1.0 || $p['sale_unit'] !== $p['base_unit']): ?>
                                    <div class="text-muted" style="font-size: 0.75rem;">
                                        1 <?= e($p['sale_unit']) ?> = <?= rtrim(rtrim(number_format($conv, 3, ',', '.'), '0'), ',') ?> <?= e($p['base_unit']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end small fw-semibold"><?= number_format($merkez, 2, ',', '.') ?></td>
                            <td class="text-end small fw-semibold"><?= number_format($osb, 2, ',', '.') ?></td>
                            <td class="text-end small fw-bold">
                                <?= number_format($total, 2, ',', '.') ?> <?= e($p['sale_unit']) ?>
                                <?php if ($conv != 1.0): ?>
                                    <div class="text-muted fw-normal" style="font-size: 0.74rem;">
                                        (<?= number_format($totalBase, 2, ',', '.') ?> <?= e($p['base_unit']) ?>)
                                    </div>
                                <?php endif; ?>
                                <?php if ($isCrit): ?>
                                    <div><span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Kritik Stok!</span></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end small text-muted"><?= number_format($crit, 2, ',', '.') ?></td>
                            <td class="text-end small fw-semibold">
                                <?= number_format((float) $p['sale_price'], 2, ',', '.') ?> ₺
                                <div class="text-muted fw-normal" style="font-size: 0.74rem;">+%<?= (int) $p['vat_rate'] ?> KDV</div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Sayfalama -->
<?php if ($totalPages > 1): ?>
<nav class="mt-3" aria-label="Sayfalama">
    <ul class="pagination pagination-sm justify-content-center">
        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
            <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
