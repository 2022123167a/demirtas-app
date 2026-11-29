<?php
/**
 * cari_detay.php — Cari Hesap Ekstresi ve Açık Faturalar
 *
 * Modül 02: Seçilen carinin tüm hesap hareketleri, açık faturaları,
 * risk limiti durumu ve yazdırılabilir/PDF uyumlu ekstre görünümü.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tcmb.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */

$accountId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$accountId || $accountId < 1) {
    setFlash('danger', 'Geçersiz cari hesap numarası.');
    header('Location: cariler.php');
    exit;
}

$accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? LIMIT 1');
$accStmt->execute([$accountId]);
$account = $accStmt->fetch(PDO::FETCH_ASSOC);

if (!$account) {
    setFlash('danger', 'Cari hesap bulunamadı.');
    header('Location: cariler.php');
    exit;
}

$eurInfo = getLatestEurRate($pdo);
$eurRate = (float) $eurInfo['selling_rate'];

// Hesap hareketleri (tarih sırasıyla yürüyen bakiye için)
$txStmt = $pdo->prepare(
    'SELECT * FROM account_transactions
     WHERE account_id = ?
     ORDER BY tx_date ASC, id ASC'
);
$txStmt->execute([$accountId]);
$transactions = $txStmt->fetchAll(PDO::FETCH_ASSOC);

$totalDebit  = 0.0;
$totalCredit = 0.0;
foreach ($transactions as $tx) {
    $totalDebit  += (float) $tx['debit'];
    $totalCredit += (float) $tx['credit'];
}
$netBalance = $totalDebit - $totalCredit;
$tryBalance = convertToTry($netBalance, $account['currency'], $eurRate);

// Açık / Kısmi Ödenmiş Faturalar
$invStmt = $pdo->prepare(
    "SELECT id, invoice_no, invoice_type, invoice_date, due_date, currency, grand_total, paid_amount, status
     FROM invoices
     WHERE account_id = ? AND status IN ('open', 'partial')
     ORDER BY due_date ASC"
);
$invStmt->execute([$accountId]);
$openInvoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Cari Ekstre: ' . $account['name'];

