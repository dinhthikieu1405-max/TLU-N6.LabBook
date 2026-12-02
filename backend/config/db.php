<?php
declare(strict_types=1);

/**
 * TLU-LabBook - Cấu hình kết nối MySQL (PDO) & Chuẩn hóa phản hồi JSON
 * - Hỗ trợ Persistent Connection cho 100 CCU
 * - Chuẩn hóa UTF-8 (utf8mb4) & Thời gian ISO 8601 (+07:00)
 */

date_default_timezone_set('Asia/Ho_Chi_Minh');

// Thiết lập Header mặc định chuẩn JSON UTF-8 và bảo mật cơ bản
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
}

// Thông số kết nối CSDL (ưu tiên biến môi trường khi deploy VPS, fallback XAMPP local)
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'tlu_labbook');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');

/**
 * Khởi tạo hoặc tái sử dụng kết nối PDO tới MySQL (Persistent Connection).
 */
function getDbConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    $options = [
        PDO::ATTR_PERSISTENT         => true,
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'",
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    return $pdo;
}

/**
 * Trả về phản hồi JSON UTF-8 thống nhất kèm timestamp ISO 8601 và kết thúc script.
 *
 * @param array<string, mixed> $data
 */
function sendJsonResponse(
    int $httpCode,
    string $status,
    string $message,
    array $data = [],
    ?string $code = null
): never {
    http_response_code($httpCode);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }

    $payload = [
        'status'    => $status,
        'message'   => $message,
        'timestamp' => date(DATE_ATOM),
    ];

    if ($code !== null) {
        $payload['code'] = $code;
    }
    if ($data !== []) {
        $payload['data'] = $data;
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/**
 * Đọc và giải mã JSON body từ request.
 *
 * @return array<string, mixed>
 */
function getJsonInput(): array
{
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        return [];
    }

    try {
        $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        sendJsonResponse(400, 'error', 'Dữ liệu JSON gửi lên không hợp lệ.', [], 'INVALID_JSON');
    }

    return is_array($decoded) ? $decoded : [];
}

/**
 * Khởi tạo PHP Session với các cờ bảo mật chống Session Hijacking / Fixation / XSS.
 */
function initSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name('TLU_LABBOOK_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Xác thực phiên đăng nhập hiện tại và trả về thông tin user trong Session.
 *
 * @return array{id: int, user_code: string, full_name: string, role: string}
 */
function requireAuthenticatedUser(): array
{
    initSecureSession();

    if (empty($_SESSION['user']) || !is_array($_SESSION['user'])) {
        sendJsonResponse(401, 'error', 'Bạn chưa đăng nhập hoặc phiên làm việc đã hết hạn.', [], 'UNAUTHORIZED');
    }

    // Kiểm tra ràng buộc User-Agent để giảm nguy cơ đánh cắp session cookie
    $currentUaHash = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if (!isset($_SESSION['ua_hash']) || !hash_equals($_SESSION['ua_hash'], $currentUaHash)) {
        session_unset();
        session_destroy();
        sendJsonResponse(401, 'error', 'Phiên đăng nhập không hợp lệ. Vui lòng đăng nhập lại.', [], 'SESSION_INVALID');
    }

    return $_SESSION['user'];
}
