<?php
/**
 * login.php — Kullanıcı Giriş Ekranı
 *
 * password_verify ile güvenli doğrulama, CSRF koruması ve audit_logs kaydı yapar.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

/** @var PDO $pdo */

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error    = '';
$username = '';
$redirect = trim((string) ($_GET['redirect'] ?? $_POST['redirect'] ?? 'index.php'));
// Açık yönlendirme (open redirect) riskine karşı yalnızca yerel dosya adlarına izin ver
if ($redirect === '' || str_contains($redirect, '://') || str_starts_with($redirect, '//')) {
    $redirect = 'index.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Güvenlik doğrulaması (CSRF) başarısız oldu. Lütfen tekrar deneyin.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($username === '' || $password === '') {
            $error = 'Lütfen kullanıcı adı ve şifre alanlarını doldurun.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT id, full_name, username, email, password_hash, role, is_active
                 FROM users
                 WHERE username = ? OR email = ?
                 LIMIT 1'
            );
            $stmt->execute([$username, $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !password_verify($password, $user['password_hash'])) {
                $error = 'Kullanıcı adı veya şifre hatalı.';
            } elseif ((int) $user['is_active'] !== 1) {
                $error = 'Hesabınız pasif durumdadır. Lütfen sistem yöneticisi ile iletişime geçin.';
            } else {
                // Oturum sabitleme (session fixation) koruması
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id'        => (int) $user['id'],
                    'full_name' => $user['full_name'],
                    'username'  => $user['username'],
                    'email'     => $user['email'],
                    'role'      => $user['role'],
                ];

                // Giriş denetim kaydı
                logAudit($pdo, 'login', 'users', (int) $user['id'], null, [
                    'username' => $user['username'],
                    'role'     => $user['role'],
                ]);

                setFlash('success', 'Hoş geldiniz, ' . $user['full_name'] . '.');
                header('Location: ' . $redirect);
                exit;
            }
        }
    }
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Giriş Yap — Demirtaş ERP</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #1a3c6e 0%, #2563a8 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', system-ui, sans-serif;
        }
        .login-card {
            max-width: 420px;
            width: 100%;
            border: none;
            border-radius: 1rem;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
        }
    </style>
</head>
<body class="p-3">
    <div class="card login-card p-3 p-md-4">
        <div class="card-body">
            <div class="text-center mb-4">
                <div class="d-inline-flex align-items-center justify-content-center bg-primary bg-opacity-10 text-primary rounded-circle mb-3" style="width: 64px; height: 64px;">
                    <i class="bi bi-building-fill-gear fs-2"></i>
                </div>
                <h4 class="fw-bold text-dark mb-1">Demirtaş Yapı Market</h4>
                <p class="text-muted small mb-0">Ön Muhasebe, Stok ve Saha Satış ERP</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger py-2 small" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php" novalidate>
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="redirect" value="<?= e($redirect) ?>">

                <div class="mb-3">
                    <label for="username" class="form-label small fw-semibold">Kullanıcı Adı veya E-posta</label>
                    <div class="input-group">
                        <span class="input-group-text bg-light"><i class="bi bi-person"></i></span>
                        <input type="text" class="form-control" id="username" name="username"
                               value="<?= e($username) ?>" required autofocus placeholder="Örn: patron">
                    </div>
                </div>

                <div class="mb-4">
                    <label for="password" class="form-label small fw-semibold">Şifre</label>
                    <div class="input-group">
                        <span class="input-group-text bg-light"><i class="bi bi-lock"></i></span>
                        <input type="password" class="form-control" id="password" name="password"
                               required placeholder="••••••••">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
                    <i class="bi bi-box-arrow-in-right me-1"></i>Giriş Yap
                </button>
            </form>
        </div>
    </div>
</body>
</html>
