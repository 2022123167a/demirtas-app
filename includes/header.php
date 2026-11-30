<?php
/**
 * includes/header.php — Ortak Üst Menü (Navbar) ve Sayfa Başlığı
 *
 * Rol bazlı menü görünürlüğü uygular; her rol yalnızca yetkili olduğu menü öğelerini görür.
 */

declare(strict_types=1);

$currentUser = currentUser();
$currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$pageTitle   = $pageTitle ?? 'Demirtaş ERP';
$flashes     = getFlashes();

// Patron menüsü için bekleyen "Yeni" demo talep sayısı
$newDemoRequestCount = 0;
if (hasRole(['patron']) && isset($pdo) && $pdo instanceof PDO) {
    try {
        $newDemoRequestCount = (int) $pdo->query("SELECT COUNT(*) FROM demo_requests WHERE durum = 'Yeni'")->fetchColumn();
    } catch (Throwable) {
        try {
            // Eski tabloda durum sütunu henüz eklenmediyse toplam kayıt sayısını göster
            $newDemoRequestCount = (int) $pdo->query('SELECT COUNT(*) FROM demo_requests')->fetchColumn();
        } catch (Throwable) {
            $newDemoRequestCount = 0;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — Demirtaş Yapı Market ERP</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --brand-primary: #1a3c6e;
            --brand-secondary: #2563a8;
            --brand-accent: #e35d1b;
        }
        body {
            background-color: #f4f6fb;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .erp-navbar {
            background: linear-gradient(135deg, var(--brand-primary) 0%, var(--brand-secondary) 100%);
            box-shadow: 0 2px 12px rgba(26, 60, 110, 0.2);
            padding-top: 0.45rem;
            padding-bottom: 0.45rem;
        }
        .erp-navbar .navbar-brand {
            font-weight: 700;
            font-size: 1.08rem;
            letter-spacing: 0.2px;
            white-space: nowrap;
            margin-right: 0.75rem;
            flex-shrink: 0;
        }
        .erp-navbar .nav-link {
            color: rgba(255, 255, 255, 0.88);
            font-weight: 500;
            font-size: 0.86rem;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            border-radius: 0.375rem;
            padding: 0.38rem 0.52rem;
            transition: background-color 0.15s, color 0.15s;
        }
        .erp-navbar .nav-link:hover,
        .erp-navbar .nav-link.active {
            color: #fff;
            background-color: rgba(255, 255, 255, 0.16);
        }
        .erp-navbar .erp-user-box {
            flex-shrink: 0;
            white-space: nowrap;
        }
        .card-erp {
            border: none;
            border-radius: 0.65rem;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.06);
        }
        .table-erp th {
            background-color: #1a3c6e;
            color: #fff;
            font-weight: 600;
            font-size: 0.85rem;
            white-space: nowrap;
        }
        main.erp-main {
            flex: 1 0 auto;
        }
        @media print {
            .no-print, .erp-navbar, footer {
                display: none !important;
            }
            body {
                background-color: #fff !important;
            }
            .card-erp {
                box-shadow: none !important;
                border: 1px solid #dee2e6 !important;
            }
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-xl navbar-dark erp-navbar mb-4 no-print">
    <div class="container-fluid px-3">
        <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
            <i class="bi bi-building-fill-gear fs-5 text-warning"></i>
            <span>Demirtaş ERP</span>
        </a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#erpNavbarNav"
                aria-controls="erpNavbarNav" aria-expanded="false" aria-label="Menüyü Aç">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="erpNavbarNav">
            <ul class="navbar-nav me-auto mb-2 mb-xl-0 align-items-xl-center">
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'index.php' ? 'active' : '' ?>" href="index.php">
                        <i class="bi bi-speedometer2 me-1"></i>Kontrol Paneli
                    </a>
                </li>

                <?php if (hasRole(['patron', 'muhasebe', 'satisci'])): ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= in_array($currentPage, ['cariler.php', 'cari_detay.php', 'yaslandirma.php'], true) ? 'active' : '' ?>"
                       href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-people-fill me-1"></i>Cari &amp; Finans
                    </a>
                    <ul class="dropdown-menu shadow-sm border-0">
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'cariler.php' ? 'active' : '' ?>" href="cariler.php">
                                <i class="bi bi-person-lines-fill me-2"></i>Cari Hesaplar
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'yaslandirma.php' ? 'active' : '' ?>" href="yaslandirma.php">
                                <i class="bi bi-clock-history me-2"></i>Cari Yaşlandırma Raporu
                            </a>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>

                <?php if (hasRole(['patron', 'muhasebe', 'depo', 'satisci'])): ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= in_array($currentPage, ['stoklar.php', 'depo_transfer.php', 'stok_gecmisi.php'], true) ? 'active' : '' ?>"
                       href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-boxes me-1"></i>Stok &amp; Depo
                    </a>
                    <ul class="dropdown-menu shadow-sm border-0">
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'stoklar.php' ? 'active' : '' ?>" href="stoklar.php">
                                <i class="bi bi-box-seam me-2"></i>Anlık Stok Durumu
                            </a>
                        </li>
                        <?php if (hasRole(['patron', 'depo'])): ?>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'depo_transfer.php' ? 'active' : '' ?>" href="depo_transfer.php">
                                <i class="bi bi-arrow-left-right me-2"></i>Depolar Arası Transfer
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (hasRole(['patron', 'muhasebe', 'depo'])): ?>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'stok_gecmisi.php' ? 'active' : '' ?>" href="stok_gecmisi.php">
                                <i class="bi bi-calendar-check me-2"></i>Stok Hareket Geçmişi
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <?php if (hasRole(['patron', 'muhasebe', 'depo', 'satisci'])): ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle <?= in_array($currentPage, ['siparisler.php', 'siparis_yeni.php', 'irsaliye_olustur.php', 'faturalar.php', 'fatura_olustur.php', 'tahsilatlar.php'], true) ? 'active' : '' ?>"
                       href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-cart-check-fill me-1"></i>Satış &amp; Finans
                    </a>
                    <ul class="dropdown-menu shadow-sm border-0">
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'siparisler.php' ? 'active' : '' ?>" href="siparisler.php">
                                <i class="bi bi-list-ul me-2"></i>Siparişler
                            </a>
                        </li>
                        <?php if (hasRole(['patron', 'muhasebe', 'satisci'])): ?>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'siparis_yeni.php' ? 'active' : '' ?>" href="siparis_yeni.php">
                                <i class="bi bi-cart-plus me-2"></i>Yeni Sipariş
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'faturalar.php' ? 'active' : '' ?>" href="faturalar.php">
                                <i class="bi bi-receipt-cutoff me-2"></i>Faturalar (UBL-TR XML)
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if (hasRole(['patron', 'muhasebe'])): ?>
                        <li>
                            <a class="dropdown-item <?= $currentPage === 'tahsilatlar.php' ? 'active' : '' ?>" href="tahsilatlar.php">
                                <i class="bi bi-cash-coin me-2"></i>Tahsilat &amp; Çek Takibi
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <?php if (hasRole(['patron'])): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'patron_paneli.php' ? 'active' : '' ?>" href="patron_paneli.php">
                        <i class="bi bi-graph-up-arrow me-1"></i>Patron Paneli
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link d-inline-flex align-items-center <?= $currentPage === 'demo_talepleri.php' ? 'active' : '' ?>" href="demo_talepleri.php">
                        <i class="bi bi-envelope-paper-fill me-1"></i>Demo Talepleri
                        <?php if ($newDemoRequestCount > 0): ?>
                            <span class="badge rounded-pill bg-danger ms-1" style="font-size: 0.68rem;">
                                <?= $newDemoRequestCount ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'ai_asistan.php' ? 'active' : '' ?>" href="ai_asistan.php">
                        <i class="bi bi-stars text-warning me-1"></i>YZ Asistanı
                    </a>
                </li>
                <?php endif; ?>

                <?php if (hasRole(['patron', 'muhasebe'])): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $currentPage === 'migration_report.php' ? 'active' : '' ?>" href="migration_report.php">
                        <i class="bi bi-database-check me-1"></i>Aktarım Raporu
                    </a>
                </li>
                <?php endif; ?>
            </ul>

            <?php if ($currentUser !== null): ?>
            <div class="d-flex align-items-center gap-2 text-white ms-xl-2 erp-user-box">
                <div class="text-end lh-sm d-none d-xl-block">
                    <div class="fw-semibold" style="font-size: 0.82rem;"><?= e($currentUser['full_name']) ?></div>
                    <span class="badge bg-light text-primary" style="font-size: 0.68rem;">
                        <?= e(roleLabel($currentUser['role'])) ?>
                    </span>
                </div>
                <a href="logout.php" class="btn btn-outline-light btn-sm text-nowrap px-2 py-1"
                   onclick="return confirm('Oturumu kapatmak istediğinize emin misiniz?')">
                    <i class="bi bi-box-arrow-right me-1"></i>Çıkış
                </a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</nav>

<main class="erp-main container-fluid px-3 px-lg-4 mb-5">
    <?php foreach ($flashes as $flash): ?>
        <?php
        $alertClass = match ($flash['type']) {
            'success' => 'alert-success',
            'danger', 'error' => 'alert-danger',
            'warning' => 'alert-warning',
            default   => 'alert-info',
        };
        ?>
        <div class="alert <?= $alertClass ?> alert-dismissible fade show shadow-sm no-print" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Kapat"></button>
        </div>
    <?php endforeach; ?>
