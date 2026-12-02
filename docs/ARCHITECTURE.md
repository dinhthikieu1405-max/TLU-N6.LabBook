# Kiến trúc Kỹ thuật & Giải pháp Hiệu năng — TLU-LabBook

Tài liệu này phân tích chi tiết kiến trúc hệ thống **TLU-LabBook** nhằm đáp ứng mục tiêu chịu tải **100 người dùng đồng thời (CCU)**, độ trễ API **P95 < 300ms**, độ sẵn sàng **Uptime >= 99.5%** và đảm bảo **không đặt trùng lịch (Zero Double-Booking)** trên hạ tầng chi phí tối ưu.

---

## 1. Tổng quan Kiến trúc & Luồng xử lý

```mermaid
flowchart LR
    U["100 CCU (SV / GV / Admin)"] -->|"HTTPS / Gzip"| NX["Nginx Web Server"]
    NX -->|"Tài nguyên tĩnh (HTML/CSS/JS) + Cache 7d"| U
    NX -->|"FastCGI (/api/*.php) + Rate Limit"| FPM["PHP-FPM 8.x (OPcache + APCu)"]
    FPM -->|"Cache Hit (Danh mục phòng)"| APC["APCu In-Memory Cache"]
    FPM -->|"PDO Prepared Statements + InnoDB Tx"| DB["MySQL 8.0 (InnoDB + Composite Index)"]
```

### Đặc điểm phân bổ tải với 100 CCU
Trong kịch bản thực tế tại ĐH Thủy Lợi (ví dụ giờ cao điểm đầu kỳ hoặc trước buổi thực hành), 100 CCU không gửi request liên tục mỗi mili-giây mà có chu kỳ thao tác (think time ~3–5 giây/request), tương đương khoảng **25–50 RPS (Requests Per Second)**, kèm các đợt **spike** khi nhiều sinh viên bấm "Đặt lịch" cùng lúc.

Các điểm nghẽn cổ chai (bottleneck) tiềm ẩn gồm:
1. **Nghẽn PHP Worker:** Apache `mod_php` (prefork) hoặc PHP-FPM cấu hình `max_children` quá thấp khiến request xếp hàng chờ, đẩy P95 vượt 300ms.
2. **Nghẽn biên dịch mã PHP:** Không bật OPcache khiến mỗi request phải đọc và biên dịch lại file `.php` từ ổ đĩa.
3. **Nghẽn truy vấn MySQL:** Thiếu Index trên cột ngày/giờ dẫn tới Full Table Scan; hoặc giữ Transaction quá lâu gây khóa hàng loạt (lock contention).
4. **Nghẽn CPU khi đăng nhập đồng thời:** Băm mật khẩu `bcrypt` với `cost` quá cao (ví dụ 13–14) tiêu tốn hàng trăm ms CPU mỗi lượt login.
5. **Tràn RAM khi Export Excel:** Tải toàn bộ bảng ghi vào mảng PHP hoặc dùng thư viện nặng gây OOM (Out of Memory) khi nhiều người xuất báo cáo cùng lúc.

---

## 2. Giải pháp Đảm bảo Độ trễ API P95 < 300ms

### 2.1. Tầng Web Server (Nginx) & PHP-FPM 8.x
- **Tách biệt tĩnh/động:** Nginx phục vụ trực tiếp HTML/CSS/JS/Icon bằng cơ chế event-driven (tốn rất ít RAM), chỉ chuyển `/api/*.php` sang PHP-FPM.
- **Nén dữ liệu & Cache trình duyệt:** Bật `gzip` cho JSON/CSS/JS giảm 60–75% dung lượng truyền tải; đặt `Cache-Control` cho file tĩnh để giảm số kết nối lặp lại.
- **Bật PHP OPcache:** Lưu bytecode đã biên dịch của PHP 8.x trên RAM, loại bỏ I/O đọc đĩa và chi phí parse PHP:
  ```ini
  opcache.enable=1
  opcache.memory_consumption=128
  opcache.interned_strings_buffer=16
  opcache.max_accelerated_files=10000
  opcache.validate_timestamps=0 ; Bật =1 ở local dev, =0 ở production (reload FPM khi deploy)
  ```