function docTypeLabel(string $docType): string
{
    return match ($docType) {
        'opening'          => 'Açılış Bakiyesi',
        'invoice'          => 'Satış Faturası',
        'purchase_invoice' => 'Alış Faturası',
        'payment'          => 'Ödeme / Tediye',
        'collection'       => 'Tahsilat',
        'check'            => 'Çek',
        'adjustment'       => 'Mahsup / Düzeltme',
        default            => $docType,
    };
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
    <div>
        <a href="cariler.php" class="btn btn-outline-secondary btn-sm mb-2">
            <i class="bi bi-arrow-left me-1"></i>Cari Listesine Dön
        </a>
        <h3 class="fw-bold mb-0"><?= e($account['name']) ?></h3>
        <small class="text-muted font-monospace">Cari Kodu: <?= e($account['code']) ?></small>
    </div>
    <div class="d-flex gap-2">
        <button onclick="window.print()" class="btn btn-primary btn-sm">
            <i class="bi bi-printer me-1"></i>Ekstre Yazdır / PDF
        </button>
    </div>
</div>

<!-- Yazdırma Başlığı -->
<div class="d-none d-print-block mb-3">
    <h4 class="fw-bold mb-0">Demirtaş Yapı Market — Cari Hesap Ekstresi</h4>
    <div><?= e($account['code']) ?> — <?= e($account['name']) ?></div>
    <small class="text-muted">Düzenlenme Tarihi: <?= date('d.m.Y H:i') ?></small>
    <hr>
</div>

<!-- Özet Kartları -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card card-erp h-100">
            <div class="card-body">
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-building me-1"></i>Firma Bilgileri</h6>
                <div class="small">
                    <div><strong>VKN / TCKN:</strong> <?= e($account['tax_no'] ?: '—') ?> (<?= e($account['tax_office'] ?: '—') ?>)</div>
                    <div><strong>Telefon:</strong> <?= e($account['phone'] ?: '—') ?></div>
                    <div><strong>E-posta:</strong> <?= e($account['email'] ?: '—') ?></div>
                    <div><strong>Konum:</strong> <?= e($account['city'] ?: '—') ?><?= $account['district'] ? ' / ' . e($account['district']) : '' ?></div>
                    <?php if (!empty($account['notes'])): ?>
                        <div class="mt-2 text-danger"><strong>Not:</strong> <?= e($account['notes']) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card card-erp h-100">
            <div class="card-body">
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-wallet2 me-1"></i>Bakiye Özeti</h6>
                <div class="small">
                    <div class="d-flex justify-content-between"><span>Toplam Borç:</span> <strong><?= number_format($totalDebit, 2, ',', '.') ?> <?= e($account['currency']) ?></strong></div>
                    <div class="d-flex justify-content-between"><span>Toplam Alacak:</span> <strong><?= number_format($totalCredit, 2, ',', '.') ?> <?= e($account['currency']) ?></strong></div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between fs-6">
                        <span>Net Bakiye:</span>
                        <strong class="<?= $netBalance > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= number_format(abs($netBalance), 2, ',', '.') ?> <?= e($account['currency']) ?>
                            <?= $netBalance > 0 ? '(Borçlu)' : ($netBalance < 0 ? '(Alacaklı)' : '') ?>
                        </strong>
                    </div>
                    <?php if ($account['currency'] === 'EUR'): ?>
                        <div class="d-flex justify-content-between text-muted mt-1">
                            <span>TL Karşılığı (<?= number_format($eurRate, 4, ',', '.') ?>):</span>
                            <span><?= number_format(abs($tryBalance), 2, ',', '.') ?> ₺</span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card card-erp h-100">
            <div class="card-body">
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-shield-exclamation me-1"></i>Risk ve Bloke Durumu</h6>
                <div class="mb-2">
                    <?php if ((int) $account['is_credit_blocked'] === 1): ?>
                        <span class="badge bg-danger fs-6"><i class="bi bi-lock-fill me-1"></i>HESAP BLOKELİ</span>
                    <?php else: ?>
                        <span class="badge bg-success fs-6"><i class="bi bi-check-circle me-1"></i>Aktif / Açık</span>
                    <?php endif; ?>
                </div>
                <div class="small">
                    <strong>Risk Limiti:</strong>
                    <?php if ($account['risk_limit'] === null): ?>
                        Limitsiz
                    <?php else: ?>
                        <?= number_format((float) $account['risk_limit'], 2, ',', '.') ?> <?= e($account['currency']) ?>
                        <?php if ($netBalance > (float) $account['risk_limit']): ?>
                            <div class="text-danger fw-bold mt-1">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Risk limiti aşılmıştır!
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Açık Faturalar -->
<?php if (!empty($openInvoices)): ?>
<div class="card card-erp mb-4">
    <div class="card-header bg-white py-2">
        <h6 class="mb-0 fw-bold text-danger"><i class="bi bi-receipt me-2"></i>Açık / Kısmi Ödenmiş Faturalar</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th>Fatura No</th>
                    <th>Tür</th>
                    <th>Fatura Tarihi</th>
                    <th>Vade Tarihi</th>
                    <th class="text-end">Genel Toplam</th>
                    <th class="text-end">Ödenen</th>
                    <th class="text-end">Kalan Tutar</th>
                    <th class="text-center">Durum</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($openInvoices as $inv): ?>
                    <?php $rem = (float) $inv['grand_total'] - (float) $inv['paid_amount']; ?>
                    <tr>
                        <td class="font-monospace small fw-semibold"><?= e($inv['invoice_no']) ?></td>
                        <td class="small"><?= $inv['invoice_type'] === 'sales' ? 'Satış' : 'Alış' ?></td>
                        <td class="small"><?= e($inv['invoice_date']) ?></td>
                        <td class="small"><?= e($inv['due_date']) ?></td>
                        <td class="text-end small"><?= number_format((float) $inv['grand_total'], 2, ',', '.') ?> <?= e($inv['currency']) ?></td>
                        <td class="text-end small"><?= number_format((float) $inv['paid_amount'], 2, ',', '.') ?> <?= e($inv['currency']) ?></td>
                        <td class="text-end small fw-bold text-danger"><?= number_format($rem, 2, ',', '.') ?> <?= e($inv['currency']) ?></td>
                        <td class="text-center">
                            <span class="badge <?= $inv['status'] === 'partial' ? 'bg-warning text-dark' : 'bg-danger' ?>">
                                <?= $inv['status'] === 'partial' ? 'Kısmi Ödendi' : 'Açık' ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Hesap Hareketleri -->
<div class="card card-erp">
    <div class="card-header bg-white py-2">
        <h6 class="mb-0 fw-bold"><i class="bi bi-list-ul me-2 text-primary"></i>Cari Hesap Hareketleri</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-erp table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th>Tarih</th>
                    <th>Vade</th>
                    <th>İşlem Türü</th>
                    <th>Belge No</th>
                    <th>Açıklama</th>
                    <th class="text-end">Borç</th>
                    <th class="text-end">Alacak</th>
                    <th class="text-end">Yürüyen Bakiye</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($transactions)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">Bu cariye ait hesap hareketi bulunmamaktadır.</td>
                    </tr>
                <?php else: ?>
                    <?php $running = 0.0; ?>
                    <?php foreach ($transactions as $tx): ?>
                        <?php
                        $running += (float) $tx['debit'] - (float) $tx['credit'];
                        ?>
                        <tr>
                            <td class="small"><?= e($tx['tx_date']) ?></td>
                            <td class="small text-muted"><?= e($tx['due_date'] ?: '—') ?></td>
                            <td class="small"><?= e(docTypeLabel($tx['doc_type'])) ?></td>
                            <td class="font-monospace small"><?= e($tx['doc_no'] ?: '—') ?></td>
                            <td class="small"><?= e($tx['description'] ?: '—') ?></td>
                            <td class="text-end small text-danger">
                                <?= (float) $tx['debit'] > 0 ? number_format((float) $tx['debit'], 2, ',', '.') . ' ' . e($tx['currency']) : '—' ?>
                            </td>
                            <td class="text-end small text-success">
                                <?= (float) $tx['credit'] > 0 ? number_format((float) $tx['credit'], 2, ',', '.') . ' ' . e($tx['currency']) : '—' ?>
                            </td>
                            <td class="text-end small fw-bold <?= $running > 0 ? 'text-danger' : 'text-success' ?>">
                                <?= number_format(abs($running), 2, ',', '.') ?> <?= e($tx['currency']) ?>
                                <small class="text-muted"><?= $running > 0 ? '(B)' : ($running < 0 ? '(A)' : '') ?></small>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
