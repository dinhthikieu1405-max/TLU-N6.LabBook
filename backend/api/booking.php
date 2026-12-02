<?php
declare(strict_types=1);

/**
 * TLU-LabBook - API Quản lý Đặt lịch Phòng Thực hành (/backend/api/booking.php)
 * - GET:  Lấy danh sách lịch đã đặt theo ngày (?date=YYYY-MM-DD, tùy chọn &lab_id=)
 * - POST: Đặt lịch mới dùng InnoDB Transaction + SELECT ... FOR UPDATE chống trùng lịch
 *         Trả về HTTP 409 Conflict nếu phòng/ca đã được đặt trước.
 */

require_once __DIR__ . '/../config/db.php';

/**
 * Kiểm tra định dạng ngày YYYY-MM-DD hợp lệ.
 */
function isValidDateYmd(string $date): bool
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

/**
 * Chuyển chuỗi DATETIME/TIMESTAMP MySQL sang chuẩn ISO 8601 (+07:00).
 */
function toIso8601(string $mysqlDatetime): string
{
    $ts = strtotime($mysqlDatetime);
    return $ts !== false ? date(DATE_ATOM, $ts) : $mysqlDatetime;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    handleGetBookings();
} elseif ($method === 'POST') {
    handleCreateBooking();
} else {
    sendJsonResponse(405, 'error', 'Phương thức không được hỗ trợ. Chỉ chấp nhận GET hoặc POST.', [], 'METHOD_NOT_ALLOWED');
}

/**
 * Xử lý GET: Lấy danh sách lịch đặt phòng theo ngày (tối ưu qua Composite Index).
 */
function handleGetBookings(): never
{
    $date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
    if (!isValidDateYmd($date)) {
        sendJsonResponse(400, 'error', 'Tham số date phải đúng định dạng YYYY-MM-DD.', [], 'INVALID_DATE');
    }

    $labIdParam = $_GET['lab_id'] ?? null;
    $labId = null;
    if ($labIdParam !== null && $labIdParam !== '') {
        $labId = filter_var($labIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($labId === false) {
            sendJsonResponse(400, 'error', 'Tham số lab_id không hợp lệ.', [], 'INVALID_LAB_ID');
        }
    }

    try {
        $pdo = getDbConnection();

        $sql = 'SELECT
                    b.id,
                    b.lab_id,
                    l.room_name,
                    l.capacity,
                    b.user_id,
                    u.user_code,
                    u.full_name,
                    u.role,
                    b.booking_date,
                    b.shift_slot,
                    b.purpose,
                    b.created_at
                FROM bookings b
                INNER JOIN labs l ON l.id = b.lab_id
                INNER JOIN users u ON u.id = b.user_id
                WHERE b.booking_date = :booking_date';

        $params = [':booking_date' => $date];

        if ($labId !== null) {
            $sql .= ' AND b.lab_id = :lab_id';
            $params[':lab_id'] = $labId;
        }

        $sql .= ' ORDER BY b.lab_id ASC, b.shift_slot ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $bookings = array_map(static function (array $row): array {
            return [
                'id'           => (int) $row['id'],
                'lab_id'       => (int) $row['lab_id'],
                'room_name'    => (string) $row['room_name'],
                'capacity'     => (int) $row['capacity'],
                'user_id'      => (int) $row['user_id'],
                'user_code'    => (string) $row['user_code'],
                'full_name'    => (string) $row['full_name'],
                'role'         => (string) $row['role'],
                'booking_date' => (string) $row['booking_date'],
                'shift_slot'   => (string) $row['shift_slot'],
                'purpose'      => (string) $row['purpose'],
                'created_at'   => toIso8601((string) $row['created_at']),
            ];
        }, $rows);

        // Lấy kèm danh sách phòng Lab để UI hiển thị đầy đủ các ô trống/đã đặt
        $labsStmt = $pdo->query('SELECT id, room_name, capacity, status FROM labs ORDER BY id ASC');
        $labs = $labsStmt->fetchAll();

        sendJsonResponse(200, 'success', 'Lấy danh sách lịch đặt phòng thành công.', [
            'date'     => $date,
            'total'    => count($bookings),
            'labs'     => $labs,
            'bookings' => $bookings,
        ]);
    } catch (Throwable $e) {
        error_log('[TLU-LabBook][booking:GET] ' . $e->getMessage());
        sendJsonResponse(500, 'error', 'Lỗi hệ thống khi truy vấn lịch phòng.', [], 'INTERNAL_ERROR');
    }
}

/**
 * Xử lý POST: Đặt lịch mới sử dụng Transaction + Row Lock (SELECT ... FOR UPDATE).
 */
