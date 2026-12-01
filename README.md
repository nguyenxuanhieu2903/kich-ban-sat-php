# Website Quản Lý & Đặt Lịch Kịch Bản Sát (Jubensha)

Website triển khai trực tuyến: http://kichbansat.wuaze.com/

---

## 1. Giới thiệu dự án

Dự án xây dựng hệ thống website quản lý và đặt lịch chơi nhập vai **Kịch Bản Sát (Jubensha)** cho trung tâm giải trí, thay thế quy trình nhận đặt chỗ thủ công qua tin nhắn.

- **Công nghệ Front-end:** HTML5, CSS3, JavaScript thuần (ES6 Modules), Fetch API, không sử dụng framework.
- **Công nghệ Back-end:** PHP 8.3 thuần (kiến trúc MVC phân tầng theo miền nghiệp vụ, PDO Prepared Statements), không sử dụng framework.
- **Cơ sở dữ liệu:** MySQL 8.4 / MariaDB (`utf8mb4_unicode_ci`, InnoDB, 23 bảng nghiệp vụ).
- **Mục tiêu chính:** Số hóa danh mục 42 kịch bản, tự động hóa quy trình tạo phòng, ghép nhóm, tính giá vé theo khung giờ và ưu đãi, quản lý đặt cọc/hoàn cọc, điều phối phòng vật lý và Quản trò (DM) có chống trùng lịch.

---

## 2. Phân tích hệ thống

### 2.1. Đối tượng sử dụng và phân quyền

| Vai trò | Phạm vi chức năng chính |
| :--- | :--- |
| **Khách vãng lai (Guest)** | Xem trang chủ, tìm kiếm và lọc 42 kịch bản theo thể loại/sĩ số/độ tuổi 18+, xem chi tiết kịch bản, bảng giá, quy định, đăng ký tài khoản, đăng nhập và khôi phục mật khẩu OTP. |
| **Người chơi (Player)** | Xem sảnh ghép phòng, tạo phòng mới (công khai/riêng tư), tham gia ghép phòng (hỗ trợ đặt nhiều ghế), đề xuất và biểu quyết khung giờ, nộp cọc 50.000đ/ghế trong hạn 2 giờ, rời phòng (khóa khi ca đang diễn ra), yêu cầu hoàn cọc, tải ảnh thẻ HSSV và đánh giá sau ca chơi. |
| **Quản trò (DM)** | Xem lịch ca được phân công, xác nhận hoặc từ chối nhận ca, bắt đầu buổi chơi, ghi nhận vắng mặt, kết thúc buổi chơi, xác nhận tất toán tại quầy và duyệt thẻ HSSV trực tiếp. |
| **Quản trị viên (Admin)** | Xem bảng điều khiển doanh thu và thống kê vận hành, điều phối phòng vật lý và Quản trò (chặn trùng lịch), khóa lịch phòng cho khách đặt trực tiếp, xét duyệt hoàn tiền cọc (2 bước duyệt và xác nhận chuyển khoản), duyệt thẻ HSSV, quản lý kịch bản/giá/khuyến mãi và xem nhật ký kiểm toán. |

### 2.2. Quy trình nghiệp vụ cốt lõi

```text
Khám phá kịch bản -> Tạo / Ghép phòng -> Đề xuất & Chốt khung giờ
-> Khóa phòng vật lý (đệm 30 phút) & Chốt giá vé -> Nộp cọc 50.000đ/ghế (hạn 2 giờ)
-> Admin phân công DM -> DM bắt đầu & kết thúc ca chơi -> Tất toán phần còn lại -> Thống kê doanh thu
```

- **Định giá & khuyến mãi:** Bảng giá theo khung ngày (09:00–19:59) và tối (từ 20:00). Ưu đãi Thứ Ba giảm 30% (đặt trước 24 giờ, khung 09:00–19:00) hoặc ưu đãi HSSV giảm 20.000đ/người (Thứ 2–Thứ 5, khung 09:00–19:00 khi thẻ đã duyệt); không cộng dồn, hệ thống tự chọn mức có lợi hơn.
- **Chính sách cọc & hoàn cọc:** Cọc 50.000đ/ghế; hủy trước giờ chơi từ 24 giờ trở lên đủ điều kiện gửi yêu cầu hoàn cọc để Quản trị viên xét duyệt; khóa rời phòng khi ca chơi đang diễn ra.

---

