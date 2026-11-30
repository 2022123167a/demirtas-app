<?php
/**
 * includes/auth.php — Oturum Yönetimi, Rol Bazlı Yetkilendirme (RBAC), CSRF ve Denetim Kaydı (Audit Log)
 *
 * Demirtaş Yapı Market ERP — Modül 01
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    session_start();
}

/**
 * XSS koruması için güvenli HTML kaçış yardımcısı.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * CSRF token üretir (oturumda yoksa oluşturur) ve döndürür.
 */
function generateCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Gönderilen CSRF token'ı oturumdaki değerle güvenli şekilde doğrular.
 */
function verifyCsrfToken(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * POST isteklerinde CSRF doğrulaması yapar; geçersizse HTTP 403 ile sonlandırır.
 */
function requireCsrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($token)) {
        renderForbiddenPage('Güvenlik doğrulaması (CSRF) başarısız oldu. Lütfen sayfayı yenileyip tekrar deneyin.');
    }
}

/**
 * Kullanıcının oturum açıp açmadığını kontrol eder.
 */
function isLoggedIn(): bool
{
    return !empty($_SESSION['user']['id']) && !empty($_SESSION['user']['role']);
}

/**
 * Oturum açmış kullanıcı bilgilerini döndürür.
 *
 * @return array{id:int, full_name:string, username:string, email:string, role:string}|null
 */
function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

/**
 * Kullanıcının rol adını Türkçe etikete çevirir.
 */
function roleLabel(string $role): string
{
    return match ($role) {
        'patron'   => 'Patron / Yönetici',
        'muhasebe' => 'Muhasebe',
        'depo'     => 'Depo Sorumlusu',
        'satisci'  => 'Saha Satış',
        default    => 'Bilinmeyen Rol',
    };
}

/**
 * Oturum açmayı zorunlu kılar; giriş yapılmamışsa login.php'ye yönlendirir.
 */
function requireLogin(): void
{
    if (!isLoggedIn()) {
        $redirect = $_SERVER['REQUEST_URI'] ?? 'index.php';
        header('Location: login.php?redirect=' . urlencode($redirect));
        exit;
    }
}

/**
 * Kullanıcının belirtilen rollerden birine sahip olup olmadığını kontrol eder.
 *
 * @param string[] $allowedRoles
 */
function hasRole(array $allowedRoles): bool
{
    $user = currentUser();
    if ($user === null || !isset($user['role'])) {
        return false;
    }
    $userRole = strtolower(trim((string) $user['role']));
    $normalizedAllowed = array_map(
        static fn(string $r): string => strtolower(trim($r)),
        $allowedRoles
    );
    return in_array($userRole, $normalizedAllowed, true);
}

/**
 * Sunucu tarafında rol bazlı erişim kontrolü yapar.
 * Yetkisiz erişimde HTTP 403 uyarısı gösterir ve çalışmayı durdurur.
 *
 * @param string[] $allowedRoles
 */
function requireRole(array $allowedRoles): void
{
    requireLogin();
    if (!hasRole($allowedRoles)) {
        $user = currentUser();
        $roleText = roleLabel($user['role'] ?? '');
        renderForbiddenPage("Bu sayfaya veya işleme erişim yetkiniz bulunmamaktadır. (Mevcut rolünüz: {$roleText})");
    }
}

/**
 * HTTP 403 Yetkisiz Erişim sayfasını Bootstrap 5 ile şık şekilde ekrana basar.
 */
function renderForbiddenPage(string $message = 'Bu alana erişim yetkiniz yok.'): never
{
    http_response_code(403);
    $pageTitle = '403 — Yetkisiz Erişim';
    ?>
    <!DOCTYPE html>
    <html lang="tr">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= e($pageTitle) ?> — Demirtaş ERP</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center min-vh-100">
        <div class="card border-0 shadow-sm text-center p-4" style="max-width: 520px; width: 100%;">
            <div class="card-body">
                <div class="text-danger mb-3" style="font-size: 3.5rem;">
                    <i class="bi bi-shield-lock-fill"></i>
                </div>
                <h2 class="fw-bold text-dark mb-2">HTTP 403 — Yetkisiz Erişim</h2>
                <p class="text-muted mb-4"><?= e($message) ?></p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="index.php" class="btn btn-primary">
                        <i class="bi bi-house-door me-1"></i>Ana Sayfaya Dön
                    </a>
                    <a href="javascript:history.back()" class="btn btn-outline-secondary">
                        <i class="bi bi-arrow-left me-1"></i>Geri Git
                    </a>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/**
 * Her ekleme, güncelleme, silme, onay, giriş ve aktarım işlemini audit_logs tablosuna kaydeder.
 *
 * @param PDO         $pdo       Veritabanı bağlantısı
 * @param string      $action    'create' | 'update' | 'delete' | 'approve' | 'reject' | 'login' | 'import'
 * @param string      $tableName İşlem yapılan tablo/varlık adı (entity_type)
 * @param int|string|null $recordId Kayıt ID'si (entity_id)
 * @param array|null  $oldData   Önceki veri (JSON olarak saklanır)
 * @param array|null  $newData   Yeni veri (JSON olarak saklanır)
 */
function logAudit(
    PDO $pdo,
    string $action,
    string $tableName,
    int|string|null $recordId = null,
    ?array $oldData = null,
    ?array $newData = null
): void {
    $validActions = ['create', 'update', 'delete', 'approve', 'reject', 'login', 'import'];
    if (!in_array($action, $validActions, true)) {
        $action = 'update';
    }

    $userId    = $_SESSION['user']['id'] ?? null;
    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null;
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null;

    $oldJson = $oldData !== null ? json_encode($oldData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $newJson = $newData !== null ? json_encode($newData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId !== null ? (int) $userId : null,
        $action,
        $tableName,
        $recordId !== null ? (string) $recordId : null,
        $oldJson,
        $newJson,
        $ipAddress,
        $userAgent,
    ]);
}

/**
 * Oturum içi tek seferlik bildirim (flash mesaj) ayarlar.
 */
function setFlash(string $type, string $message): void
{
    $_SESSION['flash_messages'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

/**
 * Bekleyen flash mesajları döndürür ve oturumdan temizler.
 *
 * @return array<int, array{type:string, message:string}>
 */
function getFlashes(): array
{
    $flashes = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return $flashes;
}