function handleCreateBooking(): never
{
    $currentUser = requireAuthenticatedUser();

    // Kiểm tra CSRF token nếu client gửi kèm header X-CSRF-Token
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $sessionCsrf = (string) ($_SESSION['csrf_token'] ?? '');
        if ($sessionCsrf === '' || !hash_equals($sessionCsrf, (string) $_SERVER['HTTP_X_CSRF_TOKEN'])) {
            sendJsonResponse(403, 'error', 'CSRF token không hợp lệ.', [], 'INVALID_CSRF');
        }
    }

    $input = getJsonInput();

    $labId = filter_var($input['lab_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $bookingDate = trim((string) ($input['booking_date'] ?? ''));
    $shiftSlot = trim((string) ($input['shift_slot'] ?? ''));
    $purpose = trim((string) ($input['purpose'] ?? ''));

    if ($labId === false || !isValidDateYmd($bookingDate) || $shiftSlot === '' || $purpose === '') {
        sendJsonResponse(
            400,
            'error',
            'Dữ liệu đặt lịch không hợp lệ. Cần lab_id, booking_date (YYYY-MM-DD), shift_slot và purpose.',
            [],
            'INVALID_INPUT'
        );
    }

    if (mb_strlen($shiftSlot, 'UTF-8') > 30 || mb_strlen($purpose, 'UTF-8') > 255) {
        sendJsonResponse(400, 'error', 'Độ dài ca học hoặc mục đích vượt quá giới hạn cho phép.', [], 'INPUT_TOO_LONG');
    }

    $pdo = getDbConnection();

    try {
        $pdo->beginTransaction();

        // 1. Khóa bi quan trên dòng phòng Lab để tuần tự hóa các request tranh chấp cùng phòng
        $labStmt = $pdo->prepare('SELECT id, room_name, status FROM labs WHERE id = :lab_id FOR UPDATE');
        $labStmt->execute([':lab_id' => $labId]);
        $lab = $labStmt->fetch();

        if ($lab === false) {
            $pdo->rollBack();
            sendJsonResponse(404, 'error', 'Phòng thực hành không tồn tại.', [], 'LAB_NOT_FOUND');
        }

        if ($lab['status'] !== 'active') {
            $pdo->rollBack();
            sendJsonResponse(
                409,
                'error',
                sprintf('Phòng %s hiện đang bảo trì, không thể đặt lịch.', $lab['room_name']),
                [],
                'LAB_MAINTENANCE'
            );
        }

        // 2. Kiểm tra lịch trùng trong Transaction kết hợp khóa dòng
        $checkStmt = $pdo->prepare(
            'SELECT id
             FROM bookings
             WHERE lab_id = :lab_id AND booking_date = :booking_date AND shift_slot = :shift_slot
             LIMIT 1 FOR UPDATE'
        );
        $checkStmt->execute([
            ':lab_id'       => $labId,
            ':booking_date' => $bookingDate,
            ':shift_slot'   => $shiftSlot,
        ]);

        if ($checkStmt->fetch() !== false) {
            $pdo->rollBack();
            sendJsonResponse(
                409,
                'error',
                sprintf('Phòng %s (%s - %s) đã có người đặt trước.', $lab['room_name'], $bookingDate, $shiftSlot),
                [],
                'BOOKING_CONFLICT'
            );
        }

        // 3. Ghi bản ghi đặt lịch và xác nhận giao dịch
        $insertStmt = $pdo->prepare(
            'INSERT INTO bookings (user_id, lab_id, booking_date, shift_slot, purpose)
             VALUES (:user_id, :lab_id, :booking_date, :shift_slot, :purpose)'
        );
        $insertStmt->execute([
            ':user_id'      => $currentUser['id'],
            ':lab_id'       => $labId,
            ':booking_date' => $bookingDate,
            ':shift_slot'   => $shiftSlot,
            ':purpose'      => $purpose,
        ]);

        $newBookingId = (int) $pdo->lastInsertId();
        $pdo->commit();

        sendJsonResponse(201, 'success', 'Đặt lịch phòng thực hành thành công.', [
            'booking' => [
                'id'           => $newBookingId,
                'user_id'      => $currentUser['id'],
                'user_code'    => $currentUser['user_code'],
                'full_name'    => $currentUser['full_name'],
                'lab_id'       => (int) $labId,
                'room_name'    => (string) $lab['room_name'],
                'booking_date' => $bookingDate,
                'shift_slot'   => $shiftSlot,
                'purpose'      => $purpose,
                'created_at'   => date(DATE_ATOM),
            ],
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Bắt thêm lỗi Duplicate Key (23000 / 1062) hoặc Lock Wait/Deadlock để trả 409 nhẹ nhàng
        $sqlState = $e->getCode();
        if ($sqlState === '23000' || $sqlState === '40001') {
            sendJsonResponse(
                409,
                'error',
                'Khung giờ này vừa được người dùng khác đặt thành công. Vui lòng chọn ca khác.',
                [],
                'BOOKING_CONFLICT'
            );
        }

        error_log('[TLU-LabBook][booking:POST] ' . $e->getMessage());
        sendJsonResponse(500, 'error', 'Lỗi hệ thống khi đặt lịch.', [], 'INTERNAL_ERROR');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[TLU-LabBook][booking:POST] ' . $e->getMessage());
        sendJsonResponse(500, 'error', 'Lỗi hệ thống khi đặt lịch.', [], 'INTERNAL_ERROR');
    }
}