- **Tính toán Worker Pool (`php-fpm.conf`) cho VPS 2 GB RAM:**
  - Mỗi tiến trình PHP-FPM trung bình tiêu thụ ~25–35 MB RAM.
  - Dành ~600 MB cho PHP-FPM -> cấu hình `pm = dynamic`, `pm.max_children = 20`, `pm.start_servers = 6`, `pm.min_spare_servers = 4`, `pm.max_spare_servers = 10`, `pm.max_requests = 500` (tránh rò rỉ bộ nhớ dài hạn).
  - Với thời gian xử lý trung bình 30–50ms/request, 20 worker có thể xử lý lý thuyết **400–600 RPS**, dư sức gánh 100 CCU mà vẫn giữ P95 < 300ms.

### 2.2. Tầng Dữ liệu (MySQL InnoDB) & Indexing
- **Thiết kế Composite Index cho truy vấn kiểm tra lịch:**
  Truy vấn phổ biến nhất là kiểm tra các lịch đã đặt của một phòng trong một ngày/khoảng thời gian:
  ```sql
  CREATE INDEX idx_bookings_lab_time
  ON bookings (lab_id, start_time, end_time, status);
  ```
  Nhờ chỉ mục ghép này, MySQL sử dụng **Index Range Scan** thay vì quét toàn bảng, giữ thời gian truy vấn ở mức **< 5ms** ngay cả khi bảng `bookings` tăng lên hàng trăm nghìn bản ghi.
- **Tối ưu cấu hình InnoDB & Kết nối PDO:**
  - Đặt `innodb_buffer_pool_size = 512M` (trên VPS 2 GB RAM) để toàn bộ index và dữ liệu nóng nằm trên RAM.
  - Đặt `max_connections = 150` trong MySQL và **không** giữ kết nối mở lâu; PHP đóng kết nối ngay khi trả JSON (hoặc dùng connection ngắn gọn trong PHP-FPM).
  - Luôn dùng `PDO::ATTR_EMULATE_PREPARES => false` để tận dụng Native Prepared Statements của MySQL.

### 2.3. Tầng Cache Dữ liệu Nóng (Read-Heavy Optimization)
Trong hệ thống đặt lịch, **~70–80% lưu lượng là đọc** (xem danh sách phòng, xem khung giờ khả dụng).
- **APCu (In-Memory Local Cache):** Cache danh sách phòng Lab (`labs`), cấu hình ca học (`time_slots`) trong 60–300 giây. Request đọc danh mục không cần chạm vào MySQL, thời gian phản hồi **< 10ms**.
- **HTTP ETag / Conditional Request:** Hỗ trợ header `ETag` cho danh sách phòng tĩnh để trình duyệt nhận `304 Not Modified` khi dữ liệu không thay đổi.

---

## 3. Giải pháp Chống Nghẽn Cổ Chai & Trùng Lịch (100 CCU Concurrency)

Khi nhiều người dùng gửi yêu cầu đặt **cùng một phòng Lab** trong **cùng khung giờ** tại cùng một thời điểm, việc kiểm tra `SELECT` trước rồi `INSERT` sau (Check-Then-Act) sẽ gây lỗi **Race Condition** (cả 2 đều thấy phòng trống và cùng chèn thành công).

### Quy trình xử lý Transaction & Khóa bi quan (Pessimistic Locking)

