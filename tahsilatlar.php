<?php
/**
 * tahsilatlar.php — Tahsilat, Ödeme ve Çek Takip Ekranı
 *
 * Modül 05: Nakit, Havale/EFT, Kredi Kartı ve Çek girişi.
 * Çek girişleri checks tablosuna kaydedilir; bağlı fatura varsa
 * paid_amount ve status ('open' / 'partial' / 'paid') güncellenir;
 * cari hesaba alacak işlenir.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron', 'muhasebe']);

/** @var PDO $pdo */
$pageTitle = 'Tahsilat ve Çek Takibi';
$user      = currentUser();

$preAccountId = (int) ($_GET['account_id'] ?? 0);
$preInvoiceId = (int) ($_GET['invoice_id'] ?? 0);

$accounts = $pdo->query("SELECT id, code, name, currency FROM accounts WHERE is_active = 1 ORDER BY name ASC")
                ->fetchAll(PDO::FETCH_ASSOC);

$openInvoices = $pdo->query(
    "SELECT id, invoice_no, account_id, currency, grand_total, paid_amount
     FROM invoices
     WHERE status IN ('open', 'partial')
     ORDER BY due_date ASC"
)->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $formAction = $_POST['form_action'] ?? 'add_payment';

    if ($formAction === 'collect_check') {
        $checkId = (int) ($_POST['check_id'] ?? 0);
        $chkStmt = $pdo->prepare('SELECT * FROM checks WHERE id = ? LIMIT 1');
        $chkStmt->execute([$checkId]);
        $chk = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if ($chk && $chk['status'] === 'portfolio') {
            $pdo->prepare("UPDATE checks SET status = 'collected' WHERE id = ?")->execute([$checkId]);
            logAudit($pdo, 'update', 'checks', $checkId, ['status' => 'portfolio'], ['status' => 'collected']);
            setFlash('success', $chk['check_no'] . ' numaralı çek tahsil edildi olarak işaretlendi.');
        }
        header('Location: tahsilatlar.php');
        exit;
    }

    $accountId     = (int) ($_POST['account_id'] ?? 0);
    $invoiceId     = (int) ($_POST['invoice_id'] ?? 0) ?: null;
    $paymentMethod = trim((string) ($_POST['payment_method'] ?? 'cash'));
    $amountRaw     = str_replace(',', '.', trim((string) ($_POST['amount'] ?? '0')));
    $amount        = is_numeric($amountRaw) ? round((float) $amountRaw, 2) : 0.0;
    $paymentDate   = trim((string) ($_POST['payment_date'] ?? date('Y-m-d')));
    $notes         = trim((string) ($_POST['notes'] ?? ''));

    // Çek alanları
    $checkNo    = trim((string) ($_POST['check_no'] ?? ''));
    $bankName   = trim((string) ($_POST['bank_name'] ?? ''));
    $branchName = trim((string) ($_POST['branch_name'] ?? ''));
    $dueDate    = trim((string) ($_POST['due_date'] ?? ''));

    if ($accountId < 1 || $amount <= 0) {
        setFlash('danger', 'Lütfen geçerli bir cari hesap ve sıfırdan büyük tutar girin.');
        header('Location: tahsilatlar.php');
        exit;
    }

    if (!in_array($paymentMethod, ['cash', 'bank_transfer', 'credit_card', 'check'], true)) {
        $paymentMethod = 'cash';
    }

    if ($paymentMethod === 'check' && ($checkNo === '' || $bankName === '' || $dueDate === '')) {
        setFlash('danger', 'Çek girişi için Çek No, Banka Adı ve Vade Tarihi zorunludur.');
        header('Location: tahsilatlar.php');
        exit;
    }

    $accStmt = $pdo->prepare('SELECT id, name, currency FROM accounts WHERE id = ?');
    $accStmt->execute([$accountId]);
    $account = $accStmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        setFlash('danger', 'Seçilen cari hesap bulunamadı.');
        header('Location: tahsilatlar.php');
        exit;
    }

    $currency = $account['currency'];
    $eurInfo  = getLatestEurRate($pdo);
    $exRate   = ($currency === 'EUR') ? (float) $eurInfo['selling_rate'] : 1.0000;
    $receiptNo = generateDocumentNo($pdo, 'payments', 'receipt_no', 'TAH');

    try {
        $pdo->beginTransaction();

        $payStmt = $pdo->prepare(
            "INSERT INTO payments
             (receipt_no, account_id, invoice_id, direction, payment_method, amount,
              currency, exchange_rate, payment_date, notes, created_by)
             VALUES (?, ?, ?, 'in', ?, ?, ?, ?, ?, ?, ?)"
        );
        $payStmt->execute([
            $receiptNo,
            $accountId,
            $invoiceId,
            $paymentMethod,
            $amount,
            $currency,
            $exRate,
            $paymentDate,
            $notes !== '' ? $notes : null,
            (int) $user['id'],
        ]);
        $paymentId = (int) $pdo->lastInsertId();

        // Çek ise checks tablosuna kaydet
        if ($paymentMethod === 'check') {
            $pdo->prepare(
                "INSERT INTO checks
                 (payment_id, account_id, check_no, bank_name, branch_name, due_date, amount, currency, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'portfolio')"
            )->execute([
                $paymentId,
                $accountId,
                $checkNo,
                $bankName,
                $branchName !== '' ? $branchName : null,
                $dueDate,
                $amount,
                $currency,
            ]);
        }

        // Bağlı fatura varsa paid_amount ve status güncelle
        if ($invoiceId !== null) {
            $invStmt = $pdo->prepare('SELECT id, grand_total, paid_amount FROM invoices WHERE id = ? AND account_id = ?');
            $invStmt->execute([$invoiceId, $accountId]);
            $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
            if ($inv) {
                $newPaid = round((float) $inv['paid_amount'] + $amount, 2);
                $grand   = (float) $inv['grand_total'];
                $newStat = ($newPaid >= $grand - 0.01) ? 'paid' : ($newPaid > 0 ? 'partial' : 'open');
                $pdo->prepare('UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?')
                    ->execute([min($newPaid, $grand), $newStat, $invoiceId]);
            }
        }

        // Cari hesaba alacak işle (account_transactions)
        $docType   = ($paymentMethod === 'check') ? 'check' : 'collection';
        $tryCredit = round($amount * $exRate, 2);
        $pdo->prepare(
            'INSERT INTO account_transactions
             (account_id, doc_type, doc_id, doc_no, tx_date, due_date,
              debit, credit, currency, exchange_rate, try_debit, try_credit, description, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, ?, ?, ?)'
        )->execute([
            $accountId,
            $docType,
            $paymentId,
            $receiptNo,
            $paymentDate,
            $paymentMethod === 'check' ? $dueDate : null,
            $amount,
            $currency,
            $exRate,
            $tryCredit,
            'Tahsilat (' . $receiptNo . ')',
            (int) $user['id'],
        ]);

        logAudit($pdo, 'create', 'payments', $paymentId, null, [
            'receipt_no'     => $receiptNo,
            'account_id'     => $accountId,
            'payment_method' => $paymentMethod,
            'amount'         => $amount,
            'currency'       => $currency,
        ]);

        $pdo->commit();
        setFlash('success', "{$receiptNo} numaralı tahsilat kaydı başarıyla işlendi.");
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlash('danger', 'Tahsilat kaydedilirken hata oluştu: ' . $e->getMessage());
    }

    header('Location: tahsilatlar.php');
    exit;
}

