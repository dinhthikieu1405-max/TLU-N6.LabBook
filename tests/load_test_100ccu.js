import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';

/**
 * TLU-LabBook — Kịch bản kiểm thử chịu tải 100 CCU bằng k6
 * Chạy local (XAMPP): k6 run tests/load_test_100ccu.js
 * Chạy VPS:           k6 run -e BASE_URL=http://YOUR_VPS_IP/api tests/load_test_100ccu.js
 */

const BASE_URL = __ENV.BASE_URL || 'http://localhost/TLU-N6.LabBook/backend/api';

// 200 (OK), 201 (Created) và 409 (Conflict khi đặt trùng ca) đều là phản hồi hợp lệ
http.setResponseCallback(http.expectedStatuses(200, 201, 409));

const bookingCreatedCounter = new Counter('booking_created_201');
const bookingConflictCounter = new Counter('booking_conflict_409');

export const options = {
    vus: 100,
    duration: '60s',
    thresholds: {
        http_req_duration: ['p(95)<300'],
        http_req_failed: ['rate<0.01'],
    },
};

const SAMPLE_ACCOUNTS = [
    '2251170001',
    '2251170002',
    '2251170003',
    'GV001',
    'GV002',
];
const ACTIVE_LAB_IDS = [1, 2, 3];
const SHIFTS = ['Sáng', 'Chiều', 'Tối'];

// Mỗi VU giữ session & CSRF token riêng sau lần đăng nhập đầu tiên
let isLoggedIn = false;
let csrfToken = '';

const COMMON_HEADERS = {
    'Content-Type': 'application/json',
    'User-Agent': 'TLU-LabBook-k6/1.0',
};

function loginOncePerVu() {
    if (isLoggedIn) {
        return true;
    }

    const userCode = SAMPLE_ACCOUNTS[(__VU - 1) % SAMPLE_ACCOUNTS.length];
    const res = http.post(
        `${BASE_URL}/login.php`,
        JSON.stringify({ user_code: userCode, password: '123456' }),
        { headers: COMMON_HEADERS, tags: { endpoint: 'login' } }
    );

    const ok = check(res, {
        'login status 200': (r) => r.status === 200,
    });

    if (ok) {
        try {
            const body = res.json();
            csrfToken = body?.data?.csrf_token || '';
            isLoggedIn = true;
        } catch (_) {
            isLoggedIn = false;
        }
    }
    return isLoggedIn;
}

export default function () {
    if (!loginOncePerVu()) {
        sleep(1);
        return;
    }

    // Ngày kiểm thử (xoay vòng 7 ngày tới để tạo cả lượt đặt thành công và lượt tranh chấp 409)
    const dayOffset = (__VU + __ITER) % 7;
    const targetDate = new Date(Date.now() + dayOffset * 86400000).toISOString().slice(0, 10);

    // 1. Xem danh sách lịch phòng theo ngày (Read-heavy)
    const getRes = http.get(
        `${BASE_URL}/booking.php?date=${targetDate}`,
        { headers: { 'User-Agent': COMMON_HEADERS['User-Agent'] }, tags: { endpoint: 'get_bookings' } }
    );

    check(getRes, {
        'GET booking status 200': (r) => r.status === 200,
        'GET booking JSON valid': (r) => r.json('status') === 'success',
    });

    // 2. Khoảng 30% lượt truy cập thực hiện đặt lịch đồng thời (gây tranh chấp trên cùng phòng/ca)
    if (Math.random() < 0.3) {
        const labId = ACTIVE_LAB_IDS[Math.floor(Math.random() * ACTIVE_LAB_IDS.length)];
        const shiftSlot = SHIFTS[Math.floor(Math.random() * SHIFTS.length)];

        const postHeaders = { ...COMMON_HEADERS };
        if (csrfToken) {
            postHeaders['X-CSRF-Token'] = csrfToken;
        }

        const postRes = http.post(
            `${BASE_URL}/booking.php`,
            JSON.stringify({
                lab_id: labId,
                booking_date: targetDate,
                shift_slot: shiftSlot,
                purpose: `Load test 100 CCU - VU ${__VU} iter ${__ITER}`,
            }),
            { headers: postHeaders, tags: { endpoint: 'create_booking' } }
        );

        if (postRes.status === 201) {
            bookingCreatedCounter.add(1);
        } else if (postRes.status === 409) {
            bookingConflictCounter.add(1);
        }

        check(postRes, {
            'POST booking 201 or 409 (no 5xx)': (r) => r.status === 201 || r.status === 409,
        });
    }

    // Think-time mô phỏng thao tác thực tế của người dùng
    sleep(1);
}