## 3. Kiến trúc tổng quát

Hệ thống tổ chức theo **kiến trúc 3 tầng Same-Origin** qua một điểm vào duy nhất (`backend/public/index.php`):

```text
[Trình duyệt: HTML5 / CSS3 / JS ES6 Modules]
                    |
          HTTP(S) / JSON (Same-Origin)
                    v
[Tầng Back-end: PHP 8.3 Front Controller]
   ├── Static Router      -> Phục vụ trang giao diện trong frontend/
   └── API Router (/api/v1/*)
        ├── Middleware    -> CORS -> Rate Limit -> CSRF -> Auth/RBAC
        ├── Features (10) -> Controller -> Service -> Repository
        └── Infrastructure-> PDO ConnectionFactory & TransactionManager
                    |
         PDO Prepared Statements
                    v
[Tầng CSDL: MySQL 8.4 / MariaDB — 23 bảng nghiệp vụ]
```

**Các cơ chế bảo mật chính:**
- **Chống SQL Injection:** 100% truy vấn dùng PDO Prepared Statements, tắt chế độ giả lập Prepared Statements và ràng buộc kiểu dữ liệu tường minh.
- **Xác thực & phiên:** Băm mật khẩu một chiều bằng Bcrypt, tái tạo mã phiên sau khi đăng nhập, cookie đặt `HttpOnly` và `SameSite=Lax`.
- **Chống CSRF, XSS và IDOR:** Kiểm tra mã CSRF cho mọi yêu cầu ghi dữ liệu, thoát ký tự HTML khi xuất giao diện, kiểm tra quyền sở hữu tài nguyên và bảo vệ tệp ảnh thẻ HSSV ngoài thư mục công khai.
- **Toàn vẹn dữ liệu đồng thời:** Áp dụng giao dịch nguyên tử (Transaction) kết hợp khóa dòng đọc ghi khi ghép phòng và xét duyệt hoàn tiền.

---

## 4. Cấu trúc Source Code

```text
kich-ban-sat-php/
├── Dockerfile                         # Cấu hình đóng gói PHP 8.3 + PDO MySQL
├── docker-compose.yml                 # Chạy đồng thời MySQL 8.4 (3307) và App PHP (8000)
├── README.md                          # Giới thiệu, kiến trúc, ERD, triển khai và hướng dẫn sử dụng
├── backend/
│   ├── app/
│   │   ├── Core/                      # Application, Router, Request, Response, Middleware, Exceptions
│   │   ├── Features/                  # 10 miền nghiệp vụ độc lập (Controller -> Service -> Repository):
│   │   │                              #   Booking, DMManagement, GameCatalog, GameroomManagement,
│   │   │                              #   Identity, Notification, PaymentRefund, Pricing,
│   │   │                              #   Promotion, VenueScheduling
│   │   ├── Infrastructure/            # Kết nối PDO an toàn, BaseRepository, TransactionManager
│   │   └── Shared/                    # Enums trạng thái, AuditLogService, RoomSeatHelper
│   ├── bin/                           # cron.php (xử lý quá hạn định kỳ), seed.php (dữ liệu mẫu)
│   ├── bootstrap/app.php              # Nạp cấu hình .env và PSR-4 Fallback Autoloader
│   ├── config/                        # Cấu hình ứng dụng, CORS, CSDL, phiên
│   ├── database/
│   │   └── kich_ban_sat_v3_clean.sql  # Lược đồ chuẩn 23 bảng + dữ liệu khởi tạo
│   ├── public/index.php               # Front Controller phục vụ đồng thời Frontend và API
│   ├── routes/api.php                 # Khai báo toàn bộ các đầu mối REST API
│   ├── storage/                       # Lưu ảnh thẻ HSSV và phiên OTP có kiểm soát quyền truy cập
│   ├── tests/                         # Bộ kiểm thử tự động PHPUnit (Unit & Feature)
│   └── .env.example                   # Mẫu biến môi trường (không chứa mật khẩu thật)
└── frontend/
    ├── index.html                     # Trang chủ
    ├── pages/                         # 11 trang chức năng: scenarios, scenario-detail, info, auth,
    │                                  # lobby, create-room, room-detail, booking-status, profile,
    │                                  # dm-portal, admin-portal
    └── src/                           # api-client, logic nghiệp vụ, pages-js, styles, assets/images
```

---