```mermaid
sequenceDiagram
    participant A as User A (API)
    participant B as User B (API)
    participant DB as MySQL InnoDB

    A->>DB: BEGIN TRANSACTION
    B->>DB: BEGIN TRANSACTION
    A->>DB: SELECT id FROM labs WHERE id = ? FOR UPDATE
    Note over DB: User A giữ Row Lock trên phòng Lab #1
    B->>DB: SELECT id FROM labs WHERE id = ? FOR UPDATE
    Note over B,DB: User B chờ (vài ms) vì Lock theo đúng 1 dòng phòng
    A->>DB: SELECT COUNT(*) FROM bookings WHERE lab_id=? AND status IN ('pending','approved') AND start_time < ? AND end_time > ?
    A->>DB: INSERT INTO bookings (...)
    A->>DB: COMMIT
    Note over DB: Giải phóng Row Lock
    DB-->>B: Trả Lock cho User B
    B->>DB: Kiểm tra trùng lịch -> Phát hiện đã có lịch của User A
    B->>DB: ROLLBACK
    B-->>B: Trả HTTP 409 Conflict (JSON UTF-8)
```

### Tại sao khóa trên bảng cha `labs` (`SELECT ... FOR UPDATE`)?
1. **Chống Phantom Read hoàn toàn:** Nếu bảng `bookings` chưa có dòng nào trong khung giờ đó, khóa `FOR UPDATE` trên `bookings` có thể không khóa được dòng mới sắp chèn (hoặc gây Gap Lock rộng dễ Deadlock). Khóa dòng tương ứng trong bảng `labs` (`WHERE id = :lab_id FOR UPDATE`) sẽ tuần tự hóa **chỉ các request cùng đặt vào phòng đó**, trong khi các request đặt **phòng khác** vẫn chạy song song bình thường!
2. **Giữ Transaction cực ngắn:** Mọi bước validate định dạng ISO 8601, kiểm tra phân quyền, parse JSON phải thực hiện **trước** `BEGIN`. Bên trong Transaction chỉ thực hiện đúng 3 câu lệnh SQL (~3–10ms), giảm tối đa thời gian chờ lock.
3. **Tránh Deadlock:** Mỗi request chỉ khóa duy nhất 1 `lab_id` (hoặc khóa theo thứ tự tăng dần `ORDER BY id ASC` nếu đặt nhiều phòng), kết hợp thiết lập `innodb_lock_wait_timeout = 5` để không treo kết nối.

---

## 4. Tối ưu Nghiệp vụ Trọng tâm & Bảo mật

