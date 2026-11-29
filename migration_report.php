<?php
/**
 * migration_report.php — Demirtaş ERP Veri Aktarım Raporu
 *
 * migration_runs ve migration_logs tablolarından veri okuyarak
 * Bootstrap 5 ile Türkçe, şık ve yazdırılabilir bir rapor ekranı sunar.
 *
 * URL: migration_report.php?run_id=<ID>
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

/** @var PDO $pdo */

// ── Parametre doğrulama ─────────────────────────────────────────────────────
$runId = filter_input(INPUT_GET, 'run_id', FILTER_VALIDATE_INT);
if (!$runId || $runId < 1) {
    // Son çalıştırmayı göster
    $lastRun = $pdo->query("SELECT id FROM migration_runs ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($lastRun) {
        header('Location: migration_report.php?run_id=' . $lastRun);
        exit;
    }
    die('<div style="font-family:sans-serif;padding:40px;color:#dc3545;">
         <h2>Aktarım kaydı bulunamadı.</h2>
         <p>Önce <a href="import.php">import.php</a> dosyasını çalıştırın.</p>
         </div>');
}

// ── Çalıştırma özeti ────────────────────────────────────────────────────────
$run = $pdo->prepare(
    "SELECT * FROM migration_runs WHERE id = ?"
);
$run->execute([$runId]);
$run = $run->fetch(PDO::FETCH_ASSOC);

if (!$run) {
    die('<div style="font-family:sans-serif;padding:40px;color:#dc3545;">
         <h2>Belirtilen aktarım kaydı (ID: ' . htmlspecialchars((string)$runId) . ') bulunamadı.</h2>
         </div>');
}

// ── Filtreler ───────────────────────────────────────────────────────────────
$filterSheet  = trim($_GET['sheet']  ?? '');
$filterStatus = trim($_GET['status'] ?? '');
$search       = trim($_GET['q']      ?? '');
$csvExport    = isset($_GET['export_csv']);

// ── Kayıtları çek ───────────────────────────────────────────────────────────
$whereClauses = ["run_id = :rid"];
$params       = [':rid' => $runId];

if ($filterSheet !== '') {
    $whereClauses[] = "sheet_name = :sheet";
    $params[':sheet'] = $filterSheet;
}
if ($filterStatus !== '') {
    $whereClauses[] = "status = :status";
    $params[':status'] = $filterStatus;
}
if ($search !== '') {
    $whereClauses[] = "(record_key LIKE :q OR reason LIKE :q2)";
    $params[':q']  = '%' . $search . '%';
    $params[':q2'] = '%' . $search . '%';
}

$whereSQL = implode(' AND ', $whereClauses);

$logs = $pdo->prepare(
    "SELECT id, sheet_name, excel_row_num, record_key, status, reason, created_at
     FROM migration_logs
     WHERE $whereSQL
     ORDER BY sheet_name, excel_row_num ASC"
);
$logs->execute($params);
$logs = $logs->fetchAll(PDO::FETCH_ASSOC);

// ── Özet sayımları (filtresiz) ──────────────────────────────────────────────
$summary = $pdo->prepare(
    "SELECT
        SUM(1) AS toplam,
        SUM(status = 'imported') AS basarili,
        SUM(status = 'fixed') AS duzeltilen,
        SUM(status = 'rejected') AS reddedilen
     FROM migration_logs WHERE run_id = ?"
);
$summary->execute([$runId]);
$summary = $summary->fetch(PDO::FETCH_ASSOC);

// ── Tüm çalıştırmalar (dropdown için) ──────────────────────────────────────
$allRuns = $pdo->query(
    "SELECT id, started_at, total_rows, imported_count, fixed_count, rejected_count
     FROM migration_runs ORDER BY id DESC LIMIT 20"
)->fetchAll(PDO::FETCH_ASSOC);

// ── CSV İndir ───────────────────────────────────────────────────────────────
if ($csvExport) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="aktarim_raporu_run' . $runId . '.csv"');
    // UTF-8 BOM (Excel uyumluluğu için)
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Satır No', 'Kayıt Türü', 'Stok/Cari Kodu — Ad', 'Durum', 'Açıklama', 'Zaman'], ',');
    foreach ($logs as $log) {
        fputcsv($out, [
            $log['excel_row_num'],
            $log['sheet_name'],
            $log['record_key'],
            $log['status'],
            $log['reason'],
            $log['created_at'],
        ], ',');
    }
    fclose($out);
    exit;
}

// ── Durum etiketi yardımcıları ──────────────────────────────────────────────
function statusBadge(string $status): string
{
    return match ($status) {
        'imported' => '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Aktarıldı</span>',
        'fixed'    => '<span class="badge bg-warning text-dark"><i class="bi bi-wrench me-1"></i>Düzeltildi</span>',
        'rejected' => '<span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Reddedildi</span>',
        default    => '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>',
    };
}

function sheetBadge(string $sheet): string
{
    return match (strtolower($sheet)) {
        'cariler' => '<span class="badge bg-primary"><i class="bi bi-people me-1"></i>Cari</span>',
        'ürünler' => '<span class="badge bg-info text-dark"><i class="bi bi-box me-1"></i>Ürün</span>',
        default   => '<span class="badge bg-secondary">' . htmlspecialchars($sheet) . '</span>',
    };
}

function fmt(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmtDate(?string $d): string
{
    if (!$d) return '—';
    try {
        return (new DateTimeImmutable($d))->format('d.m.Y H:i');
    } catch (Exception) {
        return $d;
    }
}

$totalSec = 0;
if ($run['finished_at'] && $run['started_at']) {
    try {
        $s = new DateTimeImmutable($run['started_at']);
        $e = new DateTimeImmutable($run['finished_at']);
        $totalSec = $e->getTimestamp() - $s->getTimestamp();
    } catch (Exception) {}
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Veri Aktarım Raporu #<?= $runId ?> — Demirtaş ERP</title>

    <!-- Bootstrap 5.3 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        :root {
            --brand-blue: #1a3c6e;
            --brand-orange: #e35d1b;
        }

        body {
            font-family: 'Segoe UI', system-ui, sans-serif;
            background: #f4f6fb;
            font-size: .91rem;
        }

        /* Üst başlık */
        .page-header {
            background: linear-gradient(135deg, var(--brand-blue) 0%, #2563a8 100%);
            color: #fff;
            padding: 1.4rem 1.5rem 1.2rem;
            border-radius: 0 0 .75rem .75rem;
            box-shadow: 0 4px 18px rgba(26,60,110,.25);
        }

        .page-header .logo-text {
            font-size: 1.35rem;
            font-weight: 700;
            letter-spacing: .4px;
        }

        .page-header small {
            font-size: .82rem;
            opacity: .82;
        }

        /* Özet kartları */
        .stat-card {
            border: none;
            border-radius: .6rem;
            box-shadow: 0 2px 10px rgba(0,0,0,.08);
            transition: transform .15s;
        }

        .stat-card:hover { transform: translateY(-2px); }

        .stat-card .display-5 {
            font-weight: 700;
            font-size: 2.4rem;
        }

        /* Tablo */
        .report-table th {
            background: #1a3c6e;
            color: #fff;
            white-space: nowrap;
            font-size: .82rem;
            font-weight: 600;
        }

        .report-table td {
            vertical-align: middle;
            font-size: .84rem;
        }

        .report-table tbody tr:hover {
            background: #f0f4ff;
        }

        .reason-cell {
            max-width: 360px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Yazdırma stilleri */
        @media print {
            .no-print, .no-print * { display: none !important; }
            body { background: #fff; font-size: .78rem; }
            .page-header { border-radius: 0; box-shadow: none; }
            .stat-card { box-shadow: none; border: 1px solid #dee2e6 !important; }
            .report-table th { background: #1a3c6e !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .report-table { font-size: .75rem; }
            table { page-break-inside: auto; }
            tr { page-break-inside: avoid; }
            @page { margin: 1.2cm; }
        }
    </style>
</head>
<body>

<!-- ══════════════════════════════════════════════
     Üst Başlık
══════════════════════════════════════════════ -->
<header class="page-header mb-4 no-print">
    <div class="container-fluid">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div>
                <div class="logo-text">
                    <i class="bi bi-database-up me-2"></i>Demirtaş ERP — Veri Aktarım Raporu
                </div>
                <small>Çalıştırma #<?= $runId ?> &nbsp;|&nbsp; <?= fmt($run['file_name']) ?>
                    &nbsp;|&nbsp; Başlangıç: <?= fmtDate($run['started_at']) ?>
                    &nbsp;|&nbsp; Bitiş: <?= fmtDate($run['finished_at']) ?>
                    <?php if ($totalSec > 0): ?>
                        &nbsp;|&nbsp; Süre: <?= $totalSec ?>s
                    <?php endif; ?>
                </small>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <!-- Çalıştırma Seçici -->
                <form method="get" class="d-flex align-items-center gap-1">
                    <select name="run_id" class="form-select form-select-sm" onchange="this.form.submit()" style="max-width:230px;">
                        <?php foreach ($allRuns as $r): ?>
                            <option value="<?= $r['id'] ?>" <?= (int)$r['id'] === $runId ? 'selected' : '' ?>>
                                #<?= $r['id'] ?> — <?= fmtDate($r['started_at']) ?>
                                (<?= $r['total_rows'] ?> satır)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <!-- CSV İndir -->
                <a href="?run_id=<?= $runId ?>&sheet=<?= urlencode($filterSheet) ?>&status=<?= urlencode($filterStatus) ?>&q=<?= urlencode($search) ?>&export_csv=1"
                   class="btn btn-success btn-sm">
                    <i class="bi bi-filetype-csv me-1"></i>CSV İndir
                </a>
                <!-- Yazdır / PDF -->
                <button onclick="window.print()" class="btn btn-outline-light btn-sm">
                    <i class="bi bi-printer me-1"></i>Yazdır / PDF
                </button>
                <!-- Tekrar Çalıştır -->
                <a href="import.php" class="btn btn-warning btn-sm"
                   onclick="return confirm('Import.php tekrar çalıştırılsın mı?')">
                    <i class="bi bi-arrow-repeat me-1"></i>Tekrar Aktar
                </a>
            </div>
        </div>
    </div>
</header>

<!-- Yazdırma başlığı (ekranda gizli) -->
<div class="d-none d-print-block mb-3 px-3">
    <h4 class="mb-0">Demirtaş Yapı Market — Veri Aktarım Raporu</h4>
    <small>Çalıştırma #<?= $runId ?> &nbsp;|&nbsp; <?= fmtDate($run['started_at']) ?> – <?= fmtDate($run['finished_at']) ?></small>
    <hr>
</div>

<div class="container-fluid px-4">

    <!-- ══════════════════════════════════════════════
         Özet Kartları
    ══════════════════════════════════════════════ -->
    <div class="row g-3 mb-4">
        <!-- Toplam -->
        <div class="col-6 col-md-3">
            <div class="card stat-card text-center py-3 border-start border-4 border-secondary">
                <div class="card-body p-2">
                    <div class="display-5 text-secondary"><?= number_format((int)($summary['toplam'] ?? 0)) ?></div>
                    <div class="text-muted mt-1"><i class="bi bi-list-ol me-1"></i>Toplam Satır</div>
                </div>
            </div>
        </div>
        <!-- Başarılı -->
        <div class="col-6 col-md-3">
            <div class="card stat-card text-center py-3 border-start border-4 border-success">
                <div class="card-body p-2">
                    <div class="display-5 text-success"><?= number_format((int)($summary['basarili'] ?? 0)) ?></div>
                    <div class="text-muted mt-1"><i class="bi bi-check-circle me-1 text-success"></i>Başarıyla Aktarıldı</div>
                </div>
            </div>
        </div>
        <!-- Düzeltildi -->
        <div class="col-6 col-md-3">
            <div class="card stat-card text-center py-3 border-start border-4 border-warning">
                <div class="card-body p-2">
                    <div class="display-5 text-warning"><?= number_format((int)($summary['duzeltilen'] ?? 0)) ?></div>
                    <div class="text-muted mt-1"><i class="bi bi-wrench me-1 text-warning"></i>Düzeltilerek Aktarıldı</div>
                </div>
            </div>
        </div>
        <!-- Reddedildi -->
        <div class="col-6 col-md-3">
            <div class="card stat-card text-center py-3 border-start border-4 border-danger">
                <div class="card-body p-2">
                    <div class="display-5 text-danger"><?= number_format((int)($summary['reddedilen'] ?? 0)) ?></div>
                    <div class="text-muted mt-1"><i class="bi bi-x-circle me-1 text-danger"></i>Reddedildi</div>
                </div>
            </div>
        </div>
    </div>

    <!-- İlerleme çubuğu -->
    <?php
    $tot = max(1, (int)($summary['toplam'] ?? 1));
    $pctOk  = round(((int)($summary['basarili']  ?? 0) / $tot) * 100, 1);
    $pctFix = round(((int)($summary['duzeltilen'] ?? 0) / $tot) * 100, 1);
    $pctRej = round(((int)($summary['reddedilen'] ?? 0) / $tot) * 100, 1);
    ?>
    <div class="mb-4 no-print">
        <div class="d-flex justify-content-between small mb-1 text-muted">
            <span>Aktarım başarı oranı</span>
            <span><?= $pctOk + $pctFix ?>%</span>
        </div>
        <div class="progress" style="height:14px; border-radius:.4rem;">
            <div class="progress-bar bg-success" style="width:<?= $pctOk ?>%"
                 title="Başarıyla aktarıldı"><?= $pctOk > 5 ? $pctOk . '%' : '' ?></div>
            <div class="progress-bar bg-warning" style="width:<?= $pctFix ?>%"
                 title="Düzeltildi"><?= $pctFix > 5 ? $pctFix . '%' : '' ?></div>
            <div class="progress-bar bg-danger" style="width:<?= $pctRej ?>%"
                 title="Reddedildi"><?= $pctRej > 5 ? $pctRej . '%' : '' ?></div>
        </div>
        <div class="d-flex gap-3 mt-1 small">
            <span><span class="badge bg-success">●</span> Aktarıldı <?= $pctOk ?>%</span>
            <span><span class="badge bg-warning text-dark">●</span> Düzeltildi <?= $pctFix ?>%</span>
            <span><span class="badge bg-danger">●</span> Reddedildi <?= $pctRej ?>%</span>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════
         Filtre Araç Çubuğu
    ══════════════════════════════════════════════ -->
    <form method="get" class="card card-body border-0 shadow-sm mb-3 no-print py-2">
        <input type="hidden" name="run_id" value="<?= $runId ?>">
        <div class="row g-2 align-items-end">
            <!-- Kayıt Türü -->
            <div class="col-12 col-sm-6 col-md-3">
                <label class="form-label small mb-1">Kayıt Türü</label>
                <select name="sheet" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <option value="Cariler"  <?= $filterSheet === 'Cariler'  ? 'selected' : '' ?>>Cari Hesaplar</option>
                    <option value="Ürünler"  <?= $filterSheet === 'Ürünler'  ? 'selected' : '' ?>>Ürünler</option>
                </select>
            </div>
            <!-- Durum -->
            <div class="col-12 col-sm-6 col-md-3">
                <label class="form-label small mb-1">Durum</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <option value="imported" <?= $filterStatus === 'imported' ? 'selected' : '' ?>>Aktarıldı</option>
                    <option value="fixed"    <?= $filterStatus === 'fixed'    ? 'selected' : '' ?>>Düzeltildi</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Reddedildi</option>
                </select>
            </div>
            <!-- Arama -->
            <div class="col-12 col-md-4">
                <label class="form-label small mb-1">Kayıt / Açıklama Ara</label>
                <input type="text" name="q" value="<?= fmt($search) ?>"
                       class="form-control form-control-sm"
                       placeholder="Cari Kodu, Stok Kodu, ürün adı...">
            </div>
            <!-- Butonlar -->
            <div class="col-12 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm flex-fill">
                    <i class="bi bi-funnel"></i> Filtrele
                </button>
                <a href="?run_id=<?= $runId ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-x"></i>
                </a>
            </div>
        </div>
    </form>

    <!-- Sonuç sayısı -->
    <div class="d-flex justify-content-between align-items-center mb-2 no-print">
        <small class="text-muted">
            <strong><?= number_format(count($logs)) ?></strong> kayıt gösteriliyor
            <?php if ($filterSheet || $filterStatus || $search): ?>
                (filtrelenmiş)
            <?php endif; ?>
        </small>
    </div>

    <!-- ══════════════════════════════════════════════
         Kayıt Tablosu
    ══════════════════════════════════════════════ -->
    <div class="card border-0 shadow-sm mb-5">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-bordered report-table mb-0">
                    <thead>
                        <tr>
                            <th class="text-center" style="width:60px;">#</th>
                            <th style="width:70px;">Satır</th>
                            <th style="width:90px;">Tür</th>
                            <th>Kayıt Anahtarı</th>
                            <th style="width:120px;" class="text-center">Durum</th>
                            <th>Açıklama / Gerekçe</th>
                            <th style="width:140px;">Zaman</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-5">
                                    <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                                    Gösterilecek kayıt bulunamadı.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logs as $i => $log): ?>
                                <tr class="<?= $log['status'] === 'rejected' ? 'table-danger' : ($log['status'] === 'fixed' ? 'table-warning' : '') ?>">
                                    <td class="text-center text-muted small"><?= $i + 1 ?></td>
                                    <td class="text-center small"><?= (int) $log['excel_row_num'] ?></td>
                                    <td><?= sheetBadge($log['sheet_name']) ?></td>
                                    <td class="font-monospace small" title="<?= fmt($log['record_key']) ?>">
                                        <?= fmt(mb_strimwidth($log['record_key'] ?? '', 0, 55, '…')) ?>
                                    </td>
                                    <td class="text-center"><?= statusBadge($log['status']) ?></td>
                                    <td class="reason-cell small" title="<?= fmt($log['reason']) ?>">
                                        <?= fmt(mb_strimwidth($log['reason'], 0, 120, '…')) ?>
                                    </td>
                                    <td class="small text-muted"><?= fmtDate($log['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div><!-- /container-fluid -->

<!-- Alt bilgi -->
<footer class="text-center text-muted small py-3 no-print border-top">
    Demirtaş Yapı Market ERP &copy; <?= date('Y') ?>
    &nbsp;|&nbsp; Rapor oluşturuldu: <?= date('d.m.Y H:i:s') ?>
    &nbsp;|&nbsp; Çalıştırma #<?= $runId ?>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Uzun açıklama hücrelerine tooltip ekle
document.querySelectorAll('.reason-cell').forEach(function(el) {
    el.style.cursor = 'help';
});
</script>
</body>
</html>
