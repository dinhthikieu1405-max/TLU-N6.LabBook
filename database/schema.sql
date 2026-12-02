-- ============================================================================
-- TLU-LabBook Database Schema (MySQL 8.0 / MariaDB InnoDB)
-- Hệ thống Đặt lịch Phòng Thực hành - Đại học Thủy Lợi
-- Chuẩn hóa: utf8mb4_unicode_ci, InnoDB Transaction, Composite Index, UNIQUE Key
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `tlu_labbook`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `tlu_labbook`;

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- 1. Bảng users: Lưu thông tin tài khoản Sinh viên, Giảng viên, Admin
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_code` VARCHAR(30) NOT NULL COMMENT 'Mã SV / Mã GV / Mã Admin',
    `full_name` VARCHAR(100) NOT NULL COMMENT 'Họ và tên đầy đủ (UTF-8)',
    `password_hash` VARCHAR(255) NOT NULL COMMENT 'Mật khẩu băm bcrypt (cost=10)',
    `role` ENUM('SV', 'GV', 'Admin') NOT NULL DEFAULT 'SV' COMMENT 'Phân quyền: SV, GV, Admin',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_user_code` (`user_code`),
    KEY `idx_users_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Bảng labs: Danh mục phòng thực hành / phòng máy
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `labs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `room_name` VARCHAR(50) NOT NULL COMMENT 'Tên / mã phòng (VD: A2-301)',
    `capacity` SMALLINT UNSIGNED NOT NULL COMMENT 'Sức chứa (số máy/chỗ ngồi)',
    `status` ENUM('active', 'maintenance') NOT NULL DEFAULT 'active' COMMENT 'Trạng thái phòng',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_labs_room_name` (`room_name`),
    KEY `idx_labs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Bảng bookings: Lịch đặt phòng thực hành theo ngày và ca học
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bookings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL COMMENT 'ID người đặt',
    `lab_id` INT UNSIGNED NOT NULL COMMENT 'ID phòng Lab',
    `booking_date` DATE NOT NULL COMMENT 'Ngày sử dụng (YYYY-MM-DD)',
    `shift_slot` VARCHAR(30) NOT NULL COMMENT 'Ca thực hành (VD: CA1, CA2, CA3, CA4)',
    `purpose` VARCHAR(255) NOT NULL COMMENT 'Mục đích sử dụng / Tên môn học',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Thời điểm tạo bản ghi',
    PRIMARY KEY (`id`),
    -- Ràng buộc chống đặt trùng lịch tuyệt đối ở tầng CSDL
    UNIQUE KEY `uq_booking_slot` (`lab_id`, `booking_date`, `shift_slot`),
    -- Composite Index tối ưu truy vấn GET lịch theo ngày và lọc theo phòng/ca (< 5ms)
    KEY `idx_bookings_date_lab` (`booking_date`, `lab_id`, `shift_slot`),
    -- Index tối ưu tra cứu lịch sử đặt của từng người dùng và sắp xếp export
    KEY `idx_bookings_user_date` (`user_id`, `booking_date`),
    KEY `idx_bookings_created_at` (`created_at`),
    CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_bookings_lab` FOREIGN KEY (`lab_id`) REFERENCES `labs` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- DỮ LIỆU MẪU (Seed Data)
-- Mật khẩu mặc định cho tất cả tài khoản mẫu: 123456
-- Hash bcrypt (cost=10): $2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa
-- ============================================================================

INSERT INTO `users` (`user_code`, `full_name`, `password_hash`, `role`) VALUES
    ('ADMIN01', 'Nguyễn Quản Trị', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'Admin'),
    ('GV001',   'TS. Trần Minh Tuấn', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'GV'),
    ('GV002',   'ThS. Lê Thị Hồng Nhung', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'GV'),
    ('2251170001', 'Phạm Đức Anh', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'SV'),
    ('2251170002', 'Nguyễn Thu Thảo', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'SV'),
    ('2251170003', 'Hoàng Văn Nam', '$2y$10$pCOwUUuPoHcWmT65sTIJmuVrSjnZA4AKrOqP9oxnMUO3YK.Kd7CWa', 'SV')
ON DUPLICATE KEY UPDATE
    `full_name` = VALUES(`full_name`),
    `role` = VALUES(`role`);

INSERT INTO `labs` (`room_name`, `capacity`, `status`) VALUES
    ('A2-301 (Lab Mạng & An ninh)', 45, 'active'),
    ('A2-302 (Lab Công nghệ Phần mềm)', 50, 'active'),
    ('C1-204 (Lab Khoa học Dữ liệu)', 40, 'active'),
    ('C5-102 (Lab IoT & Nhúng)', 35, 'maintenance')
ON DUPLICATE KEY UPDATE
    `capacity` = VALUES(`capacity`),
    `status` = VALUES(`status`);
