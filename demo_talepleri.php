<?php
/**
 * demo_talepleri.php — Tanıtım Sitesi Demo Talepleri Yönetim Ekranı (Yalnızca Patron)
 *
 * `landing/index.html` üzerinden `api/demo_request.php` ucuna gelen demo taleplerini
 * listeler, durumlarını tek tıkla günceller ve değişiklikleri audit_logs'a kaydeder.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

// Yalnızca patron rolüne izin ver (diğer roller sunucu tarafında HTTP 403 ile engellenir)
requireRole(['patron']);

/** @var PDO $pdo */
$pageTitle = 'Demo Talepleri';

const VALID_DEMO_STATUSES = [
    'Yeni',
    'Arandı',
    'Demo Yapıldı',
    'Satışa Döndü',
];

/**
 * demo_requests tablosunun ve durum sütununun varlığını güvenli biçimde sağlar.
 */
function ensureDemoRequestsTable(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS demo_requests (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ad_soyad VARCHAR(120) NOT NULL,
            firma_adi VARCHAR(180) NOT NULL,
            telefon VARCHAR(40) NOT NULL,
            eposta VARCHAR(150) DEFAULT NULL,
            kullanici_sayisi VARCHAR(40) DEFAULT NULL,
            il VARCHAR(60) DEFAULT NULL,
            paket VARCHAR(60) DEFAULT NULL,
            durum VARCHAR(30) NOT NULL DEFAULT 'Yeni',
            ip_adresi VARCHAR(45) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Önceki sürümde durum sütunu olmadan oluşturulmuş tablo varsa ekle
    $col = $pdo->query("SHOW COLUMNS FROM demo_requests LIKE 'durum'")->fetch(PDO::FETCH_ASSOC);
    if (!$col) {
        $pdo->exec("ALTER TABLE demo_requests ADD COLUMN durum VARCHAR(30) NOT NULL DEFAULT 'Yeni' AFTER paket");
    }
}

ensureDemoRequestsTable($pdo);

// ── Durum Güncelleme (POST + CSRF + Audit Log) ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);
    $newStatus = trim((string) ($_POST['durum'] ?? ''));
    $filter    = trim((string) ($_POST['current_filter'] ?? ''));

    if (!$requestId || $requestId < 1 || !in_array($newStatus, VALID_DEMO_STATUSES, true)) {
        setFlash('danger', 'Geçersiz talep numarası veya durum değeri.');
    } else {
        $curStmt = $pdo->prepare('SELECT id, ad_soyad, firma_adi, durum FROM demo_requests WHERE id = ? LIMIT 1');
        $curStmt->execute([$requestId]);
        $existing = $curStmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            setFlash('danger', "Talep #{$requestId} bulunamadı.");
        } elseif ($existing['durum'] === $newStatus) {
            setFlash('info', "Talep #{$requestId} zaten \"{$newStatus}\" durumunda.");
        } else {
            $upd = $pdo->prepare('UPDATE demo_requests SET durum = ? WHERE id = ?');
            $upd->execute([$newStatus, $requestId]);

            logAudit(
                $pdo,
                'update',
                'demo_requests',
                $requestId,
                ['durum' => $existing['durum']],
                [
                    'durum'     => $newStatus,
                    'firma_adi' => $existing['firma_adi'],
                    'ad_soyad'  => $existing['ad_soyad'],
                ]
            );

            setFlash(
                'success',
                "Talep #{$requestId} ({$existing['firma_adi']}) durumu \"{$existing['durum']}\" → \"{$newStatus}\" olarak güncellendi."
            );
        }
    }

    $redirectUrl = 'demo_talepleri.php';
    if ($filter !== '' && in_array($filter, VALID_DEMO_STATUSES, true)) {
        $redirectUrl .= '?durum=' . urlencode($filter);
    }
    header('Location: ' . $redirectUrl);
    exit;
}

// ── Filtre ve Listeleme ─────────────────────────────────────────────────────
$filterStatus = trim((string) ($_GET['durum'] ?? ''));
if ($filterStatus !== '' && !in_array($filterStatus, VALID_DEMO_STATUSES, true)) {
    $filterStatus = '';
}

