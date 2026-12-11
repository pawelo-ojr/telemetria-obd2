-- ============================================================
--  schema.sql – pełny schemat bazy dla świeżej instalacji.
--
--  Import:
--    mysql -u root -p < backend/schema.sql
--
--  Dla istniejącej bazy używaj plików z backend/migrations/.
--  Plik nie zawiera żadnych danych użytkowników ani przejazdów.
-- ============================================================

CREATE DATABASE IF NOT EXISTS auth_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE auth_system;

-- ------------------------------------------------------------
--  Użytkownicy panelu
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    username    VARCHAR(50)  NOT NULL,
    email       VARCHAR(255) NULL DEFAULT NULL,
    password    VARCHAR(255) NOT NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  Historia logowań
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_history (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT          NULL,
    username    VARCHAR(50)  NOT NULL,
    ip_address  VARCHAR(45)  NOT NULL,
    user_agent  VARCHAR(512) NOT NULL DEFAULT '',
    browser     VARCHAR(100) NOT NULL DEFAULT '',
    platform    VARCHAR(100) NOT NULL DEFAULT '',
    country     VARCHAR(100) NULL,
    region      VARCHAR(100) NULL,
    city        VARCHAR(100) NULL,
    latitude    DECIMAL(10, 7) NULL,
    longitude   DECIMAL(10, 7) NULL,
    status      ENUM('success', 'failed') NOT NULL DEFAULT 'success',
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_login_history_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX idx_login_history_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
--  Pomiary telemetrii OBD-II
--
--  Uwaga: kolumna bat_mv została usunięta w migracji 003.
--  Ten schemat od razu odzwierciedla stan finalny.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS telemetry_records (
    id              BIGINT UNSIGNED   AUTO_INCREMENT PRIMARY KEY,
    device_id       VARCHAR(64)       NOT NULL,
    trip            INT UNSIGNED      NOT NULL,
    recorded_at     DATETIME          NULL,
    raw_timestamp   VARCHAR(32)       NOT NULL,
    is_time_synced  TINYINT(1)        NOT NULL DEFAULT 0,
    rpm             SMALLINT UNSIGNED NOT NULL,
    speed_kmh       TINYINT UNSIGNED  NOT NULL,
    throttle_pct    TINYINT UNSIGNED  NOT NULL,
    map_kpa         TINYINT UNSIGNED  NOT NULL,
    coolant_c       SMALLINT          NOT NULL,
    ecu_v           DECIMAL(4,2)      NOT NULL,
    received_at     TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_telemetry_device_recorded (device_id, recorded_at),
    KEY idx_telemetry_device_trip (device_id, trip),
    KEY idx_telemetry_received (received_at),
    KEY idx_telemetry_trip_id (trip, id),
    KEY idx_telemetry_recorded_trip (recorded_at, trip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
