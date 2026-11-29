<?php
/**
 * api/sync.php — Saha Satış Mobil Uygulaması Senkronizasyon API'si
 *
 * Uç Noktalar:
 *   POST ?action=login     : Kullanıcı adı/şifre ile giriş ve HMAC token üretimi
 *   GET  ?action=bootstrap : Müşteriler (bakiye/risk) ve Ürünler (MERKEZ/OSB stokları) JSON
 *   POST                   : Çevrimdışı (offline) siparişleri client_uuid idempotency ile kaydetme
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/finance.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** @var PDO $pdo */

const API_TOKEN_SECRET = 'DemirtasErp_MobilSync_2026_SecretKey!';

/**
 * JSON yanıt döndürür ve betiği sonlandırır.
 */
function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Kullanıcı için HMAC imzalı taşıyıcı (Bearer) token üretir.
 */
function createApiToken(int $userId, string $role): string
{
    $exp     = time() + (86400 * 7); // 7 gün geçerli
    $payload = base64_encode(json_encode(['uid' => $userId, 'role' => $role, 'exp' => $exp]));
    $sig     = hash_hmac('sha256', $payload, API_TOKEN_SECRET);
    return $payload . '.' . $sig;
}

/**
 * Authorization: Bearer <token> başlığını veya aktif oturumu doğrular.
 *
 * @return array{id:int, role:string}|null
 */
function authenticateApiRequest(PDO $pdo): ?array
{
    // 1. Web oturumu açıksa kabul et
    if (isLoggedIn()) {
        $u = currentUser();
        return ['id' => (int) $u['id'], 'role' => (string) $u['role']];
    }

    // 2. Bearer token kontrolü
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(.+)/i', $authHeader, $m)) {
        $parts = explode('.', trim($m[1]), 2);
        if (count($parts) === 2) {
            [$payloadB64, $sig] = $parts;
            $expected = hash_hmac('sha256', $payloadB64, API_TOKEN_SECRET);
            if (hash_equals($expected, $sig)) {
                $data = json_decode((string) base64_decode($payloadB64), true);
                if (is_array($data) && ($data['exp'] ?? 0) >= time() && !empty($data['uid'])) {
                    $st = $pdo->prepare('SELECT id, role FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
                    $st->execute([(int) $data['uid']]);
                    $u = $st->fetch(PDO::FETCH_ASSOC);
                    if ($u) {
                        return ['id' => (int) $u['id'], 'role' => (string) $u['role']];
                    }
                }
            }
        }
    }

    return null;
}

$action = trim((string) ($_GET['action'] ?? ''));

// ============================================================================
// 1. MOBİL GİRİŞ (POST ?action=login)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    $rawBody = file_get_contents('php://input');
    $input   = json_decode((string) $rawBody, true) ?: $_POST;

    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if ($username === '' || $password === '') {
        jsonResponse(['success' => false, 'message' => 'Kullanıcı adı ve şifre zorunludur.'], 400);
    }

    $st = $pdo->prepare(
        'SELECT id, full_name, username, password_hash, role, is_active
         FROM users WHERE username = ? OR email = ? LIMIT 1'
    );
    $st->execute([$username, $username]);
    $user = $st->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password_hash'])) {
        jsonResponse(['success' => false, 'message' => 'Kullanıcı adı veya şifre hatalı.'], 401);
    }
    if ((int) $user['is_active'] !== 1) {
        jsonResponse(['success' => false, 'message' => 'Hesabınız pasif durumdadır.'], 403);
    }

    $token = createApiToken((int) $user['id'], (string) $user['role']);
    logAudit($pdo, 'login', 'users', (int) $user['id'], null, ['channel' => 'mobile_api']);

    jsonResponse([
        'success' => true,
        'token'   => $token,
        'user'    => [
            'id'        => (int) $user['id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'role'      => $user['role'],
        ],
    ]);
}

// Diğer tüm uç noktalar kimlik doğrulaması gerektirir
$apiUser = authenticateApiRequest($pdo);
if ($apiUser === null) {
    jsonResponse([
        'success' => false,
        'message' => 'Yetkisiz erişim. Lütfen önce mobil giriş yapın.',
    ], 401);
}