// Portföydeki çekler ve son tahsilatlar
$checks = $pdo->query(
    'SELECT c.*, a.name AS account_name
     FROM checks c
     INNER JOIN accounts a ON a.id = c.account_id
     ORDER BY c.due_date ASC, c.id DESC
     LIMIT 50'
)->fetchAll(PDO::FETCH_ASSOC);

$payments = $pdo->query(
    'SELECT p.*, a.name AS account_name, i.invoice_no
     FROM payments p
     INNER JOIN accounts a ON a.id = p.account_id
     LEFT JOIN invoices i ON i.id = p.invoice_id
     ORDER BY p.id DESC
     LIMIT 30'
)->fetchAll(PDO::FETCH_ASSOC);

function methodLabel(string $m): string
{
    return match ($m) {
        'cash'          => 'Nakit',
        'bank_transfer' => 'Havale / EFT',
        'credit_card'   => 'Kredi Kartı',
        'check'         => 'Çek',
        default         => $m,
    };
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-cash-coin text-success me-2"></i>Tahsilat ve Çek Takibi</h3>
        <small class="text-muted">Nakit, Havale/EFT, Kredi Kartı ve vadeli çek girişleri</small>
    </div>
    <a href="faturalar.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-receipt me-1"></i>Faturalara Dön</a>
</div>

<div class="row g-4">
    <!-- Tahsilat Formu -->
    <div class="col-lg-5">
        <div class="card card-erp">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold text-success"><i class="bi bi-plus-circle me-2"></i>Yeni Tahsilat Girişi</h6>
            </div>
            <div class="card-body">
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="form_action" value="add_payment">

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Cari Hesap *</label>
                        <select name="account_id" class="form-select form-select-sm" required>
                            <option value="">-- Cari Seçiniz --</option>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?= (int) $acc['id'] ?>" <?= $preAccountId === (int) $acc['id'] ? 'selected' : '' ?>>
                                    <?= e($acc['code']) ?> — <?= e($acc['name']) ?> (<?= e($acc['currency']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Bağlı Açık Fatura (Opsiyonel)</label>
                        <select name="invoice_id" class="form-select form-select-sm">
                            <option value="">-- Genel Tahsilat (Faturasız) --</option>
                            <?php foreach ($openInvoices as $oi): ?>
                                <?php $rem = round((float) $oi['grand_total'] - (float) $oi['paid_amount'], 2); ?>
                                <option value="<?= (int) $oi['id'] ?>" <?= $preInvoiceId === (int) $oi['id'] ? 'selected' : '' ?>>
                                    <?= e($oi['invoice_no']) ?> (Kalan: <?= number_format($rem, 2, ',', '.') ?> <?= e($oi['currency']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Ödeme Yöntemi *</label>
                            <select name="payment_method" id="payMethod" class="form-select form-select-sm" onchange="toggleCheckFields()">
                                <option value="cash">Nakit</option>
                                <option value="bank_transfer">Havale / EFT</option>
                                <option value="credit_card">Kredi Kartı</option>
                                <option value="check">Çek</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Tarih *</label>
                            <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" class="form-control form-control-sm" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Tutar *</label>
                        <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" required placeholder="0.00">
                    </div>

                    <!-- Çek Detayları -->
                    <div id="checkFields" class="border rounded p-3 bg-light mb-3 d-none">
                        <h6 class="small fw-bold text-primary mb-2"><i class="bi bi-card-heading me-1"></i>Çek Bilgileri</h6>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small mb-1">Çek No *</label>
                                <input type="text" name="check_no" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1">Vade Tarihi *</label>
                                <input type="date" name="due_date" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1">Banka *</label>
                                <input type="text" name="bank_name" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1">Şube</label>
                                <input type="text" name="branch_name" class="form-control form-control-sm">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Açıklama</label>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="Makbuz / dekont notu...">
                    </div>

                    <button type="submit" class="btn btn-success w-100 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i>Tahsilatı Kaydet
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Çek Portföyü ve Son Tahsilatlar -->
    <div class="col-lg-7">
        <div class="card card-erp mb-4">
            <div class="card-header bg-white py-2">
                <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-wallet-fill me-2"></i>Çek Portföyü</h6>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-erp table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Vade</th>
                            <th>Çek No / Banka</th>
                            <th>Cari</th>
                            <th class="text-end">Tutar</th>
                            <th class="text-center">Durum</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($checks)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-3">Kayıtlı çek bulunmamaktadır.</td></tr>
                        <?php else: ?>
                            <?php foreach ($checks as $c): ?>
                                <tr>
                                    <td class="small fw-semibold"><?= e($c['due_date']) ?></td>
                                    <td class="small">
                                        <span class="font-monospace"><?= e($c['check_no']) ?></span><br>
                                        <span class="text-muted"><?= e($c['bank_name']) ?></span>
                                    </td>
                                    <td class="small"><?= e($c['account_name']) ?></td>
                                    <td class="text-end small fw-bold"><?= number_format((float) $c['amount'], 2, ',', '.') ?> <?= e($c['currency']) ?></td>
                                    <td class="text-center">
                                        <?php if ($c['status'] === 'collected'): ?>
                                            <span class="badge bg-success">Tahsil Edildi</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Portföyde</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php if ($c['status'] === 'portfolio'): ?>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="form_action" value="collect_check">
                                                <input type="hidden" name="check_id" value="<?= (int) $c['id'] ?>">
                                                <button type="submit" class="btn btn-outline-success btn-sm" title="Tahsil Edildi İşaretle">
                                                    <i class="bi bi-check2"></i>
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

        <div class="card card-erp">
            <div class="card-header bg-white py-2">
                <h6 class="mb-0 fw-bold"><i class="bi bi-clock-history me-2"></i>Son Tahsilatlar</h6>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-erp table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Makbuz No</th>
                            <th>Tarih</th>
                            <th>Cari</th>
                            <th>Yöntem</th>
                            <th class="text-end">Tutar</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($payments)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">Henüz tahsilat kaydı yok.</td></tr>
                        <?php else: ?>
                            <?php foreach ($payments as $p): ?>
                                <tr>
                                    <td class="font-monospace small fw-semibold"><?= e($p['receipt_no']) ?></td>
                                    <td class="small text-muted"><?= e($p['payment_date']) ?></td>
                                    <td class="small"><?= e($p['account_name']) ?></td>
                                    <td class="small"><span class="badge bg-light text-dark border"><?= e(methodLabel($p['payment_method'])) ?></span></td>
                                    <td class="text-end small fw-bold text-success"><?= number_format((float) $p['amount'], 2, ',', '.') ?> <?= e($p['currency']) ?></td>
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
function toggleCheckFields() {
    const method = document.getElementById('payMethod').value;
    const box = document.getElementById('checkFields');
    box.classList.toggle('d-none', method !== 'check');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
