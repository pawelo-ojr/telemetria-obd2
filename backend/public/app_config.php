<?php
/**
 * app_config.php – lokalizuje i wczytuje sekrety bazy danych.
 *
 * Niektóre hostingi mają open_basedir ograniczony do public_html, więc PHP
 * nie może czytać katalogu obok docroota. Sekrety trzymamy w:
 *
 *   <docroot>/_private/db.local.php
 *
 * Katalog `_private` jest blokowany przez `_private/.htaccess` (Require all
 * denied), a plik ma rozszerzenie `.php` — nawet gdyby .htaccess nie działał,
 * serwer go wykona, a nie pokaże źródła.
 *
 * Lokalnie układ jest identyczny: katalog `backend/public` gra rolę docroota,
 * a konfiguracja leży w `backend/public/_private/db.local.php`.
 *
 * Nie ma fallbacku na `db.local.php` w katalogu głównym aplikacji.
 */

declare(strict_types=1);

/**
 * Zwraca oczekiwaną ścieżkę do pliku konfiguracji bazy.
 */
function app_db_config_path(): string
{
    return __DIR__ . '/_private/db.local.php';
}

/**
 * Wczytuje db.local.php, jeśli nie został jeszcze załadowany.
 *
 * @return bool true, gdy stałe DB_* są dostępne
 */
function load_app_config(): bool
{
    if (defined('DB_HOST')) {
        return true;
    }

    $configFile = app_db_config_path();

    if (!is_file($configFile)) {
        error_log('[config] Brak pliku konfiguracji bazy: ' . $configFile);
        return false;
    }

    require $configFile;

    return defined('DB_HOST');
}