// ============================================================================
// 2. VERİ ÇEKME (GET ?action=bootstrap)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'bootstrap') {
    // Müşteriler + anlık bakiye + risk limiti
    $accounts = $pdo->query(
        "SELECT a.id, a.code, a.name, a.type, a.city, a.district, a.phone,
                a.currency, a.risk_limit, a.is_credit_blocked,
                COALESCE(SUM(tx.debit - tx.credit), 0) AS current_balance
         FROM accounts a
         LEFT JOIN account_transactions tx ON tx.account_id = a.id
         WHERE a.is_active = 1 AND a.type IN ('customer', 'both')
         GROUP BY a.id
         ORDER BY a.name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($accounts as &$acc) {
        $acc['id']                = (int) $acc['id'];
        $acc['is_credit_blocked'] = (int) $acc['is_credit_blocked'];
        $acc['risk_limit']        = $acc['risk_limit'] !== null ? (float) $acc['risk_limit'] : null;
        $acc['current_balance']   = round((float) $acc['current_balance'], 2);
    }
    unset($acc);

    // Ürünler + MERKEZ ve OSB depo stokları
    $products = $pdo->query(
        "SELECT p.id, p.sku, p.barcode, p.name, p.category,
                p.base_unit, p.sale_unit, p.conversion_factor,
                p.sale_price, p.vat_rate,
                COALESCE(SUM(CASE WHEN w.code = 'MERKEZ' THEN sm.quantity_sale_unit ELSE 0 END), 0) AS merkez_qty,
                COALESCE(SUM(CASE WHEN w.code = 'OSB'    THEN sm.quantity_sale_unit ELSE 0 END), 0) AS osb_qty,
                COALESCE(SUM(sm.quantity_sale_unit), 0) AS total_qty
         FROM products p
         LEFT JOIN stock_movements sm ON sm.product_id = p.id
         LEFT JOIN warehouses w ON w.id = sm.warehouse_id
         WHERE p.is_active = 1
         GROUP BY p.id
         ORDER BY p.name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($products as &$prod) {
        $prod['id']                = (int) $prod['id'];
        $prod['conversion_factor'] = (float) $prod['conversion_factor'];
        $prod['sale_price']        = (float) $prod['sale_price'];
        $prod['vat_rate']          = (int) $prod['vat_rate'];
        $prod['merkez_qty']        = round((float) $prod['merkez_qty'], 3);
        $prod['osb_qty']           = round((float) $prod['osb_qty'], 3);
        $prod['total_qty']         = round((float) $prod['total_qty'], 3);
    }
    unset($prod);

    jsonResponse([
        'success'     => true,
        'synced_at'   => date('c'),
        'accounts'    => $accounts,
        'products'    => $products,
    ]);
}

// ============================================================================
// 3. ÇEVRİMDIŞI SİPARİŞ SENKRONİZASYONU (POST)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input');
    $payload = json_decode((string) $rawBody, true);

    if (!is_array($payload)) {
        jsonResponse(['success' => false, 'message' => 'Geçersiz JSON gövdesi.'], 400);
    }

    // Tek sipariş veya { orders: [...] } toplu dizi destekle
    $orderList = isset($payload['orders']) && is_array($payload['orders'])
        ? $payload['orders']
        : [$payload];

    $results = [];

    // Ürün sözlüğü (fiyat/KDV doğrulaması için)
    $prodRows   = $pdo->query('SELECT id, sale_unit, sale_price, vat_rate FROM products WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC);
    $productMap = [];
    foreach ($prodRows as $pr) {
        $productMap[(int) $pr['id']] = $pr;
    }

    foreach ($orderList as $ord) {
        $clientUuid = trim((string) ($ord['client_uuid'] ?? ''));
        $customerId = (int) ($ord['customer_id'] ?? 0);
        $genDisc    = (float) ($ord['general_discount_rate'] ?? 0);
        $notes      = trim((string) ($ord['notes'] ?? ''));
        $items      = $ord['items'] ?? [];

        if ($clientUuid === '' || $customerId < 1 || !is_array($items) || empty($items)) {
            $results[] = [
                'client_uuid' => $clientUuid,
                'status'      => 'error',
                'message'     => 'Eksik sipariş alanı (client_uuid, customer_id veya items boş).',
            ];
            continue;
        }

        // ── IDEMPOTENCY KONTROLÜ (client_uuid) ─────────────────────────────
        $dupStmt = $pdo->prepare('SELECT id, order_no, status FROM orders WHERE client_uuid = ? LIMIT 1');
        $dupStmt->execute([$clientUuid]);
        $existingOrder = $dupStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingOrder) {
            $results[] = [
                'client_uuid'  => $clientUuid,
                'status'       => 'already_synced',
                'order_id'     => (int) $existingOrder['id'],
                'order_no'     => $existingOrder['order_no'],
                'order_status' => $existingOrder['status'],
                'message'      => 'Bu sipariş daha önce senkronize edilmiş; mükerrer kayıt önlendi.',
            ];
            continue;
        }

        // Müşteri ve bakiye/risk bilgisi
        $custStmt = $pdo->prepare(
            "SELECT a.id, a.name, a.risk_limit, a.is_credit_blocked,
                    COALESCE(SUM(tx.debit - tx.credit), 0) AS current_balance
             FROM accounts a
             LEFT JOIN account_transactions tx ON tx.account_id = a.id
             WHERE a.id = ? AND a.is_active = 1
             GROUP BY a.id"
        );
        $custStmt->execute([$customerId]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            $results[] = [
                'client_uuid' => $clientUuid,
                'status'      => 'error',
                'message'     => 'Müşteri bulunamadı.',
            ];
            continue;
        }

        $cleanItems = [];
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $qty = (float) ($it['quantity'] ?? 0);
            if ($pid < 1 || $qty <= 0 || !isset($productMap[$pid])) {
                continue;
            }
            $prod = $productMap[$pid];
            $cleanItems[] = [
                'product_id'    => $pid,
                'unit_used'     => trim((string) ($it['unit_used'] ?? $prod['sale_unit'])) ?: $prod['sale_unit'],
                'quantity'      => $qty,
                'unit_price'    => isset($it['unit_price']) ? (float) $it['unit_price'] : (float) $prod['sale_price'],
                'discount_rate' => (float) ($it['discount_rate'] ?? 0),
                'vat_rate'      => (int) $prod['vat_rate'],
            ];
        }

        if (empty($cleanItems)) {
            $results[] = [
                'client_uuid' => $clientUuid,
                'status'      => 'error',
                'message'     => 'Geçerli sipariş kalemi bulunamadı.',
            ];
            continue;
        }

        $calc         = calculateDocumentTotals($cleanItems, $genDisc);
        $currentBal   = (float) $customer['current_balance'];
        $riskLimit    = $customer['risk_limit'] !== null ? (float) $customer['risk_limit'] : null;
        $isBlocked    = (int) $customer['is_credit_blocked'] === 1;
        $projectedBal = $currentBal + $calc['grand_total'];

        $needsApproval = false;
        $approvalNotes = [];
        if ($isBlocked) {
            $needsApproval   = true;
            $approvalNotes[] = 'Cari hesap blokeli durumda';
        }
        if ($riskLimit !== null && $projectedBal > $riskLimit) {
            $needsApproval   = true;
            $approvalNotes[] = sprintf('Risk limiti aşımı (Limit: %.2f, Yeni Bakiye: %.2f)', $riskLimit, $projectedBal);
        }

        $orderStatus  = $needsApproval ? 'pending_approval' : 'approved';
        $approvalNote = !empty($approvalNotes) ? implode(' | ', $approvalNotes) : null;
        $orderNo      = generateDocumentNo($pdo, 'orders', 'order_no', 'MOB');

        try {
            $pdo->beginTransaction();

            $insOrd = $pdo->prepare(
                'INSERT INTO orders
                 (order_no, client_uuid, customer_id, sales_rep_id, order_date, status,
                  approval_note, approved_by, approved_at, subtotal, line_discount_total,
                  general_discount_rate, general_discount_amount, vat_total, grand_total, notes)
                 VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insOrd->execute([
                $orderNo,
                $clientUuid,
                $customerId,
                $apiUser['id'],
                $orderStatus,
                $approvalNote,
                $needsApproval ? null : $apiUser['id'],
                $needsApproval ? null : date('Y-m-d H:i:s'),
                $calc['subtotal'],
                $calc['line_discount_total'],
                $calc['general_discount_rate'],
                $calc['general_discount_amount'],
                $calc['vat_total'],
                $calc['grand_total'],
                $notes !== '' ? $notes : 'Mobil saha satış siparişi',
            ]);
            $orderId = (int) $pdo->lastInsertId();

            $insItem = $pdo->prepare(
                'INSERT INTO order_items
                 (order_id, product_id, unit_used, quantity, shipped_quantity, unit_price,
                  discount_rate, discount_amount, vat_rate, vat_amount, line_total)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($calc['lines'] as $line) {
                $insItem->execute([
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
                'channel'     => 'mobile_api',
                'client_uuid' => $clientUuid,
                'order_no'    => $orderNo,
                'grand_total' => $calc['grand_total'],
                'status'      => $orderStatus,
            ]);

            $pdo->commit();

            $results[] = [
                'client_uuid'  => $clientUuid,
                'status'       => 'synced',
                'order_id'     => $orderId,
                'order_no'     => $orderNo,
                'order_status' => $orderStatus,
                'grand_total'  => $calc['grand_total'],
                'message'      => $needsApproval
                    ? 'Sipariş kaydedildi ve risk/bloke nedeniyle Patron Onayına gönderildi.'
                    : 'Sipariş başarıyla senkronize edildi ve onaylandı.',
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $results[] = [
                'client_uuid' => $clientUuid,
                'status'      => 'error',
                'message'     => 'Veritabanı hatası: ' . $e->getMessage(),
            ];
        }
    }

    jsonResponse([
        'success' => true,
        'results' => $results,
    ]);
}

jsonResponse(['success' => false, 'message' => 'Desteklenmeyen istek yöntemi.'], 405);
