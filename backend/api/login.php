<?php
declare(strict_types=1);

/**
 * TLU-LabBook - API Đăng nhập (POST /backend/api/login.php)
 * - Nhận JSON { "user_code": "...", "password": "..." }
 * - Xác thực bằng password_verify() (bcrypt)
 * - Khởi tạo Session an toàn chống Session Fixation & Session Hijacking
 */

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'POST';

if ($method === 'GET') {
    $user = requireAuthenticatedUser();
    sendJsonResponse(200, 'success', 'Phiên đăng nhập hợp lệ.', [
        'user'       => $user,
        'csrf_token' => (string) ($_SESSION['csrf_token'] ?? ''),
    ]);
}

if ($method === 'DELETE') {
    initSecureSession();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }
    session_destroy();
    sendJsonResponse(200, 'success', 'Đăng xuất thành công.');
}

if ($method !== 'POST') {
    sendJsonResponse(405, 'error', 'Phương thức không được hỗ trợ. Vui lòng dùng GET, POST hoặc DELETE.', [], 'METHOD_NOT_ALLOWED');
}

$input = getJsonInput();
$userCode = trim((string) ($input['user_code'] ?? ''));
$password = (string) ($input['password'] ?? '');

if ($userCode === '' || $password === '') {
    sendJsonResponse(400, 'error', 'Vui lòng nhập đầy đủ mã người dùng và mật khẩu.', [], 'MISSING_CREDENTIALS');
}

try {
    $pdo = getDbConnection();
    $stmt = $pdo->prepare(
        'SELECT id, user_code, full_name, password_hash, role
         FROM users
         WHERE user_code = :user_code
         LIMIT 1'
    );
    $stmt->execute([':user_code' => $userCode]);
    $user = $stmt->fetch();

    if ($user === false || !password_verify($password, (string) $user['password_hash'])) {
        sendJsonResponse(401, 'error', 'Mã người dùng hoặc mật khẩu không chính xác.', [], 'INVALID_CREDENTIALS');
    }

    initSecureSession();
    // Tạo lại Session ID sau đăng nhập để chống Session Fixation
    session_regenerate_id(true);

    $csrfToken = bin2hex(random_bytes(32));

    $_SESSION['user'] = [
        'id'        => (int) $user['id'],
        'user_code' => (string) $user['user_code'],
        'full_name' => (string) $user['full_name'],
        'role'      => (string) $user['role'],
    ];
    $_SESSION['ua_hash'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $_SESSION['csrf_token'] = $csrfToken;
    $_SESSION['logged_in_at'] = date(DATE_ATOM);

    sendJsonResponse(200, 'success', 'Đăng nhập thành công.', [
        'user'       => $_SESSION['user'],
        'csrf_token' => $csrfToken,
    ]);
} catch (Throwable $e) {
    error_log('[TLU-LabBook][login] ' . $e->getMessage());
    sendJsonResponse(500, 'error', 'Lỗi hệ thống khi xử lý đăng nhập.', [], 'INTERNAL_ERROR');
}