## 5. Sơ đồ cơ sở dữ liệu (ERD)

Cơ sở dữ liệu `kich_ban_sat_v3` gồm **23 bảng nghiệp vụ** (kèm bảng `phinxlog` quản lý lịch sử migration):

```mermaid
erDiagram
    roles ||--o{ users : "role_id"
    users ||--o{ notifications : "user_id"
    users ||--o{ audit_logs : "user_id"
    users ||--o{ game_rooms : "creator_id"
    users ||--o{ room_participants : "user_id"
    users ||--o{ dm_assignments : "dm_user_id"
    users ||--o{ refunds : "reviewed_by"

    games ||--o{ game_configurations : "game_id"
    games ||--o{ game_prices : "game_id"
    games ||--o{ game_rooms : "game_id"
    game_configurations ||--o{ game_rooms : "game_configuration_id"

    venues ||--o{ physical_rooms : "venue_id"
    venues ||--o{ game_rooms : "target_venue_id"
    physical_rooms ||--o{ offline_room_blocks : "physical_room_id"
    physical_rooms ||--o{ sessions : "physical_room_id"

    promotions ||--o{ game_rooms : "price_promotion_id"
    promotions ||--o{ participant_price_snapshots : "promotion_id"

    game_rooms ||--o{ room_participants : "game_room_id"
    game_rooms ||--o{ schedule_proposals : "game_room_id"
    game_rooms ||--o{ dm_assignments : "game_room_id"
    game_rooms ||--o{ sessions : "game_room_id"

    schedule_proposals ||--o{ schedule_responses : "schedule_proposal_id"
    schedule_proposals ||--o{ sessions : "schedule_proposal_id"
    dm_assignments ||--o{ sessions : "dm_assignment_id"

    room_participants ||--o{ participant_price_snapshots : "room_participant_id"
    room_participants ||--o{ player_payments : "room_participant_id"
    player_payments ||--o{ payment_transactions : "player_payment_id"
    player_payments ||--o{ refunds : "player_payment_id"
```

**Phân nhóm 23 bảng nghiệp vụ:**
- **Người dùng & Hệ thống (5 bảng):** `roles`, `users`, `notifications`, `audit_logs`, `idempotency_records`.
- **Kịch bản, Giá & Khuyến mãi (5 bảng):** `games`, `game_configurations`, `game_prices`, `promotions`, `outbox_events`.
- **Phòng ghép & Thanh toán (6 bảng):** `game_rooms`, `room_participants`, `participant_price_snapshots`, `player_payments`, `payment_transactions`, `refunds`.
- **Địa điểm & Điều phối ca chơi (7 bảng):** `venues`, `physical_rooms`, `offline_room_blocks`, `dm_assignments`, `sessions`, `schedule_proposals`, `schedule_responses`.

*Ghi chú lưu trữ:* Đánh giá sau ca chơi được lưu trực tiếp trong `audit_logs` (gắn với mã ca chơi, dữ liệu sao/nhận xét ở cột JSON); mã khôi phục mật khẩu OTP được băm SHA-256 có thời hạn 10 phút, lưu tạm trong `backend/storage/` và ghi vết yêu cầu tại `audit_logs`.

---

## 6. Cách triển khai

### 6.1. Chạy cục bộ bằng Docker (khuyến nghị)

Yêu cầu đã cài và bật Docker Desktop.

```bash
git clone -b feat/truong-backend-stage3 https://github.com/nguyenxuanhieu2903/kich-ban-sat-php.git
cd kich-ban-sat-php
docker compose up -d --build
```

Sau 10–15 giây để MySQL 8.4 tự động nạp `backend/database/kich_ban_sat_v3_clean.sql`, truy cập:
- Website: `http://localhost:8000`
- Kiểm tra kết nối: `http://localhost:8000/api/v1/health`

Một số lệnh quản lý container:
```bash
docker compose ps
docker compose down
docker compose down -v && docker compose up -d --build
```

### 6.2. Chạy cục bộ trên Laragon / XAMPP (không dùng Docker)

Yêu cầu PHP 8.2+ (bật `pdo_mysql`, `mbstring`, `json`, `fileinfo`, `openssl`) và MySQL 8.0+ / MariaDB 10.6+.

