-- ============================================================
--  Migracja: indeksy dla widoku zbiorczego telemetrii
--  Import: mysql -u root -p < migrations/004_add_telemetry_overview_indexes.sql
--  lub przez phpMyAdmin: Import -> wybierz ten plik
--
--  Indeks (trip, id) przyspiesza pobieranie wierszy jednej trasy
--  w kolejności zapisu, a (recorded_at, trip) — wstępne filtrowanie
--  po czasie, jeśli w przyszłości wróci zakres dat.
--  Migracja nie zmienia logiki przyjmowania danych z ESP32.
-- ============================================================

USE auth_system;

ALTER TABLE telemetry_records
    ADD KEY idx_telemetry_trip_id (trip, id),
    ADD KEY idx_telemetry_recorded_trip (recorded_at, trip);
