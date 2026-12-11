-- ============================================================
--  Migracja: usunięcie kolumny bat_mv z telemetry_records
--  Import: mysql -u root -p < migrations/003_drop_bat_mv.sql
--  lub przez phpMyAdmin: Import -> wybierz ten plik
--
--  Uwaga: operacja nieodwracalna. Przed wykonaniem na produkcji
--  zrób kopię tabeli, np.:
--    CREATE TABLE telemetry_records_backup
--        AS SELECT * FROM telemetry_records;
-- ============================================================

USE auth_system;

ALTER TABLE telemetry_records
    DROP COLUMN bat_mv;