1. Tạo cơ sở dữ liệu `kich_ban_sat_v3` với collation `utf8mb4_unicode_ci`.
2. Nhập tệp `backend/database/kich_ban_sat_v3_clean.sql` vào CSDL vừa tạo.
3. Sao chép `backend/.env.example` thành `backend/.env` và điền thông số kết nối:
   ```ini
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://127.0.0.1:8000
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=kich_ban_sat_v3
   DB_USERNAME=root
   DB_PASSWORD=
   ALLOWED_ORIGINS=http://127.0.0.1:8000,http://localhost:8000
   ```
4. Khởi chạy máy chủ tại thư mục gốc dự án:
   ```bash
   php -S 127.0.0.1:8000 -t backend/public backend/public/index.php
   ```
5. Mở trình duyệt truy cập `http://127.0.0.1:8000`.

### 6.3. Triển khai lên Shared Hosting (InfinityFree / Apache)

1. Tạo CSDL MySQL trên hosting và nhập tệp `backend/database/kich_ban_sat_v3_clean.sql`.
2. Tải hai thư mục `backend/` và `frontend/` (không tải `.git/`, `tests/`, `vendor/`) lên `htdocs/`.
3. Tạo tệp `htdocs/index.php` điều hướng vào `backend/public/index.php` và tệp `htdocs/.htaccess` chặn truy cập trực tiếp `backend/` và `.env`, đồng thời chuyển toàn bộ request qua `index.php`.
4. Tạo tệp `htdocs/backend/.env` với thông tin máy chủ CSDL do hosting cung cấp.

---

## 7. Hướng dẫn sử dụng website

### 7.1. Tài khoản mẫu có sẵn trong CSDL

| Vai trò | Email đăng nhập | Mật khẩu | Trang thao tác chính |
| :--- | :--- | :--- | :--- |
| **Quản trị viên (Admin)** | `nguyenxuanhieu@gmail.com` | `pass123456!` | `/pages/admin-portal.html` |
| **Quản trò (DM)** | `nguyenphamyhuynh@gmail.com` | `pass123456@` | `/pages/dm-portal.html` |
| **Người chơi (Player)** | `nguoichoi01@gmail.com` | `pass123456#` | `/pages/lobby.html` |

*(Trong CSDL mẫu có sẵn 50 tài khoản người chơi từ `nguoichoi01@gmail.com` đến `nguoichoi50@gmail.com` dùng chung mật khẩu `pass123456#`.)*

### 7.2. Thao tác nhanh theo từng vai trò

1. **Khách vãng lai:**
   - Mở trang chủ hoặc mục **Kho kịch bản** để tìm kiếm, lọc thể loại/độ khó và xem bảng giá tại mục **Bảng giá & Nội quy**.
   - Vào **Đăng nhập / Đăng ký** để tạo tài khoản mới hoặc khôi phục mật khẩu bằng Email + Số điện thoại + mã OTP.
2. **Người chơi:**
   - Sau khi đăng nhập, vào **Sảnh ghép phòng** để chọn phòng đang tuyển hoặc nhấn **Tạo phòng mới** để chọn kịch bản, khung giờ và tạm tính giá vé/tiền cọc.
   - Tại trang **Chi tiết phòng**, theo dõi danh sách thành viên, nộp cọc giữ chỗ 50.000đ/ghế trong hạn 2 giờ, rời phòng (khi ca chưa bắt đầu) hoặc gửi yêu cầu hoàn cọc khi đủ điều kiện.
   - Tại mục **Hồ sơ cá nhân**, cập nhật thông tin và tải ảnh thẻ HSSV để hưởng ưu đãi sau khi được duyệt.
3. **Quản trò (DM):**
   - Đăng nhập bằng tài khoản DM để vào **Cổng Quản Trò**, xác nhận nhận ca được phân công.
   - Khi buổi chơi diễn ra, bấm **Bắt đầu ca**, cập nhật ghi chú/vắng mặt nếu có, bấm **Kết thúc ca** và **Xác nhận tất toán** phần chi phí còn lại.
4. **Quản trị viên (Admin):**
   - Đăng nhập bằng tài khoản Admin để vào **Cổng Quản Trị**.
   - Theo dõi doanh thu thuần và trạng thái phòng tại **Tổng quan**; gán phòng vật lý/DM tại **Điều phối**; duyệt yêu cầu hoàn cọc tại **Duyệt Hoàn tiền**; duyệt thẻ HSSV tại **Người dùng**; cập nhật kịch bản/khuyến mãi và kiểm tra **Nhật ký hệ thống**.
