<?php
/**
 * siparisler.php — Sipariş Listesi ve Patron Risk/Bloke Onay Ekranı
 *
 * Modül 04: Tüm siparişleri listeler, risk limiti aşımı veya bloke sebebiyle
 * 'pending_approval' durumuna düşen siparişler için Patron rolüne tek tıkla onay/red imkânı sunar.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'muhasebe', 'depo', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Siparişler';
$user      = currentUser();

// ── POST: Patron Onay / Red İşlemi ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action  = $_POST['form_action'] ?? '';
    $orderId = (int) ($_POST['order_id'] ?? 0);

    if (in_array($action, ['approve_order', 'reject_order'], true)) {
        if (!hasRole(['patron'])) {
            renderForbiddenPage('Sipariş onaylama veya reddetme yetkisi yalnızca Patron rolüne aittir.');
        }

        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order || $order['status'] !== 'pending_approval') {
            setFlash('danger', 'Onay bekleyen geçerli bir sipariş bulunamadı.');
            header('Location: siparisler.php');
            exit;
        }

        $newStatus = ($action === 'approve_order') ? 'approved' : 'rejected';
        $auditAct  = ($action === 'approve_order') ? 'approve' : 'reject';

        $pdo->prepare(
            'UPDATE orders
             SET status = ?, approved_by = ?, approved_at = NOW(), updated_at = NOW()
             WHERE id = ?'
        )->execute([$newStatus, (int) $user['id'], $orderId]);

        logAudit($pdo, $auditAct, 'orders', $orderId, ['status' => $order['status']], ['status' => $newStatus]);

        setFlash(
            $newStatus === 'approved' ? 'success' : 'warning',
            $order['order_no'] . ($newStatus === 'approved' ? ' numaralı sipariş onaylandı.' : ' numaralı sipariş reddedildi.')
        );
        header('Location: siparisler.php');
        exit;
    }
}

$statusFilter = trim((string) ($_GET['status'] ?? ''));
$q            = trim((string) ($_GET['q'] ?? ''));

$where  = ['1=1'];
$params = [];
if ($statusFilter !== '') {
    $where[]  = 'o.status = ?';
    $params[] = $statusFilter;
}
if ($q !== '') {
    $where[] = '(o.order_no LIKE ? OR a.name LIKE ? OR a.code LIKE ?)';
    $like    = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}

$sql = 'SELECT o.*, a.code AS customer_code, a.name AS customer_name, a.currency,
               u.full_name AS sales_rep_name,
               ap.full_name AS approver_name
        FROM orders o
        INNER JOIN accounts a ON a.id = o.customer_id
        LEFT JOIN users u ON u.id = o.sales_rep_id
        LEFT JOIN users ap ON ap.id = o.approved_by
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY o.id DESC
        LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

function orderStatusBadge(string $status): string
{
    return match ($status) {
        'draft'             => '<span class="badge bg-secondary">Taslak</span>',
        'pending_approval'  => '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Patron Onayı Bekliyor</span>',
        'approved'          => '<span class="badge bg-primary">Onaylı (Sevk Bekliyor)</span>',
        'partially_shipped' => '<span class="badge bg-info text-dark">Kısmi Sevk Edildi</span>',
        'completed'         => '<span class="badge bg-success">Tamamlandı</span>',
        'cancelled'         => '<span class="badge bg-dark">İptal</span>',
        'rejected'          => '<span class="badge bg-danger">Reddedildi</span>',
        default             => '<span class="badge bg-light text-dark">' . e($status) . '</span>',
    };
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-cart-check-fill text-primary me-2"></i>Siparişler</h3>
        <small class="text-muted">Sipariş takibi, Patron risk onayları ve kısmi irsaliye sevkiyatı</small>
    </div>
    <?php if (hasRole(['patron', 'muhasebe', 'satisci'])): ?>
    <a href="siparis_yeni.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-1"></i>Yeni Sipariş Oluştur
    </a>
    <?php endif; ?>
</div>

<form method="get" class="card card-erp card-body mb-3 py-2">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small mb-1">Arama (Sipariş No / Müşteri)</label>
            <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Örn: SIP-2026 veya Tekin Boya...">
        </div>
        <div class="col-md-4">
            <label class="form-label small mb-1">Sipariş Durumu</label>
            <select name="status" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="pending_approval" <?= $statusFilter === 'pending_approval' ? 'selected' : '' ?>>Patron Onayı Bekliyor</option>
                <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Onaylı (Sevk Bekliyor)</option>
                <option value="partially_shipped" <?= $statusFilter === 'partially_shipped' ? 'selected' : '' ?>>Kısmi Sevk Edildi</option>
                <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Tamamlandı</option>
                <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Reddedildi</option>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-fill"><i class="bi bi-search me-1"></i>Filtrele</button>
            <a href="siparisler.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
        </div>
    </div>
</form>

<div class="card card-erp">
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Sipariş No</th>
                    <th>Tarih</th>
                    <th>Müşteri</th>
                    <th>Satışçı</th>
                    <th class="text-end">Genel Toplam</th>
                    <th class="text-center">Durum</th>
                    <th class="text-end">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-5">Kayıtlı sipariş bulunamadı.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($orders as $o): ?>
                        <tr class="<?= $o['status'] === 'pending_approval' ? 'table-warning' : '' ?>">
                            <td class="font-monospace small fw-semibold"><?= e($o['order_no']) ?></td>
                            <td class="small text-muted"><?= e(date('d.m.Y H:i', strtotime($o['order_date']))) ?></td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($o['customer_name']) ?></div>
                                <?php if (!empty($o['approval_note'])): ?>
                                    <div class="text-danger" style="font-size: 0.74rem;"><i class="bi bi-exclamation-circle me-1"></i><?= e($o['approval_note']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?= e($o['sales_rep_name'] ?: '—') ?></td>
                            <td class="text-end small fw-bold"><?= number_format((float) $o['grand_total'], 2, ',', '.') ?> <?= e($o['currency']) ?></td>
                            <td class="text-center"><?= orderStatusBadge($o['status']) ?></td>
                            <td class="text-end text-nowrap">
                                <?php if ($o['status'] === 'pending_approval' && hasRole(['patron'])): ?>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="form_action" value="approve_order">
                                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                                        <button type="submit" class="btn btn-success btn-sm" title="Siparişi Onayla"
                                                onclick="return confirm('Bu siparişi onaylamak istediğinize emin misiniz?')">
                                            <i class="bi bi-check-lg me-1"></i>Onayla
                                        </button>
                                    </form>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="form_action" value="reject_order">
                                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" title="Reddet"
                                                onclick="return confirm('Bu siparişi reddetmek istediğinize emin misiniz?')">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if (in_array($o['status'], ['approved', 'partially_shipped'], true) && hasRole(['patron', 'depo'])): ?>
                                    <a href="irsaliye_olustur.php?order_id=<?= (int) $o['id'] ?>" class="btn btn-warning btn-sm fw-semibold">
                                        <i class="bi bi-truck me-1"></i>İrsaliye / Sevk
                                    </a>
                                <?php endif; ?>

                                <?php if (in_array($o['status'], ['approved', 'partially_shipped', 'completed'], true) && hasRole(['patron', 'muhasebe'])): ?>
                                    <a href="fatura_olustur.php?order_id=<?= (int) $o['id'] ?>" class="btn btn-outline-primary btn-sm">
                                        <i class="bi bi-receipt me-1"></i>Faturala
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
