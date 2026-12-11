-- ============================================================
--  Migracja dla istniejących instalacji: tabela login_history
--  Import: mysql -u root -p < migrations/001_create_login_history.sql
--  lub przez phpMyAdmin: Import -> wybierz ten plik
-- ============================================================

USE auth_system;

CREATE TABLE IF NOT EXISTS login_history (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT          NULL,
    username    VARCHAR(50)  NOT NULL,
    ip_address  VARCHAR(45)  NOT NULL,           -- IPv4 lub IPv6
    user_agent  VARCHAR(512) NOT NULL DEFAULT '',
    browser     VARCHAR(100) NOT NULL DEFAULT '', -- np. "Chrome 126"
    platform    VARCHAR(100) NOT NULL DEFAULT '', -- np. "Windows", "Android"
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
