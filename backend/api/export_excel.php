<?php
declare(strict_types=1);

/**
 * TLU-LabBook - API Xuất báo cáo lịch đặt phòng CSV chuẩn Excel (/backend/api/export_excel.php)
 * - Chèn UTF-8 BOM (\xEF\xBB\xBF) đầu luồng để Microsoft Excel hiển thị chuẩn tiếng Việt
 * - Stream trực tiếp qua php://output với fputcsv() đạt tốc độ xử lý < 1 giây
 */

require_once __DIR__ . '/../config/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendJsonResponse(405, 'error', 'Phương thức không được hỗ trợ. Vui lòng dùng GET.', [], 'METHOD_NOT_ALLOWED');
}

// Yêu cầu đăng nhập trước khi xuất danh sách lịch đặt
requireAuthenticatedUser();

/**
 * Ngăn chặn lỗi CSV Formula Injection khi mở bằng Microsoft Excel.
 */
function sanitizeCsvCell(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

try {
    $pdo = getDbConnection();

    $sql = 'SELECT
                b.id,
                b.booking_date,
                b.shift_slot,
                l.room_name,
                l.capacity,
                u.user_code,
                u.full_name,
                u.role,
                b.purpose,
                b.created_at
            FROM bookings b
            INNER JOIN labs l ON l.id = b.lab_id
            INNER JOIN users u ON u.id = b.user_id';

    $params = [];
    if (!empty($_GET['date'])) {
        $date = trim((string) $_GET['date']);
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            sendJsonResponse(400, 'error', 'Tham số date phải đúng định dạng YYYY-MM-DD.', [], 'INVALID_DATE');
        }
        $sql .= ' WHERE b.booking_date = :booking_date';
        $params[':booking_date'] = $date;
    }

    $sql .= ' ORDER BY b.booking_date DESC, b.lab_id ASC, b.shift_slot ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Xóa bộ đệm đầu ra nếu có trước khi ghi luồng CSV
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $filename = sprintf('tlu-labbook-lich-dat-%s.csv', date('Ymd-His'));

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Không thể mở luồng php://output để xuất CSV.');
    }

    // Ghi UTF-8 BOM để Microsoft Excel nhận diện đúng bảng mã tiếng Việt
    fwrite($output, "\xEF\xBB\xBF");

    // Dòng tiêu đề cột tiếng Việt
    fputcsv($output, [
        'Mã lịch',
        'Ngày sử dụng',
        'Ca thực hành',
        'Phòng Lab',
        'Sức chứa',
        'Mã người đặt',
        'Họ và tên',
        'Vai trò',
        'Mục đích sử dụng',
        'Thời gian tạo (ISO 8601)',
    ]);

    $rowCount = 0;
    while ($row = $stmt->fetch()) {
        $createdTs = strtotime((string) $row['created_at']);
        $createdIso = $createdTs !== false ? date(DATE_ATOM, $createdTs) : (string) $row['created_at'];

        fputcsv($output, [
            (string) $row['id'],
            (string) $row['booking_date'],
            sanitizeCsvCell((string) $row['shift_slot']),
            sanitizeCsvCell((string) $row['room_name']),
            (string) $row['capacity'],
            sanitizeCsvCell((string) $row['user_code']),
            sanitizeCsvCell((string) $row['full_name']),
            (string) $row['role'],
            sanitizeCsvCell((string) $row['purpose']),
            $createdIso,
        ]);

        $rowCount++;
        if (($rowCount % 500) === 0) {
            fflush($output);
        }
    }

    fclose($output);
    exit;
} catch (Throwable $e) {
    error_log('[TLU-LabBook][export_excel] ' . $e->getMessage());
    if (!headers_sent()) {
        sendJsonResponse(500, 'error', 'Lỗi hệ thống khi xuất báo cáo Excel.', [], 'EXPORT_ERROR');
    }
    exit;
}
