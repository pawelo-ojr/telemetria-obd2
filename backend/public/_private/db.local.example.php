<?php
/**
 * db.local.example.php – szablon konfiguracji bazy danych.
 *
 * Niektóre hostingi mają open_basedir ograniczony do public_html, więc PHP
 * nie może czytać katalogu obok docroota. Sekrety trzymamy w katalogu `_private`
 * wewnątrz aplikacji, zablokowanym przez `_private/.htaccess`.
 *
 * Na hostingu i lokalnie utwórz obok plik o nazwie `db.local.php`
 * i uzupełnij w nim wartości.
 *
 * Plik _private/db.local.php jest ignorowany przez git i nie może trafić
 * do repozytorium. Nie twórz w `_private` żadnych kopii zapasowych
 * (*.bak, *~, *.orig) — to one najczęściej wyciekają przez HTTP.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', '');
define('DB_USER', '');
define('DB_PASS', '');
define('DB_PORT', 3306);

// Token aplikacji mobilnej (nagłówek X-App-Token w api/mobile_updates.php).
// Musi być niezależny od api_key ESP32. Wygeneruj długi losowy ciąg, np.:
//   openssl rand -hex 32
// define('MOBILE_APP_TOKEN', 'tu-wklej-token');
