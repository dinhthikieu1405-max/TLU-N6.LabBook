# TLU-LabBook — Hệ thống Đặt lịch Phòng Thực hành (ĐH Thủy Lợi)

[![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?logo=php&logoColor=white)](#kiến-trúc-công-nghệ)
[![MySQL](https://img.shields.io/badge/MySQL-8.0%20InnoDB-4479A1?logo=mysql&logoColor=white)](#kiến-trúc-công-nghệ)
[![Web Server](https://img.shields.io/badge/Server-Nginx%20%2F%20Apache-009639)](#kiến-trúc-công-nghệ)
[![Target CCU](https://img.shields.io/badge/Target-100%20CCU%20%7C%20P95%20%3C%20300ms-success)](#bảng-checklist-3-trụ-cột-rà-soát-dự-án)

> Đồ án môn **Quản lý dự án CNTT** — Hệ thống quản lý và đặt lịch phòng thực hành trường **Đại học Thủy Lợi (TLU)**, thiết kế tối ưu hiệu năng nhằm đảm bảo chịu tải **100 người dùng đồng thời (CCU)** ổn định, không gián đoạn và không xảy ra xung đột trùng lịch.

---

## 1. Tổng quan dự án

**TLU-LabBook** giải quyết bài toán đăng ký, điều phối và theo dõi lịch sử dụng phòng máy/phòng thực hành tại ĐH Thủy Lợi theo thời gian thực dành cho Sinh viên (SV), Giảng viên (GV) và Quản trị viên (Admin).

### Mục tiêu cốt lõi
- **Tính toàn vẹn dữ liệu tuyệt đối:** Loại bỏ triệt để tình trạng đặt trùng phòng/trùng ca (race condition) khi nhiều người dùng nhấn đặt lịch cùng thời điểm.
- **Hiệu năng cao, chi phí tối ưu:** Phục vụ tối thiểu **100 CCU**, độ trễ API **P95 < 300ms**, độ sẵn sàng **Uptime >= 99.5%** trên hạ tầng VPS phổ thông.
- **Chuẩn hóa & Dễ bảo trì:** API RESTful trả về JSON UTF-8 chuẩn hóa, mốc thời gian theo chuẩn ISO 8601, tách biệt rõ ràng giữa tầng giao diện, tầng xử lý nghiệp vụ và tầng dữ liệu.

Xem phân tích chuyên sâu về tối ưu hiệu năng và chống nghẽn cổ chai tại: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

---

## 2. Kiến trúc công nghệ

| Thành phần | Công nghệ sử dụng | Vai trò & Lý do lựa chọn |
| :--- | :--- | :--- |
| **Frontend** | HTML5, CSS3, Vanilla JS (ES6+) / Bootstrap | Giao diện nhẹ, phản hồi nhanh, giảm dung lượng tải (bundle nhỏ), giao tiếp bất đồng bộ qua `fetch` API. |
| **Backend** | PHP 8.x (OPcache + JIT enabled) | Hiệu năng xử lý request nhanh, cú pháp hiện đại (strict types, attributes), tương thích tốt cả XAMPP lẫn VPS Linux. |
| **Database** | MySQL 8.0 / MariaDB (InnoDB Engine) | Hỗ trợ ACID Transaction, Row-level Locking (`SELECT ... FOR UPDATE`), Composite Index tối ưu truy vấn khung giờ. |
| **Web Server** | Nginx + PHP-FPM (Production) / Apache (Dev) | Nginx xử lý I/O bất đồng bộ (event-driven), tách tĩnh/động giúp gánh 100 CCU tốn ít RAM hơn Apache prefork. |
| **Chuẩn giao tiếp** | REST API — JSON (`UTF-8`), ISO 8601 | Đồng bộ định dạng dữ liệu đa nền tảng, hỗ trợ múi giờ `+07:00` nhất quán. |

---

## 3. Cấu trúc thư mục dự án

```text
TLU-N6.LabBook/
├── docs/                       # Tài liệu kiến trúc, đặc tả API, kiểm thử tải
│   └── ARCHITECTURE.md         # Phân tích giải pháp P95 < 300ms & chịu tải 100 CCU
├── database/                   # Script SQL khởi tạo schema, index, dữ liệu mẫu (seed)
├── backend/
│   ├── config/                 # Cấu hình kết nối DB (PDO), biến môi trường, hằng số hệ thống
│   └── api/                    # Các endpoint RESTful API (auth, labs, bookings, export)
├── frontend/                   # Giao diện người dùng (HTML, CSS, JS)
├── tests/                      # Kịch bản kiểm thử chức năng & tải (k6 / JMeter / PHPUnit)
└── README.md                   # Tài liệu tổng quan và Checklist 3 trụ cột dự án
```

---

## 4. Hướng dẫn cài đặt

### Phương án A: Môi trường phát triển Local (XAMPP)

1. **Chuẩn bị môi trường:**
   - Cài đặt [XAMPP](https://www.apachefriends.org/) phiên bản hỗ trợ **PHP 8.1+**.
   - Khởi động **Apache** và **MySQL** trong XAMPP Control Panel.
2. **Clone mã nguồn vào `htdocs`:**
   ```bash
   cd C:\xampp\htdocs
   git clone <repository-url> TLU-N6.LabBook
   ```
3. **Cấu hình PHP OPcache (khuyến nghị để mô phỏng hiệu năng):**
   Mở `C:\xampp\php\php.ini` và kiểm tra:
   ```ini
   zend_extension=opcache
   opcache.enable=1
   opcache.memory_consumption=128
   opcache.max_accelerated_files=10000
   ```
4. **Khởi tạo cơ sở dữ liệu:**
   - Truy cập `http://localhost/phpmyadmin` hoặc dùng MySQL CLI.
   - Tạo database `tlu_labbook` với collation `utf8mb4_unicode_ci`.
   - Import file SQL trong thư mục `database/` (khi được bổ sung).
5. **Cấu hình kết nối & chạy thử:**
   - Cập nhật thông số DB (`host`, `dbname`, `username`, `password`) trong `backend/config/`.
   - Mở trình duyệt tại `http://localhost/TLU-N6.LabBook/frontend/`.

---

### Phương án B: Môi trường Production (VPS Ubuntu + Nginx + PHP-FPM)

> Khuyến nghị cấu hình tối thiểu: **2 vCPU, 2 GB RAM, 20 GB SSD** (Ubuntu 22.04/24.04 LTS) để đáp ứng thoải mái 100 CCU với chi phí thấp.

1. **Cài đặt Nginx, PHP 8.x FPM và MySQL:**
   ```bash
   sudo apt update && sudo apt install -y nginx mysql-server php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-xml php8.2-zip
   ```
2. **Triển khai mã nguồn:**
   ```bash
   sudo mkdir -p /var/www/tlu-labbook
   sudo git clone <repository-url> /var/www/tlu-labbook
   sudo chown -R www-data:www-data /var/www/tlu-labbook
   ```
3. **Cấu hình Virtual Host Nginx (`/etc/nginx/sites-available/tlu-labbook`):**
   ```nginx
   server {
       listen 80;
       server_name labbook.tlu.edu.vn; # Thay bằng domain hoặc IP VPS

       root /var/www/tlu-labbook/frontend;
       index index.html;

       # Nén Gzip giảm dung lượng phản hồi
       gzip on;
       gzip_types text/plain text/css application/json application/javascript;

       # Cache tài nguyên tĩnh tại trình duyệt
       location ~* \.(css|js|png|jpg|jpeg|svg|ico)$ {
           expires 7d;
           add_header Cache-Control "public, immutable";
       }

       # Chuyển tiếp request API sang PHP-FPM
       location /api/ {
           alias /var/www/tlu-labbook/backend/api/;
           try_files $uri $uri/ =404;

           location ~ \.php$ {
               include fastcgi_params;
               fastcgi_param SCRIPT_FILENAME $request_filename;
               fastcgi_pass unix:/run/php/php8.2-fpm.sock;
           }
       }
   }
   ```
4. **Kích hoạt cấu hình & khởi động lại dịch vụ:**
   ```bash
   sudo ln -s /etc/nginx/sites-available/tlu-labbook /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   sudo systemctl enable --now php8.2-fpm mysql
   ```

---

## 5. Bảng Checklist 3 trụ cột rà soát dự án

### Trụ cột 1: Công nghệ lõi & Chuẩn hóa

| STT | Hạng mục kiểm tra | Tiêu chuẩn áp dụng | Trạng thái |
| :-: | :--- | :--- | :-: |
| 1.1 | **Chuẩn hóa dữ liệu JSON** | Toàn bộ API thiết lập header `Content-Type: application/json; charset=utf-8`, sử dụng `JSON_UNESCAPED_UNICODE` giữ nguyên tiếng Việt có dấu, cấu trúc envelope thống nhất (`status`, `data`, `message`, `meta`). | [ ] |
| 1.2 | **Chuẩn hóa thời gian ISO 8601** | Lưu trữ UTC hoặc `+07:00` nhất quán trong DB; mọi payload API vào/ra tuân thủ định dạng `YYYY-MM-DDTHH:mm:ss+07:00` (VD: `2026-12-02T08:00:00+07:00`). | [ ] |
| 1.3 | **Chống đặt trùng lịch (ACID)** | Sử dụng `MySQL InnoDB Transaction` kết hợp mức cô lập phù hợp và khóa dòng `SELECT ... FOR UPDATE` trên khung giờ/phòng để chặn tuyệt đối race condition khi đặt lịch đồng thời. | [ ] |

### Trụ cột 2: Hạ tầng & Kiến trúc

| STT | Hạng mục kiểm tra | Tiêu chuẩn áp dụng | Trạng thái |
| :-: | :--- | :--- | :-: |
| 2.1 | **Khả năng chịu tải 100 CCU** | Kiểm thử tải (Load Test) bằng k6/JMeter với 100 Virtual Users đồng thời không xuất hiện lỗi HTTP 5xx hoặc treo kết nối (connection pool exhaustion). | [ ] |
| 2.2 | **Độ trễ API P95 < 300ms** | 95% số lượng request API có thời gian phản hồi dưới `300ms` nhờ bật PHP OPcache, đánh Composite Index cho truy vấn lịch và tối ưu `php-fpm` worker. | [ ] |
| 2.3 | **Độ sẵn sàng Uptime >= 99.5%** | Cấu hình Nginx + PHP-FPM tự động phục hồi (restart on failure), healthcheck endpoint `/api/health.php`, log rotation tránh đầy ổ đĩa. | [ ] |
| 2.4 | **Tối ưu chi phí Server** | Kiến trúc tinh gọn (Monolith tối ưu, không lạm dụng microservice nặng nề), vận hành mượt trên VPS 2 vCPU / 2 GB RAM. | [ ] |
| 2.5 | **Bảo mật ứng dụng** | - **SQLi:** 100% dùng PDO Prepared Statements (`ATTR_EMULATE_PREPARES => false`).<br>- **XSS:** Escape dữ liệu đầu ra trên UI (`textContent` / `htmlspecialchars`), thiết lập CSP.<br>- **CSRF:** Xác thực CSRF Token / `SameSite=Lax|Strict` cho session hoặc Bearer Token.<br>- **Mật khẩu:** Băm bằng `password_hash(..., PASSWORD_BCRYPT)` (hoặc Argon2id). | [ ] |
| 2.6 | **Khả năng mở rộng** | Tách lớp `config/`, `api/`, hỗ trợ thêm Redis/APCu cache cho danh mục phòng và nâng cấp Read Replica nếu số lượng CCU vượt 500+. | [ ] |

### Trụ cột 3: Nghiệp vụ & UI

| STT | Hạng mục kiểm tra | Tiêu chuẩn áp dụng | Trạng thái |
| :-: | :--- | :--- | :-: |
| 3.1 | **Đăng nhập & Phân quyền (RBAC)** | Phân tách 3 vai trò rõ ràng: **Sinh viên (SV)** (xem/đặt lịch nhóm thực hành), **Giảng viên (GV)** (đặt lịch giảng dạy/ưu tiên), **Admin** (duyệt lịch, quản lý phòng, cấu hình ca học, thống kê). | [ ] |
| 3.2 | **Đặt lịch phòng Lab thời gian thực** | Giao diện lịch trực quan theo ngày/tuần/phòng; cập nhật trạng thái trống/đã đặt theo thời gian thực (polling nhẹ hoặc SSE/reload tức thì sau thao tác), báo xung đột ngay lập tức. | [ ] |
| 3.3 | **Export Excel chuẩn tiếng Việt < 2s** | Xuất báo cáo lịch sử dụng phòng (`.xlsx` hoặc `.csv` có BOM UTF-8 `\xEF\xBB\xBF`) hiển thị đúng font tiếng Việt trên Microsoft Excel, thời gian xuất < `2 giây` nhờ truy vấn stream dữ liệu theo batch. | [ ] |