// Durum bazlı sayımlar
$counts = [
    'Tümü'         => 0,
    'Yeni'         => 0,
    'Arandı'       => 0,
    'Demo Yapıldı' => 0,
    'Satışa Döndü' => 0,
];
$cntRows = $pdo->query('SELECT durum, COUNT(*) AS adet FROM demo_requests GROUP BY durum')->fetchAll(PDO::FETCH_ASSOC);
foreach ($cntRows as $r) {
    $st  = (string) ($r['durum'] ?? 'Yeni');
    $qty = (int) ($r['adet'] ?? 0);
    $counts['Tümü'] += $qty;
    if (array_key_exists($st, $counts)) {
        $counts[$st] = $qty;
    }
}

if ($filterStatus !== '') {
    $listStmt = $pdo->prepare('SELECT * FROM demo_requests WHERE durum = ? ORDER BY id DESC');
    $listStmt->execute([$filterStatus]);
    $requests = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $requests = $pdo->query('SELECT * FROM demo_requests ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
}

function demoStatusBadgeClass(string $status): string
{
    return match ($status) {
        'Yeni'         => 'bg-danger',
        'Arandı'       => 'bg-warning text-dark',
        'Demo Yapıldı' => 'bg-info text-dark',
        'Satışa Döndü' => 'bg-success',
        default        => 'bg-secondary',
    };
}

function demoStatusBtnClass(string $status, bool $isActive): string
{
    if ($isActive) {
        return match ($status) {
            'Yeni'         => 'btn-danger',
            'Arandı'       => 'btn-warning text-dark',
            'Demo Yapıldı' => 'btn-info text-dark',
            'Satışa Döndü' => 'btn-success',
            default        => 'btn-secondary',
        };
    }
    return match ($status) {
        'Yeni'         => 'btn-outline-danger',
        'Arandı'       => 'btn-outline-warning text-dark',
        'Demo Yapıldı' => 'btn-outline-info text-dark',
        'Satışa Döndü' => 'btn-outline-success',
        default        => 'btn-outline-secondary',
    };
}

$csrfToken = generateCsrfToken();
require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h3 class="fw-bold mb-0">
            <i class="bi bi-envelope-paper-fill text-primary me-2"></i>Tanıtım Sitesi Demo Talepleri
        </h3>
        <small class="text-muted">Landing sayfasından gelen potansiyel müşteri (lead) kayıtları ve tek tık durum takibi</small>
    </div>
    <div class="d-flex gap-2">
        <a href="landing/" target="_blank" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-box-arrow-up-right me-1"></i>Tanıtım Sayfasını Aç
        </a>
        <a href="patron_paneli.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Patron Paneli
        </a>
    </div>
</div>

<!-- Durum Özeti Kartları -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md">
        <a href="demo_talepleri.php" class="text-decoration-none">
            <div class="card card-erp h-100 <?= $filterStatus === '' ? 'border border-2 border-primary' : '' ?>">
                <div class="card-body py-3 text-center">
                    <div class="small text-muted">Toplam Talep</div>
                    <div class="fs-3 fw-bold text-primary"><?= number_format($counts['Tümü'], 0, ',', '.') ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md">
        <a href="demo_talepleri.php?durum=<?= urlencode('Yeni') ?>" class="text-decoration-none">
            <div class="card card-erp h-100 <?= $filterStatus === 'Yeni' ? 'border border-2 border-danger' : '' ?>">
                <div class="card-body py-3 text-center">
                    <div class="small text-muted">Yeni (Bekleyen)</div>
                    <div class="fs-3 fw-bold text-danger"><?= number_format($counts['Yeni'], 0, ',', '.') ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md">
        <a href="demo_talepleri.php?durum=<?= urlencode('Arandı') ?>" class="text-decoration-none">
            <div class="card card-erp h-100 <?= $filterStatus === 'Arandı' ? 'border border-2 border-warning' : '' ?>">
                <div class="card-body py-3 text-center">
                    <div class="small text-muted">Arandı</div>
                    <div class="fs-3 fw-bold text-warning"><?= number_format($counts['Arandı'], 0, ',', '.') ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md">
        <a href="demo_talepleri.php?durum=<?= urlencode('Demo Yapıldı') ?>" class="text-decoration-none">
            <div class="card card-erp h-100 <?= $filterStatus === 'Demo Yapıldı' ? 'border border-2 border-info' : '' ?>">
                <div class="card-body py-3 text-center">
                    <div class="small text-muted">Demo Yapıldı</div>
                    <div class="fs-3 fw-bold text-info"><?= number_format($counts['Demo Yapıldı'], 0, ',', '.') ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md">
        <a href="demo_talepleri.php?durum=<?= urlencode('Satışa Döndü') ?>" class="text-decoration-none">
            <div class="card card-erp h-100 <?= $filterStatus === 'Satışa Döndü' ? 'border border-2 border-success' : '' ?>">
                <div class="card-body py-3 text-center">
                    <div class="small text-muted">Satışa Döndü</div>
                    <div class="fs-3 fw-bold text-success"><?= number_format($counts['Satışa Döndü'], 0, ',', '.') ?></div>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- Talep Tablosu -->
<div class="card card-erp">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0 fw-bold text-primary">
            <i class="bi bi-list-ul me-1"></i>
            Demo Talep Listesi
            <?php if ($filterStatus !== ''): ?>
                <span class="badge <?= demoStatusBadgeClass($filterStatus) ?> ms-1"><?= e($filterStatus) ?></span>
            <?php endif; ?>
        </h6>
        <div class="d-flex align-items-center gap-2">
            <span class="small text-muted">Toplam <?= count($requests) ?> kayıt gösteriliyor</span>
            <?php if ($filterStatus !== ''): ?>
                <a href="demo_talepleri.php" class="btn btn-outline-secondary btn-sm py-0">Filtreyi Temizle</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="table-responsive">
        <?php if (empty($requests)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                Henüz kayıtlı demo talebi bulunmuyor.
                <div class="mt-2">
                    <a href="landing/#demo" target="_blank" class="btn btn-sm btn-primary">
                        Tanıtım Sayfasından Test Talebi Oluştur
                    </a>
                </div>
            </div>
        <?php else: ?>
            <table class="table table-hover table-erp table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Talep No</th>
                        <th>Tarih</th>
                        <th>Ad Soyad</th>
                        <th>Firma Ünvanı</th>
                        <th>Telefon</th>
                        <th>E-posta</th>
                        <th>İl</th>
                        <th>Paket</th>
                        <th>Kullanıcı</th>
                        <th>Durum</th>
                        <th style="min-width: 290px;">Hızlı Durum Güncelle</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $row): ?>
                        <?php
                        $id     = (int) $row['id'];
                        $status = (string) ($row['durum'] ?? 'Yeni');
                        $dateStr = '—';
                        if (!empty($row['created_at'])) {
                            try {
                                $dateStr = (new DateTimeImmutable((string) $row['created_at']))->format('d.m.Y H:i');
                            } catch (Exception) {
                                $dateStr = (string) $row['created_at'];
                            }
                        }
                        ?>
                        <tr>
                            <td class="fw-bold font-monospace text-primary">#<?= $id ?></td>
                            <td class="small text-nowrap text-muted"><?= e($dateStr) ?></td>
                            <td class="fw-semibold"><?= e($row['ad_soyad']) ?></td>
                            <td><?= e($row['firma_adi']) ?></td>
                            <td class="text-nowrap">
                                <a href="tel:<?= e($row['telefon']) ?>" class="text-decoration-none">
                                    <i class="bi bi-telephone me-1 text-success"></i><?= e($row['telefon']) ?>
                                </a>
                            </td>
                            <td class="small">
                                <?php if (!empty($row['eposta'])): ?>
                                    <a href="mailto:<?= e($row['eposta']) ?>" class="text-decoration-none"><?= e($row['eposta']) ?></a>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="small"><?= e($row['il'] ?: '—') ?></td>
                            <td class="small">
                                <span class="badge bg-light text-dark border"><?= e($row['paket'] ?: '—') ?></span>
                            </td>
                            <td class="small text-nowrap"><?= e($row['kullanici_sayisi'] ?: '—') ?></td>
                            <td>
                                <span class="badge <?= demoStatusBadgeClass($status) ?>"><?= e($status) ?></span>
                            </td>
                            <td>
                                <form method="post" class="d-flex flex-wrap gap-1">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="request_id" value="<?= $id ?>">
                                    <input type="hidden" name="current_filter" value="<?= e($filterStatus) ?>">
                                    <?php foreach (VALID_DEMO_STATUSES as $stOption): ?>
                                        <?php $isCurrent = ($status === $stOption); ?>
                                        <button type="submit"
                                                name="durum"
                                                value="<?= e($stOption) ?>"
                                                class="btn btn-sm py-0 px-2 <?= demoStatusBtnClass($stOption, $isCurrent) ?>"
                                                style="font-size: 0.74rem;"
                                                <?= $isCurrent ? 'disabled' : '' ?>>
                                            <?= e($stOption) ?>
                                        </button>
                                    <?php endforeach; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
