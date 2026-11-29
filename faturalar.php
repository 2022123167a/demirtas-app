<?php
/**
 * faturalar.php — Fatura Listesi, E-Fatura XML İndirme ve Tahsilat Bağlantısı
 *
 * Modül 04 & 05: Kesilen tüm faturaları listeler.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Faturalar';

$statusF = trim((string) ($_GET['status'] ?? ''));
$q       = trim((string) ($_GET['q'] ?? ''));

$where  = ['1=1'];
$params = [];

if (in_array($statusF, ['open', 'partial', 'paid', 'cancelled'], true)) {
    $where[]  = 'i.status = ?';
    $params[] = $statusF;
}
if ($q !== '') {
    $where[] = '(i.invoice_no LIKE ? OR a.name LIKE ? OR a.code LIKE ?)';
    $like    = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}

$sql = 'SELECT i.*, a.code AS account_code, a.name AS account_name, w.name AS warehouse_name
        FROM invoices i
        INNER JOIN accounts a ON a.id = i.account_id
        INNER JOIN warehouses w ON w.id = i.warehouse_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY i.id DESC
        LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

function invoiceStatusBadge(string $status): string
{
    return match ($status) {
        'open'      => '<span class="badge bg-danger">Açık</span>',
        'partial'   => '<span class="badge bg-warning text-dark">Kısmi Ödendi</span>',
        'paid'      => '<span class="badge bg-success">Ödendi</span>',
        'cancelled' => '<span class="badge bg-secondary">İptal</span>',
        default     => '<span class="badge bg-light text-dark">' . e($status) . '</span>',
    };
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-receipt-cutoff text-primary me-2"></i>Faturalar</h3>
        <small class="text-muted">Satış/Alış faturaları, UBL-TR 1.2 XML çıktısı ve tahsilat takibi</small>
    </div>
    <?php if (hasRole(['patron', 'muhasebe'])): ?>
    <a href="tahsilatlar.php" class="btn btn-success btn-sm">
        <i class="bi bi-cash-coin me-1"></i>Tahsilat / Çek Girişi
    </a>
    <?php endif; ?>
</div>

<form method="get" class="card card-erp card-body mb-3 py-2">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small mb-1">Arama (Fatura No / Cari)</label>
            <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Örn: FAT-2026 veya Tekin...">
        </div>
        <div class="col-md-4">
            <label class="form-label small mb-1">Durum</label>
            <select name="status" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="open" <?= $statusF === 'open' ? 'selected' : '' ?>>Açık</option>
                <option value="partial" <?= $statusF === 'partial' ? 'selected' : '' ?>>Kısmi Ödendi</option>
                <option value="paid" <?= $statusF === 'paid' ? 'selected' : '' ?>>Ödendi</option>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="bi bi-search me-1"></i>Filtrele</button>
            <a href="faturalar.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
        </div>
    </div>
</form>

<div class="card card-erp">
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Fatura No</th>
                    <th>Tarih / Vade</th>
                    <th>Cari Hesap</th>
                    <th>Depo</th>
                    <th class="text-end">KDV Toplam</th>
                    <th class="text-end">Genel Toplam</th>
                    <th class="text-end">Kalan</th>
                    <th class="text-center">Durum</th>
                    <th class="text-end">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invoices)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-5">Henüz kesilmiş fatura bulunmamaktadır.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($invoices as $inv): ?>
                        <?php $remaining = max(0.0, round((float) $inv['grand_total'] - (float) $inv['paid_amount'], 2)); ?>
                        <tr>
                            <td class="font-monospace small fw-semibold"><?= e($inv['invoice_no']) ?></td>
                            <td class="small">
                                <div><?= e($inv['invoice_date']) ?></div>
                                <div class="text-muted" style="font-size: 0.74rem;">Vade: <?= e($inv['due_date']) ?></div>
                            </td>
                            <td class="small fw-semibold">
                                <a href="cari_detay.php?id=<?= (int) $inv['account_id'] ?>" class="text-dark text-decoration-none">
                                    <?= e($inv['account_name']) ?>
                                </a>
                            </td>
                            <td class="small text-muted"><?= e($inv['warehouse_name']) ?></td>
                            <td class="text-end small"><?= number_format((float) $inv['vat_total'], 2, ',', '.') ?> <?= e($inv['currency']) ?></td>
                            <td class="text-end small fw-bold"><?= number_format((float) $inv['grand_total'], 2, ',', '.') ?> <?= e($inv['currency']) ?></td>
                            <td class="text-end small fw-bold <?= $remaining > 0 ? 'text-danger' : 'text-success' ?>">
                                <?= number_format($remaining, 2, ',', '.') ?> <?= e($inv['currency']) ?>
                            </td>
                            <td class="text-center"><?= invoiceStatusBadge($inv['status']) ?></td>
                            <td class="text-end text-nowrap">
                                <a href="efatura_xml.php?id=<?= (int) $inv['id'] ?>" class="btn btn-outline-dark btn-sm" title="UBL-TR 1.2 XML İndir">
                                    <i class="bi bi-filetype-xml me-1"></i>XML
                                </a>
                                <?php if ($remaining > 0 && hasRole(['patron', 'muhasebe'])): ?>
                                    <a href="tahsilatlar.php?account_id=<?= (int) $inv['account_id'] ?>&invoice_id=<?= (int) $inv['id'] ?>"
                                       class="btn btn-success btn-sm" title="Tahsilat Gir">
                                        <i class="bi bi-cash"></i>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
