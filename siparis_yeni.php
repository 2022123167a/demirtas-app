<?php
/**
 * siparis_yeni.php — Yeni Sipariş Oluşturma (Birim Dönüşümü ve Risk Limiti Kontrolü)
 *
 * Modül 04: Müşteri mevcut bakiyesi + sipariş tutarı risk_limit değerini aşarsa
 * veya cari blokeli ise sipariş otomatik olarak 'pending_approval' durumuna alınır.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/finance.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */
$pageTitle = 'Yeni Sipariş Oluştur';
$user      = currentUser();

// Aktif müşterileri mevcut bakiyeleriyle çek
$customers = $pdo->query(
    "SELECT a.id, a.code, a.name, a.currency, a.risk_limit, a.is_credit_blocked,
            COALESCE(SUM(tx.debit - tx.credit), 0) AS current_balance
     FROM accounts a
     LEFT JOIN account_transactions tx ON tx.account_id = a.id
     WHERE a.is_active = 1 AND a.type IN ('customer', 'both')
     GROUP BY a.id
     ORDER BY a.name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

// Aktif ürünleri çek
$products = $pdo->query(
    'SELECT id, sku, name, sale_unit, base_unit, conversion_factor, sale_price, vat_rate
     FROM products
     WHERE is_active = 1
     ORDER BY name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$productMap = [];
foreach ($products as $p) {
    $productMap[(int) $p['id']] = $p;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $customerId          = (int) ($_POST['customer_id'] ?? 0);
    $generalDiscountRate = (float) str_replace(',', '.', (string) ($_POST['general_discount_rate'] ?? '0'));
    $notes               = trim((string) ($_POST['notes'] ?? ''));

    $prodIds   = $_POST['product_id'] ?? [];
    $units     = $_POST['unit_used'] ?? [];
    $qtys      = $_POST['quantity'] ?? [];
    $prices    = $_POST['unit_price'] ?? [];
    $discRates = $_POST['discount_rate'] ?? [];

    $custStmt = $pdo->prepare(
        "SELECT a.*, COALESCE(SUM(tx.debit - tx.credit), 0) AS current_balance
         FROM accounts a
         LEFT JOIN account_transactions tx ON tx.account_id = a.id
         WHERE a.id = ? AND a.is_active = 1
         GROUP BY a.id"
    );
    $custStmt->execute([$customerId]);
    $customer = $custStmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        setFlash('danger', 'Lütfen geçerli bir müşteri seçin.');
        header('Location: siparis_yeni.php');
        exit;
    }

    $rawItems = [];
    for ($i = 0; $i < count($prodIds); $i++) {
        $pid = (int) ($prodIds[$i] ?? 0);
        $qty = (float) str_replace(',', '.', (string) ($qtys[$i] ?? '0'));
        if ($pid < 1 || $qty <= 0 || !isset($productMap[$pid])) {
            continue;
        }
        $prod     = $productMap[$pid];
        $unitUsed = trim((string) ($units[$i] ?? $prod['sale_unit']));
        $price    = (float) str_replace(',', '.', (string) ($prices[$i] ?? $prod['sale_price']));
        $disc     = (float) str_replace(',', '.', (string) ($discRates[$i] ?? '0'));

        // Eğer temel birim seçildiyse ve dönüşüm çarpanı > 1 ise birim fiyatı orantılı uyarla veya kullanıcının girdiği fiyatı al
        $rawItems[] = [
            'product_id'    => $pid,
            'unit_used'     => $unitUsed !== '' ? $unitUsed : $prod['sale_unit'],
            'quantity'      => $qty,
            'unit_price'    => $price,
            'discount_rate' => $disc,
            'vat_rate'      => (int) $prod['vat_rate'],
        ];
    }

    if (empty($rawItems)) {
        setFlash('danger', 'Siparişe en az bir geçerli ürün satırı eklemelisiniz.');
        header('Location: siparis_yeni.php');
        exit;
    }

    $calc = calculateDocumentTotals($rawItems, $generalDiscountRate);

    // Risk limiti ve bloke kontrolü
    $currentBalance = (float) $customer['current_balance'];
    $riskLimit      = $customer['risk_limit'] !== null ? (float) $customer['risk_limit'] : null;
    $isBlocked      = (int) $customer['is_credit_blocked'] === 1;
    $projectedBal   = $currentBalance + $calc['grand_total'];

    $needsApproval = false;
    $approvalNotes = [];

    if ($isBlocked) {
        $needsApproval   = true;
        $approvalNotes[] = 'Cari hesap blokeli durumda';
    }
    if ($riskLimit !== null && $projectedBal > $riskLimit) {
        $needsApproval   = true;
        $approvalNotes[] = sprintf(
            'Risk limiti aşımı (Limit: %.2f, Sipariş Sonrası Bakiye: %.2f)',
            $riskLimit,
            $projectedBal
        );
    }

    $status       = $needsApproval ? 'pending_approval' : 'approved';
    $approvalNote = !empty($approvalNotes) ? implode(' | ', $approvalNotes) : null;
    $orderNo      = generateDocumentNo($pdo, 'orders', 'order_no', 'SIP');

    try {
        $pdo->beginTransaction();

        $ordStmt = $pdo->prepare(
            'INSERT INTO orders
             (order_no, customer_id, sales_rep_id, order_date, status, approval_note,
              approved_by, approved_at, subtotal, line_discount_total,
              general_discount_rate, general_discount_amount, vat_total, grand_total, notes)
             VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ordStmt->execute([
            $orderNo,
            $customerId,
            (int) $user['id'],
            $status,
            $approvalNote,
            $needsApproval ? null : (int) $user['id'],
            $needsApproval ? null : date('Y-m-d H:i:s'),
            $calc['subtotal'],
            $calc['line_discount_total'],
            $calc['general_discount_rate'],
            $calc['general_discount_amount'],
            $calc['vat_total'],
            $calc['grand_total'],
            $notes !== '' ? $notes : null,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            'INSERT INTO order_items
             (order_id, product_id, unit_used, quantity, shipped_quantity, unit_price,
              discount_rate, discount_amount, vat_rate, vat_amount, line_total)
             VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($calc['lines'] as $line) {
            $itemStmt->execute([
                $orderId,
                $line['product_id'],
                $line['unit_used'],
                $line['quantity'],
                $line['unit_price'],
                $line['discount_rate'],
                $line['discount_amount'],
                $line['vat_rate'],
                $line['vat_amount'],
                $line['line_total'],
            ]);
        }

        logAudit($pdo, 'create', 'orders', $orderId, null, [
            'order_no'    => $orderNo,
            'customer_id' => $customerId,
            'grand_total' => $calc['grand_total'],
            'status'      => $status,
        ]);

        $pdo->commit();

        if ($needsApproval) {
            setFlash('warning', "{$orderNo} numaralı sipariş oluşturuldu ancak risk/bloke nedeniyle Patron Onayına düştü: {$approvalNote}");
        } else {
            setFlash('success', "{$orderNo} numaralı sipariş onaylı olarak oluşturuldu.");
        }
        header('Location: siparisler.php');
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlash('danger', 'Sipariş kaydedilirken hata oluştu: ' . $e->getMessage());
        header('Location: siparis_yeni.php');
        exit;
    }
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="fw-bold mb-0"><i class="bi bi-cart-plus-fill text-primary me-2"></i>Yeni Sipariş Oluştur</h3>
        <small class="text-muted">Satır ve genel iskonto, karışık KDV ve otomatik risk limiti kontrolü</small>
    </div>
    <a href="siparisler.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Siparişlere Dön</a>
</div>

<form method="post" action="siparis_yeni.php" id="orderForm">
    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

    <div class="card card-erp mb-3">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Müşteri Seçin *</label>
                    <select name="customer_id" id="customerSelect" class="form-select form-select-sm" required onchange="updateCustomerRiskInfo()">
                        <option value="">-- Müşteri Seçiniz --</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= (int) $c['id'] ?>"
                                    data-balance="<?= (float) $c['current_balance'] ?>"
                                    data-limit="<?= $c['risk_limit'] !== null ? (float) $c['risk_limit'] : '' ?>"
                                    data-blocked="<?= (int) $c['is_credit_blocked'] ?>"
                                    data-curr="<?= e($c['currency']) ?>">
                                <?= e($c['code']) ?> — <?= e($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="customerRiskBanner" class="mt-2 small"></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Fatura Altı Genel İskonto (%)</label>
                    <input type="number" step="0.01" min="0" max="100" name="general_discount_rate" id="genDiscRate"
                           value="0" class="form-control form-control-sm" oninput="recalcTotals()">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Sipariş Notu</label>
                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="Teslimat / şantiye notu...">
                </div>
            </div>
        </div>
    </div>

    <div class="card card-erp mb-3">
        <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold">Sipariş Kalemleri</h6>
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="addRow()">
                <i class="bi bi-plus-lg me-1"></i>Satır Ekle
            </button>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0" id="itemsTable">
                <thead class="table-light">
                    <tr>
                        <th style="width: 34%;">Ürün</th>
                        <th style="width: 12%;">Birim</th>
                        <th style="width: 11%;">Miktar</th>
                        <th style="width: 13%;">Birim Fiyat</th>
                        <th style="width: 10%;">İsk. (%)</th>
                        <th style="width: 8%;">KDV</th>
                        <th style="width: 12%;" class="text-end">Satır Toplamı</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="itemsBody"></tbody>
            </table>
        </div>
        <div class="card-footer bg-white">
            <div class="row justify-content-end">
                <div class="col-md-4 small">
                    <div class="d-flex justify-content-between"><span>Ara Toplam:</span><strong id="sumSubtotal">0,00 ₺</strong></div>
                    <div class="d-flex justify-content-between text-muted"><span>Satır İskontosu:</span><span id="sumLineDisc">0,00 ₺</span></div>
                    <div class="d-flex justify-content-between text-muted"><span>Genel İskonto:</span><span id="sumGenDisc">0,00 ₺</span></div>
                    <div class="d-flex justify-content-between text-muted"><span>Toplam KDV:</span><span id="sumVat">0,00 ₺</span></div>
                    <hr class="my-1">
                    <div class="d-flex justify-content-between fs-5 fw-bold text-primary"><span>Genel Toplam:</span><span id="sumGrand">0,00 ₺</span></div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-end">
        <button type="submit" class="btn btn-primary px-4 fw-semibold">
            <i class="bi bi-check2-circle me-1"></i>Siparişi Kaydet
        </button>
    </div>
</form>

<script>
const PRODUCTS = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;

function addRow() {
    const tbody = document.getElementById('itemsBody');
    const tr = document.createElement('tr');

    let opts = '<option value="">-- Ürün Seçiniz --</option>';
    PRODUCTS.forEach(p => {
        opts += `<option value="${p.id}" data-saleunit="${p.sale_unit}" data-baseunit="${p.base_unit}" data-factor="${p.conversion_factor}" data-price="${p.sale_price}" data-vat="${p.vat_rate}">${p.sku} — ${p.name}</option>`;
    });

    tr.innerHTML = `
        <td><select name="product_id[]" class="form-select form-select-sm prod-sel" required onchange="onProductChange(this)">${opts}</select></td>
        <td><select name="unit_used[]" class="form-select form-select-sm unit-sel" onchange="onUnitChange(this)"><option value="ADET">ADET</option></select></td>
        <td><input type="number" step="0.001" min="0.001" name="quantity[]" class="form-control form-control-sm qty-inp" value="1" required oninput="recalcTotals()"></td>
        <td><input type="number" step="0.01" min="0" name="unit_price[]" class="form-control form-control-sm price-inp" value="0" required oninput="recalcTotals()"></td>
        <td><input type="number" step="0.01" min="0" max="100" name="discount_rate[]" class="form-control form-control-sm disc-inp" value="0" oninput="recalcTotals()"></td>
        <td class="small text-center vat-lbl">%20</td>
        <td class="text-end small fw-bold line-total-lbl">0,00 ₺</td>
        <td><button type="button" class="btn btn-outline-danger btn-sm" onclick="this.closest('tr').remove(); recalcTotals();"><i class="bi bi-trash"></i></button></td>
    `;
    tbody.appendChild(tr);
}

function onProductChange(sel) {
    const tr = sel.closest('tr');
    const opt = sel.options[sel.selectedIndex];
    const unitSel = tr.querySelector('.unit-sel');
    const priceInp = tr.querySelector('.price-inp');
    const vatLbl = tr.querySelector('.vat-lbl');

    if (!opt || !opt.value) return;

    const sUnit = opt.getAttribute('data-saleunit');
    const bUnit = opt.getAttribute('data-baseunit');
    const factor = parseFloat(opt.getAttribute('data-factor') || '1');
    const sPrice = parseFloat(opt.getAttribute('data-price') || '0');
    const vat = opt.getAttribute('data-vat') || '20';

    unitSel.innerHTML = `<option value="${sUnit}" data-price="${sPrice}">${sUnit}</option>`;
    if (bUnit && bUnit !== sUnit && factor > 0) {
        const bPrice = (sPrice / factor).toFixed(2);
        unitSel.innerHTML += `<option value="${bUnit}" data-price="${bPrice}">${bUnit} (1 ${sUnit} = ${factor} ${bUnit})</option>`;
    }
    priceInp.value = sPrice.toFixed(2);
    vatLbl.textContent = '%' + vat;
    recalcTotals();
}

function onUnitChange(unitSel) {
    const tr = unitSel.closest('tr');
    const opt = unitSel.options[unitSel.selectedIndex];
    if (opt) {
        tr.querySelector('.price-inp').value = opt.getAttribute('data-price') || '0';
    }
    recalcTotals();
}

function recalcTotals() {
    let subtotal = 0, lineDiscTotal = 0, netBeforeGen = 0;
    const genRate = Math.min(100, Math.max(0, parseFloat(document.getElementById('genDiscRate').value || '0')));
    const rows = document.querySelectorAll('#itemsBody tr');
    const lineData = [];

    rows.forEach(tr => {
        const sel = tr.querySelector('.prod-sel');
        const opt = sel.options[sel.selectedIndex];
        const vatRate = opt && opt.value ? parseFloat(opt.getAttribute('data-vat') || '20') : 20;
        const qty = Math.max(0, parseFloat(tr.querySelector('.qty-inp').value || '0'));
        const price = Math.max(0, parseFloat(tr.querySelector('.price-inp').value || '0'));
        const dRate = Math.min(100, Math.max(0, parseFloat(tr.querySelector('.disc-inp').value || '0')));

        const gross = +(qty * price).toFixed(2);
        const lDisc = +(gross * (dRate / 100)).toFixed(2);
        const netAfter = +(gross - lDisc).toFixed(2);

        subtotal += gross;
        lineDiscTotal += lDisc;
        netBeforeGen += netAfter;
        lineData.push({ tr, netAfter, vatRate });
    });

    const genDiscAmt = +(netBeforeGen * (genRate / 100)).toFixed(2);
    let vatTotal = 0;
    lineData.forEach(item => {
        const ratio = netBeforeGen > 0 ? (item.netAfter / netBeforeGen) : 0;
        const taxable = +(item.netAfter - genDiscAmt * ratio).toFixed(2);
        const vat = +(taxable * (item.vatRate / 100)).toFixed(2);
        vatTotal += vat;
        item.tr.querySelector('.line-total-lbl').textContent = (taxable + vat).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺';
    });

    const grand = +(netBeforeGen - genDiscAmt + vatTotal).toFixed(2);
    const fmt = v => v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺';
    document.getElementById('sumSubtotal').textContent = fmt(subtotal);
    document.getElementById('sumLineDisc').textContent = fmt(lineDiscTotal);
    document.getElementById('sumGenDisc').textContent = fmt(genDiscAmt);
    document.getElementById('sumVat').textContent = fmt(vatTotal);
    document.getElementById('sumGrand').textContent = fmt(grand);
    updateCustomerRiskInfo(grand);
}

function updateCustomerRiskInfo(orderGrand = 0) {
    const sel = document.getElementById('customerSelect');
    const opt = sel.options[sel.selectedIndex];
    const banner = document.getElementById('customerRiskBanner');
    if (!opt || !opt.value) { banner.innerHTML = ''; return; }

    const bal = parseFloat(opt.getAttribute('data-balance') || '0');
    const limStr = opt.getAttribute('data-limit');
    const blocked = parseInt(opt.getAttribute('data-blocked') || '0', 10) === 1;
    const curr = opt.getAttribute('data-curr') || 'TRY';

    let html = `<span class="text-muted">Mevcut Bakiye: <strong>${bal.toLocaleString('tr-TR', {minimumFractionDigits:2})} ${curr}</strong></span>`;
    if (limStr !== '') {
        const lim = parseFloat(limStr);
        html += ` | <span class="text-muted">Risk Limiti: <strong>${lim.toLocaleString('tr-TR', {minimumFractionDigits:2})} ${curr}</strong></span>`;
        if (bal + orderGrand > lim) {
            html += `<div class="text-danger fw-bold mt-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Uyarı: Risk limiti aşılıyor — sipariş Patron Onayına düşecektir.</div>`;
        }
    }
    if (blocked) {
        html += `<div class="text-danger fw-bold mt-1"><i class="bi bi-lock-fill me-1"></i>Cari Blokeli — sipariş Patron Onayına düşecektir.</div>`;
    }
    banner.innerHTML = html;
}

addRow();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
