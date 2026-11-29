<?php
/**
 * index.php — Ana Kontrol Paneli ve Rol Bazlı Yönlendirme
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tcmb.php';

requireLogin();

/** @var PDO $pdo */
$user      = currentUser();
$pageTitle = 'Kontrol Paneli';

// Temel özet istatistikler
$accountCount = (int) $pdo->query('SELECT COUNT(*) FROM accounts WHERE is_active = 1')->fetchColumn();
$blockedCount = (int) $pdo->query('SELECT COUNT(*) FROM accounts WHERE is_credit_blocked = 1 AND is_active = 1')->fetchColumn();
$productCount = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();

// Kritik stok altındaki ürün sayısı
$criticalCount = (int) $pdo->query(
    'SELECT COUNT(*) FROM (
        SELECT p.id, p.critical_stock, COALESCE(SUM(sm.quantity_sale_unit), 0) AS total_qty
        FROM products p
        LEFT JOIN stock_movements sm ON sm.product_id = p.id
        WHERE p.is_active = 1 AND p.critical_stock > 0
        GROUP BY p.id, p.critical_stock
        HAVING total_qty < p.critical_stock
    ) t'
)->fetchColumn();

// Güncel EUR kuru
$eurRate = getLatestEurRate($pdo);

// Son 10 denetim kaydı (yalnızca patron görebilir)
$recentAudits = [];
if (hasRole(['patron'])) {
    $recentAudits = $pdo->query(
        'SELECT a.*, u.full_name
         FROM audit_logs a
         LEFT JOIN users u ON u.id = a.user_id
         ORDER BY a.id DESC
         LIMIT 10'
    )->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0 text-dark">Kontrol Paneli</h3>
        <small class="text-muted">Hoş geldiniz, <?= e($user['full_name']) ?> (<?= e(roleLabel($user['role'])) ?>)</small>
    </div>
    <div class="badge bg-white text-dark border shadow-sm px-3 py-2 fs-6 fw-normal">
        <i class="bi bi-currency-euro text-primary me-1"></i>
        TCMB EUR Satış: <strong><?= number_format((float) $eurRate['selling_rate'], 4, ',', '.') ?> ₺</strong>
        <span class="text-muted small ms-1">(<?= e($eurRate['rate_date']) ?>)</span>
    </div>
</div>

<div class="row g-3 mb-4">
    <?php if (hasRole(['patron', 'muhasebe', 'satisci'])): ?>
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="cariler.php" class="text-decoration-none">
            <div class="card card-erp h-100 border-start border-4 border-primary">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small">Aktif Cari Hesap</div>
                        <div class="fs-2 fw-bold text-primary"><?= number_format($accountCount) ?></div>
                        <small class="text-danger"><?= number_format($blockedCount) ?> bloke hesap</small>
                    </div>
                    <i class="bi bi-people-fill fs-1 text-primary opacity-25"></i>
                </div>
            </div>
        </a>
    </div>
    <?php endif; ?>

    <div class="col-12 col-sm-6 col-xl-3">
        <a href="stoklar.php" class="text-decoration-none">
            <div class="card card-erp h-100 border-start border-4 border-success">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small">Aktif Ürün Çeşidi</div>
                        <div class="fs-2 fw-bold text-success"><?= number_format($productCount) ?></div>
                        <small class="text-muted">MERKEZ &amp; OSB Depoları</small>
                    </div>
                    <i class="bi bi-box-seam-fill fs-1 text-success opacity-25"></i>
                </div>
            </div>
        </a>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
        <a href="stoklar.php?kritik=1" class="text-decoration-none">
            <div class="card card-erp h-100 border-start border-4 border-danger">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small">Kritik Stok Uyarısı</div>
                        <div class="fs-2 fw-bold text-danger"><?= number_format($criticalCount) ?></div>
                        <small class="text-muted">Kritik seviye altındaki ürün</small>
                    </div>
                    <i class="bi bi-exclamation-triangle-fill fs-1 text-danger opacity-25"></i>
                </div>
            </div>
        </a>
    </div>

    <?php if (hasRole(['patron', 'depo'])): ?>
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="depo_transfer.php" class="text-decoration-none">
            <div class="card card-erp h-100 border-start border-4 border-warning">
                <div class="card-body d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small">Hızlı İşlem</div>
                        <div class="fs-5 fw-bold text-dark mt-1">Depo Transferi</div>
                        <small class="text-muted">MERKEZ &harr; OSB sevkiyat</small>
                    </div>
                    <i class="bi bi-arrow-left-right fs-1 text-warning opacity-50"></i>
                </div>
            </div>
        </a>
    </div>
    <?php endif; ?>
</div>

<?php if (hasRole(['patron']) && !empty($recentAudits)): ?>
<div class="card card-erp">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-bold"><i class="bi bi-journal-check me-2 text-primary"></i>Son Denetim Kayıtları (Audit Log)</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-sm mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th>Tarih</th>
                    <th>Kullanıcı</th>
                    <th>İşlem</th>
                    <th>Tablo</th>
                    <th>Kayıt ID</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentAudits as $a): ?>
                <tr>
                    <td class="small text-muted"><?= e($a['created_at']) ?></td>
                    <td class="small fw-semibold"><?= e($a['full_name'] ?? 'Sistem') ?></td>
                    <td><span class="badge bg-secondary"><?= e($a['action']) ?></span></td>
                    <td class="font-monospace small"><?= e($a['entity_type']) ?></td>
                    <td class="font-monospace small"><?= e($a['entity_id'] ?? '—') ?></td>
                    <td class="small text-muted"><?= e($a['ip_address'] ?? '—') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