### 4.1. Export Excel chuẩn tiếng Việt dưới 2 giây
- **Chiến lược Stream trực tiếp (`php://output`):** Không gom toàn bộ dữ liệu vào mảng PHP rồi mới render.
- **Định dạng tối ưu:**
  - Với CSV mở trực tiếp bằng Microsoft Excel: xuất **UTF-8 BOM (`\xEF\xBB\xBF`)** ở đầu luồng giúp Excel nhận diện chính xác 100% tiếng Việt có dấu, tốc độ xuất 10.000 dòng chỉ mất **~100–300ms**.
  - Với `.xlsx` gốc: sử dụng thư viện streaming (như `OpenSpout`) kết hợp truy vấn unbuffered (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false`), giữ mức tiêu thụ RAM ổn định < 16 MB và thời gian hoàn thành **< 2 giây**.
- **Giới hạn truy vấn:** Bắt buộc lọc theo khoảng ngày (`from`, `to` định dạng ISO 8601) để tránh quét toàn bộ lịch sử nhiều năm.

### 4.2. Cân bằng Bảo mật & Hiệu năng dưới tải 100 CCU
| Mối đe dọa | Biện pháp kỹ thuật | Lưu ý hiệu năng |
| :--- | :--- | :--- |
| **SQL Injection** | 100% PDO Prepared Statements (`ATTR_EMULATE_PREPARES => false`) | Tái sử dụng execution plan, không tăng độ trễ |
| **Password Brute-force & CPU Bottleneck** | `password_hash($pw, PASSWORD_BCRYPT, ['cost' => 10])` | `cost=10` tốn ~60–80ms/login, an toàn mà không làm treo CPU khi 100 user đăng nhập đồng thời |
| **XSS (Cross-Site Scripting)** | Escape đầu ra HTML (`htmlspecialchars` / `textContent` ở JS), header `X-Content-Type-Options: nosniff` | Xử lý tức thì tại biên tầng giao diện |
| **CSRF** | CSRF Token đồng bộ theo Session + Cookie `HttpOnly; SameSite=Lax` (hoặc JWT Bearer Header) | Không phát sinh truy vấn DB bổ sung nếu dùng HMAC/Session |
| **DoS / Spam đặt lịch** | Nginx `limit_req_zone` (VD: 10 req/s/IP cho `/api/bookings`) | Chặn spam ngay tại tầng Nginx trước khi chạm PHP/MySQL |

---

## 5. Chuẩn hóa Giao tiếp API & Độ sẵn sàng (Uptime >= 99.5%)

### 5.1. Chuẩn JSON UTF-8 & Thời gian ISO 8601
- Header phản hồi bắt buộc:
  `Content-Type: application/json; charset=utf-8`
- Encode PHP: `json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`
- Định dạng thời gian thống nhất: `YYYY-MM-DDTHH:mm:ss+07:00` (VD: `2026-12-02T13:30:00+07:00`).
- Mẫu phản hồi lỗi xung đột lịch (`HTTP 409 Conflict`):
  ```json
  {
    "status": "error",
    "code": "BOOKING_CONFLICT",
    "message": "Phòng Lab A2-301 đã được đặt trong khung giờ 2026-12-02T13:30:00+07:00 đến 2026-12-02T15:30:00+07:00.",
    "timestamp": "2026-12-02T13:05:12+07:00"
  }
  ```

### 5.2. Đảm bảo Uptime >= 99.5% & Khả năng mở rộng
- **Tự phục hồi dịch vụ:** Systemd cấu hình `Restart=always` cho `nginx`, `php8.2-fpm`, `mysql`.
- **Healthcheck Endpoint (`/api/health.php`):** Kiểm tra kết nối PHP-FPM và thực thi `SELECT 1` tới MySQL, dùng cho UptimeRobot hoặc script giám sát nội bộ.
- **Log Rotation:** Cấu hình `logrotate` cho log Nginx, PHP-FPM và MySQL slow-query log nhằm tránh đầy dung lượng ổ đĩa VPS.
- **Lộ trình mở rộng (Scale-up / Scale-out):**
  - **Giai đoạn 1 (100–300 CCU):** Single VPS (2 vCPU / 2–4 GB RAM) + Nginx + PHP-FPM + APCu + MySQL InnoDB.
  - **Giai đoạn 2 (500+ CCU):** Tách Database sang VPS riêng, thay APCu bằng **Redis** dùng chung cho nhiều node PHP-FPM sau Load Balancer (Nginx/HAProxy).

---

## 6. Kịch bản Kiểm thử Tải (Load Testing Acceptance)

Sử dụng **k6** (lưu script trong `tests/`) để kiểm chứng trước khi nghiệm thu đồ án:

- **Cấu hình giả lập:** Tăng dần lên **100 VUs (Virtual Users)** duy trì trong 3–5 phút.
- **Tỷ lệ luồng nghiệp vụ:**
  - `70%` `GET /api/bookings.php` (xem lịch phòng theo ngày/tuần).
  - `20%` `POST /api/bookings.php` (đặt lịch, cố tình tạo tranh chấp vào cùng 1 phòng để kiểm tra Transaction).
  - `10%` `POST /api/login.php` & `GET /api/export.php` (đăng nhập và xuất Excel).
- **Ngưỡng đạt (Pass Criteria):**
  - `http_req_duration` ở phân vị **P95 < 300ms**.
  - Tỷ lệ lỗi hệ thống (`5xx`) **= 0%** (các yêu cầu đặt trùng hợp lệ phải trả về `409 Conflict`, không phải `500`).
  - Số bản ghi trùng khung giờ trên cùng `lab_id` trong DB **= 0**.
  - Thời gian hoàn thành `GET /api/export.php` **< 2000ms**.
