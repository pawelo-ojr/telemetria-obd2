-- ============================================================
--  Migracja: tabela telemetry_records dla endpointu CSV
--  Import: mysql -u root -p < migrations/002_create_telemetry_records.sql
--  lub przez phpMyAdmin: Import -> wybierz ten plik
--
--  Klucz UNIQUE (device_id, recorded_at) zapewnia idempotentność:
--  ponowiona paczka nie tworzy duplikatów. Wiersze bez synchronizacji
--  NTP mają recorded_at = NULL i nie podlegają deduplikacji (kompromis
--  zgodny z kontraktem ESP32).
-- ============================================================

USE auth_system;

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
    bat_mv          SMALLINT UNSIGNED NOT NULL,
    received_at     TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_telemetry_device_recorded (device_id, recorded_at),
    KEY idx_telemetry_device_trip (device_id, trip),
    KEY idx_telemetry_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
