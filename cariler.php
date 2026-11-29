<?php
/**
 * cariler.php — Cari Hesaplar Yönetimi (Müşteri & Tedarikçi)
 *
 * Modül 02: Listeleme, filtreleme, yeni cari ekleme/düzenleme,
 * risk limiti ve bloke durumu yönetimi, dövizli carilerde TCMB TL karşılığı.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Cari Hesaplar';
$eurInfo   = getLatestEurRate($pdo);
$eurRate   = (float) $eurInfo['selling_rate'];

// ── POST İşlemleri (Ekle / Güncelle / Bloke Değiştir) ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $formAction = $_POST['form_action'] ?? '';

    if ($formAction === 'toggle_block') {
        if (!hasRole(['patron', 'muhasebe'])) {
            renderForbiddenPage('Cari bloke durumunu değiştirme yetkiniz bulunmamaktadır.');
        }
        $accId = (int) ($_POST['account_id'] ?? 0);
        $stmt  = $pdo->prepare('SELECT id, code, name, is_credit_blocked FROM accounts WHERE id = ?');
        $stmt->execute([$accId]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($old) {
            $newBlocked = ((int) $old['is_credit_blocked'] === 1) ? 0 : 1;
            $pdo->prepare('UPDATE accounts SET is_credit_blocked = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$newBlocked, $accId]);

            logAudit($pdo, 'update', 'accounts', $accId,
                ['is_credit_blocked' => (int) $old['is_credit_blocked']],
                ['is_credit_blocked' => $newBlocked]
            );
            setFlash('success', $old['name'] . ' için bloke durumu güncellendi.');
        }
        header('Location: cariler.php?' . http_build_query($_GET));
        exit;
    }

    if ($formAction === 'save_account') {
        $accId      = (int) ($_POST['account_id'] ?? 0);
        $code       = trim((string) ($_POST['code'] ?? ''));
        $name       = trim((string) ($_POST['name'] ?? ''));
        $type       = trim((string) ($_POST['type'] ?? 'customer'));
        $taxNo      = trim((string) ($_POST['tax_no'] ?? ''));
        $taxOffice  = trim((string) ($_POST['tax_office'] ?? ''));
        $phone      = trim((string) ($_POST['phone'] ?? ''));
        $email      = trim((string) ($_POST['email'] ?? ''));
        $city       = trim((string) ($_POST['city'] ?? ''));
        $district   = trim((string) ($_POST['district'] ?? ''));
        $address    = trim((string) ($_POST['address'] ?? ''));
        $currency   = trim((string) ($_POST['currency'] ?? 'TRY'));
        $riskRaw    = trim((string) ($_POST['risk_limit'] ?? ''));
        $isBlocked  = isset($_POST['is_credit_blocked']) ? 1 : 0;
        $notes      = trim((string) ($_POST['notes'] ?? ''));

        if (!in_array($type, ['customer', 'supplier', 'both'], true)) {
            $type = 'customer';
        }
        if (!in_array($currency, ['TRY', 'EUR'], true)) {
            $currency = 'TRY';
        }

        $riskLimit = null;
        if ($riskRaw !== '') {
            $norm = str_replace(['.', ','], ['', '.'], $riskRaw);
            if (is_numeric($norm) && (float) $norm >= 0) {
                $riskLimit = round((float) $norm, 2);
            }
        }

        if ($code === '' || $name === '') {
            setFlash('danger', 'Cari Kodu ve Ünvan alanları zorunludur.');
            header('Location: cariler.php');
            exit;
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setFlash('danger', 'Lütfen geçerli bir e-posta adresi girin.');
            header('Location: cariler.php');
            exit;
        }

        // Benzersiz cari kodu kontrolü
        $dupStmt = $pdo->prepare('SELECT id FROM accounts WHERE code = ? AND id != ? LIMIT 1');
        $dupStmt->execute([$code, $accId]);
        if ($dupStmt->fetchColumn()) {
            setFlash('danger', "'{$code}' cari kodu başka bir hesapta zaten kullanılıyor.");
            header('Location: cariler.php');
            exit;
        }

        if ($accId > 0) {
            $oldStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ?');
            $oldStmt->execute([$accId]);
            $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);

            if (!$oldData) {
                setFlash('danger', 'Güncellenecek cari hesap bulunamadı.');
                header('Location: cariler.php');
                exit;
            }

            // Satışçı rolü kredi limiti veya bloke durumunu değiştiremez
            if (!hasRole(['patron', 'muhasebe'])) {
                $riskLimit = $oldData['risk_limit'] !== null ? (float) $oldData['risk_limit'] : null;
                $isBlocked = (int) $oldData['is_credit_blocked'];
            }

            $upd = $pdo->prepare(
                'UPDATE accounts SET
                    code = ?, name = ?, type = ?, tax_no = ?, tax_office = ?,
                    phone = ?, email = ?, city = ?, district = ?, address = ?,
                    currency = ?, risk_limit = ?, is_credit_blocked = ?, notes = ?,
                    updated_at = NOW()
                 WHERE id = ?'
            );
            $upd->execute([
                $code, $name, $type,
                $taxNo ?: null, $taxOffice ?: null,
                $phone ?: null, $email ?: null,
                $city ?: null, $district ?: null, $address ?: null,
                $currency, $riskLimit, $isBlocked, $notes ?: null,
                $accId,
            ]);

            logAudit($pdo, 'update', 'accounts', $accId, $oldData, [
                'code' => $code, 'name' => $name, 'type' => $type,
                'currency' => $currency, 'risk_limit' => $riskLimit, 'is_credit_blocked' => $isBlocked,
            ]);
            setFlash('success', 'Cari hesap bilgileri başarıyla güncellendi.');
        } else {
            if (!hasRole(['patron', 'muhasebe'])) {
                $isBlocked = 0;
            }
            $ins = $pdo->prepare(
                'INSERT INTO accounts
                 (code, name, type, tax_no, tax_office, phone, email, city, district, address,
                  currency, risk_limit, is_credit_blocked, notes, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
            );
            $ins->execute([
                $code, $name, $type,
                $taxNo ?: null, $taxOffice ?: null,
                $phone ?: null, $email ?: null,
                $city ?: null, $district ?: null, $address ?: null,
                $currency, $riskLimit, $isBlocked, $notes ?: null,
            ]);
            $newId = (int) $pdo->lastInsertId();

            logAudit($pdo, 'create', 'accounts', $newId, null, [
                'code' => $code, 'name' => $name, 'type' => $type,
                'currency' => $currency, 'risk_limit' => $riskLimit,
            ]);
            setFlash('success', 'Yeni cari hesap başarıyla oluşturuldu.');
        }

        header('Location: cariler.php');
        exit;
    }
}

// ── Filtreler ve Sayfalama ──────────────────────────────────────────────────
$q       = trim((string) ($_GET['q'] ?? ''));
$typeF   = trim((string) ($_GET['type'] ?? ''));
$blockF  = trim((string) ($_GET['blocked'] ?? ''));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;
$offset  = ($page - 1) * $perPage;

$where  = ['a.is_active = 1'];
$params = [];

if ($q !== '') {
    $where[] = '(a.code LIKE ? OR a.name LIKE ? OR a.tax_no LIKE ? OR a.city LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
if (in_array($typeF, ['customer', 'supplier', 'both'], true)) {
    $where[]  = 'a.type = ?';
    $params[] = $typeF;
}
if ($blockF === '1' || $blockF === '0') {
    $where[]  = 'a.is_credit_blocked = ?';
    $params[] = (int) $blockF;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM accounts a WHERE {$whereSql}");
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$sql = "SELECT a.*,
               COALESCE(SUM(tx.debit - tx.credit), 0) AS balance
        FROM accounts a
        LEFT JOIN account_transactions tx ON tx.account_id = a.id
        WHERE {$whereSql}
        GROUP BY a.id
        ORDER BY a.name ASC
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$csrfToken = generateCsrfToken();

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-people-fill text-primary me-2"></i>Cari Hesaplar</h3>
        <small class="text-muted">Toplam <?= number_format($totalRows) ?> aktif cari hesap listeleniyor</small>
    </div>
    <div class="d-flex gap-2 align-items-center">
        <span class="badge bg-white text-dark border py-2 px-3 fw-normal">
            <i class="bi bi-currency-euro text-primary me-1"></i>
            TCMB EUR: <strong><?= number_format($eurRate, 4, ',', '.') ?> ₺</strong>
        </span>
        <button type="button" class="btn btn-primary btn-sm" onclick="openAccountModal()">
            <i class="bi bi-plus-circle me-1"></i>Yeni Cari Ekle
        </button>
    </div>
</div>

<!-- Filtre Çubuğu -->
<form method="get" class="card card-erp card-body mb-3 py-2">
    <div class="row g-2 align-items-end">
        <div class="col-12 col-md-4">
            <label class="form-label small mb-1">Arama (Kod / Ünvan / VKN / İl)</label>
            <input type="text" name="q" value="<?= e($q) ?>" class="form-control form-control-sm"
                   placeholder="Örn: 120.01 veya Tekin Boya...">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1">Cari Tipi</label>
            <select name="type" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="customer" <?= $typeF === 'customer' ? 'selected' : '' ?>>Müşteri</option>
                <option value="supplier" <?= $typeF === 'supplier' ? 'selected' : '' ?>>Tedarikçi</option>
                <option value="both"     <?= $typeF === 'both'     ? 'selected' : '' ?>>Müşteri &amp; Tedarikçi</option>
            </select>
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1">Bloke Durumu</label>
            <select name="blocked" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="0" <?= $blockF === '0' ? 'selected' : '' ?>>Aktif (Açık)</option>
                <option value="1" <?= $blockF === '1' ? 'selected' : '' ?>>Blokeli Hesaplar</option>
            </select>
        </div>
        <div class="col-12 col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-fill">
                <i class="bi bi-search me-1"></i>Ara
            </button>
            <a href="cariler.php" class="btn btn-outline-secondary btn-sm" title="Filtreleri Temizle">
                <i class="bi bi-x-lg"></i>
            </a>
        </div>
    </div>
</form>

<!-- Cari Tablosu -->
<div class="card card-erp">
    <div class="table-responsive">
        <table class="table table-hover table-erp align-middle mb-0">
            <thead>
                <tr>
                    <th>Cari Kodu</th>
                    <th>Ünvan</th>
                    <th>Tipi</th>
                    <th>İl / İlçe</th>
                    <th class="text-end">Bakiye</th>
                    <th class="text-end">TL Karşılığı</th>
                    <th class="text-end">Risk Limiti</th>
                    <th class="text-center">Durum</th>
                    <th class="text-end">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($accounts)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-5">
                            <i class="bi bi-inbox fs-2 d-block mb-2"></i>Kriterlere uygun cari hesap bulunamadı.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($accounts as $acc): ?>
                        <?php
                        $bal       = (float) $acc['balance'];
                        $tryBal    = convertToTry($bal, $acc['currency'], $eurRate);
                        $riskLimit = $acc['risk_limit'] !== null ? (float) $acc['risk_limit'] : null;
                        $overLimit = ($riskLimit !== null && $bal > $riskLimit);
                        $typeBadge = match ($acc['type']) {
                            'supplier' => '<span class="badge bg-info text-dark">Tedarikçi</span>',
                            'both'     => '<span class="badge bg-secondary">Her İkisi</span>',
                            default    => '<span class="badge bg-primary">Müşteri</span>',
                        };
                        ?>
                        <tr class="<?= (int) $acc['is_credit_blocked'] === 1 ? 'table-danger' : ($overLimit ? 'table-warning' : '') ?>">
                            <td class="font-monospace small fw-semibold">
                                <a href="cari_detay.php?id=<?= (int) $acc['id'] ?>" class="text-decoration-none">
                                    <?= e($acc['code']) ?>
                                </a>
                            </td>
                            <td>
                                <a href="cari_detay.php?id=<?= (int) $acc['id'] ?>" class="fw-semibold text-dark text-decoration-none">
                                    <?= e($acc['name']) ?>
                                </a>
                                <?php if (!empty($acc['tax_no'])): ?>
                                    <div class="text-muted" style="font-size: 0.76rem;">VKN/TCKN: <?= e($acc['tax_no']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= $typeBadge ?></td>
                            <td class="small text-muted"><?= e($acc['city'] ?: '—') ?><?= $acc['district'] ? ' / ' . e($acc['district']) : '' ?></td>
                            <td class="text-end fw-semibold <?= $bal > 0 ? 'text-danger' : ($bal < 0 ? 'text-success' : 'text-muted') ?>">
                                <?= number_format(abs($bal), 2, ',', '.') ?> <?= e($acc['currency']) ?>
                                <small class="text-muted"><?= $bal > 0 ? '(B)' : ($bal < 0 ? '(A)' : '') ?></small>
                            </td>
                            <td class="text-end small text-muted">
                                <?= number_format(abs($tryBal), 2, ',', '.') ?> ₺
                            </td>
                            <td class="text-end small">
                                <?php if ($riskLimit === null): ?>
                                    <span class="text-muted">Limitsiz</span>
                                <?php else: ?>
                                    <?= number_format($riskLimit, 2, ',', '.') ?> <?= e($acc['currency']) ?>
                                    <?php if ($overLimit): ?>
                                        <span class="badge bg-danger ms-1" title="Risk limiti aşıldı!">Aşım</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ((int) $acc['is_credit_blocked'] === 1): ?>
                                    <span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>Blokeli</span>
                                <?php else: ?>
                                    <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Açık</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="cari_detay.php?id=<?= (int) $acc['id'] ?>" class="btn btn-outline-primary btn-sm" title="Hesap Ekstresi">
                                    <i class="bi bi-file-text"></i>
                                </a>
                                <button type="button" class="btn btn-outline-secondary btn-sm" title="Düzenle"
                                        onclick='openAccountModal(<?= json_encode($acc, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php if (hasRole(['patron', 'muhasebe'])): ?>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="form_action" value="toggle_block">
                                    <input type="hidden" name="account_id" value="<?= (int) $acc['id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm <?= (int) $acc['is_credit_blocked'] === 1 ? 'btn-outline-success' : 'btn-outline-danger' ?>"
                                            title="<?= (int) $acc['is_credit_blocked'] === 1 ? 'Blokeyi Kaldır' : 'Hesabı Bloke Et' ?>"
                                            onclick="return confirm('Bu carinin bloke durumu değiştirilsin mi?')">
                                        <i class="bi <?= (int) $acc['is_credit_blocked'] === 1 ? 'bi-unlock' : 'bi-lock' ?>"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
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
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $p])) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>

<!-- Cari Ekle / Düzenle Modal -->
<div class="modal fade" id="accountModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="post" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="form_action" value="save_account">
            <input type="hidden" name="account_id" id="modal_account_id" value="0">

            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="accountModalTitle">Yeni Cari Hesap</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Cari Kodu *</label>
                        <input type="text" name="code" id="modal_code" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Ünvan *</label>
                        <input type="text" name="name" id="modal_name" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Tipi</label>
                        <select name="type" id="modal_type" class="form-select form-select-sm">
                            <option value="customer">Müşteri</option>
                            <option value="supplier">Tedarikçi</option>
                            <option value="both">Müşteri &amp; Tedarikçi</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">VKN / TCKN</label>
                        <input type="text" name="tax_no" id="modal_tax_no" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Vergi Dairesi</label>
                        <input type="text" name="tax_office" id="modal_tax_office" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Telefon</label>
                        <input type="text" name="phone" id="modal_phone" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">E-posta</label>
                        <input type="email" name="email" id="modal_email" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold">İl</label>
                        <input type="text" name="city" id="modal_city" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold">İlçe</label>
                        <input type="text" name="district" id="modal_district" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Para Birimi</label>
                        <select name="currency" id="modal_currency" class="form-select form-select-sm">
                            <option value="TRY">TRY (₺)</option>
                            <option value="EUR">EUR (€)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Risk / Kredi Limiti (Boş = Limitsiz)</label>
                        <input type="text" name="risk_limit" id="modal_risk_limit" class="form-control form-control-sm"
                               placeholder="Örn: 50000" <?= hasRole(['patron', 'muhasebe']) ? '' : 'readonly' ?>>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" name="is_credit_blocked" id="modal_blocked" value="1"
                                   <?= hasRole(['patron', 'muhasebe']) ? '' : 'disabled' ?>>
                            <label class="form-check-label small fw-semibold text-danger" for="modal_blocked">
                                Kredi / Satış Blokesi Uygula
                            </label>
                        </div>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Adres</label>
                        <input type="text" name="address" id="modal_address" class="form-control form-control-sm">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Notlar</label>
                        <textarea name="notes" id="modal_notes" rows="2" class="form-control form-control-sm"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">İptal</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i>Kaydet</button>
            </div>
        </form>
    </div>
</div>

<script>
function openAccountModal(acc = null) {
    document.getElementById('accountModalTitle').textContent = acc ? 'Cari Hesap Düzenle' : 'Yeni Cari Hesap';
    document.getElementById('modal_account_id').value = acc ? acc.id : 0;
    document.getElementById('modal_code').value       = acc ? (acc.code || '') : '';
    document.getElementById('modal_name').value       = acc ? (acc.name || '') : '';
    document.getElementById('modal_type').value       = acc ? (acc.type || 'customer') : 'customer';
    document.getElementById('modal_tax_no').value     = acc ? (acc.tax_no || '') : '';
    document.getElementById('modal_tax_office').value = acc ? (acc.tax_office || '') : '';
    document.getElementById('modal_phone').value      = acc ? (acc.phone || '') : '';
    document.getElementById('modal_email').value      = acc ? (acc.email || '') : '';
    document.getElementById('modal_city').value       = acc ? (acc.city || '') : '';
    document.getElementById('modal_district').value   = acc ? (acc.district || '') : '';
    document.getElementById('modal_address').value    = acc ? (acc.address || '') : '';
    document.getElementById('modal_currency').value   = acc ? (acc.currency || 'TRY') : 'TRY';
    document.getElementById('modal_risk_limit').value = (acc && acc.risk_limit !== null) ? acc.risk_limit : '';
    document.getElementById('modal_blocked').checked  = acc ? (parseInt(acc.is_credit_blocked, 10) === 1) : false;
    document.getElementById('modal_notes').value      = acc ? (acc.notes || '') : '';

    new bootstrap.Modal(document.getElementById('accountModal')).show();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
