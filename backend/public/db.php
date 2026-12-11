<?php
/**
 * db.php – połączenie z bazą danych, sesja, funkcje pomocnicze.
 * Dołączany przez każdą stronę aplikacji.
 */

declare(strict_types=1);

require __DIR__ . '/app_config.php';

if (!load_app_config()) {
    error_log('Brak pliku konfiguracji bazy: ' . app_db_config_path());
    http_response_code(500);
    exit('Brak konfiguracji bazy danych. Skontaktuj się z administratorem.');
}

foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $const) {
    if (!defined($const)) {
        error_log('Niepełna konfiguracja bazy danych – brak stałej ' . $const);
        http_response_code(500);
        exit('Niepełna konfiguracja bazy danych.');
    }
}

// ---- Geolokalizacja wpisów historii logowań -----------------------------
// Wyszukiwanie odbywa się przez darmowe API ip-api.com (bez klucza).
// Ustaw GEO_LOOKUP_ENABLED = false, aby nie wysyłać adresów IP na zewnątrz.
const GEO_LOOKUP_ENABLED = true;
const GEO_LOOKUP_URL     = 'http://ip-api.com/json/%s?fields=status,country,regionName,city,lat,lon';
const GEO_LOOKUP_TIMEOUT = 2; // sekundy

// ---- Sesja --------------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ---- Połączenie z bazą --------------------------------------------------
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    // W produkcji nie pokazuj szczegółów błędu użytkownikowi.
    http_response_code(500);
    exit('Błąd połączenia z bazą danych. Sprawdź konfigurację.');
}

// ---- Funkcje pomocnicze -------------------------------------------------

/** Ucieczka HTML (ochrona przed XSS). */
function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Czy użytkownik jest zalogowany? */
function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

/** Przekierowanie i zakończenie skryptu. */
function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

/**
 * Zwraca bezpieczny adres powrotu po logowaniu.
 * Akceptuje wyłącznie ścieżkę wewnętrzną aplikacji, np. /telemetry.php?trip=1.
 */
function safe_next_path(?string $next): ?string
{
    if (!is_string($next)) {
        return null;
    }

    $next = trim($next);
    if ($next === '' || $next[0] !== '/') {
        return null;
    }

    // Odrzuca //evil.com, backslashe i próby wstrzyknięcia nagłówków.
    if (str_starts_with($next, '//')) {
        return null;
    }

    if (str_contains($next, '\\') || str_contains($next, "\r") || str_contains($next, "\n")) {
        return null;
    }

    return $next;
}

/** Bieżący adres (ścieżka + query) do powrotu po zalogowaniu. */
function current_request_uri(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';

    return is_string($uri) && str_starts_with($uri, '/') ? $uri : '/';
}

/** Wymusza logowanie; po zalogowaniu wraca pod bieżący adres. */
function require_login(): void
{
    if (is_logged_in()) {
        return;
    }

    add_flash('warning', 'Musisz się zalogować, aby zobaczyć tę stronę.');
    redirect('login.php?next=' . rawurlencode(current_request_uri()));
}

/** Token CSRF dla bieżącej sesji. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Pole ukryte z tokenem CSRF. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

/** Weryfikacja tokenu CSRF. */
function csrf_verify(?string $token): bool
{
    return !empty($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Pobiera komunikaty flash (jednorazowe) i czyści je.
 * Format: [['type' => 'success|danger|warning|info', 'text' => '...'], ...]
 */
function flash_messages(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/** Dodaje komunikat flash do wyświetlenia na następnej stronie. */
function add_flash(string $type, string $text): void
{
    $_SESSION['flash'][] = ['type' => $type, 'text' => $text];
}

// ---- Historia logowań ---------------------------------------------------

/** Adres IP klienta. */
function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** Czy adres IP jest publiczny (tylko takie można geolokalizować)? */
function ip_is_public(string $ip): bool
{
    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) !== false;
}

/**
 * Rozpoznaje przeglądarkę i system operacyjny na podstawie User-Agent.
 *
 * @return array{browser: string, platform: string}
 */
function parse_user_agent(string $userAgent): array
{
    $browser = 'Nieznana';

    $rules = [
        'Edg/'            => 'Microsoft Edge',
        'OPR/'            => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/'        => 'Firefox',
        'Chrome/'         => 'Chrome',
        'CriOS/'          => 'Chrome',
        'Version/'        => 'Safari',
        'Safari/'         => 'Safari',
        'MSIE '           => 'Internet Explorer',
        'Trident/'        => 'Internet Explorer',
        'curl/'           => 'curl',
    ];

    foreach ($rules as $needle => $name) {
        if (!str_contains($userAgent, $needle)) {
            continue;
        }

        $browser = $name;
        if (preg_match('/' . preg_quote($needle, '/') . '([\d.]+)/', $userAgent, $m)) {
            $browser .= ' ' . explode('.', $m[1])[0];
        }
        break;
    }

    $platform = 'Nieznany';
    $platformRules = [
        'Windows NT 10.0' => 'Windows 10/11',
        'Windows NT 6.3'  => 'Windows 8.1',
        'Windows NT 6.2'  => 'Windows 8',
        'Windows NT 6.1'  => 'Windows 7',
        'Windows'         => 'Windows',
        'iPhone'          => 'iOS',
        'iPad'            => 'iPadOS',
        'Android'         => 'Android',
        'Mac OS X'        => 'macOS',
        'CrOS'            => 'ChromeOS',
        'Linux'           => 'Linux',
    ];

    foreach ($platformRules as $needle => $name) {
        if (str_contains($userAgent, $needle)) {
            $platform = $name;
            break;
        }
    }

    return ['browser' => $browser, 'platform' => $platform];
}

/**
 * Pobiera przybliżoną lokalizację adresu IP.
 * Dla adresów prywatnych/lokalnych lub przy błędzie API zwraca puste pola.
 *
 * @return array{country: ?string, region: ?string, city: ?string, latitude: ?float, longitude: ?float}
 */
function geolocate_ip(string $ip): array
{
    $empty = [
        'country'   => null,
        'region'    => null,
        'city'      => null,
        'latitude'  => null,
        'longitude' => null,
    ];

    if (!GEO_LOOKUP_ENABLED || !ip_is_public($ip)) {
        return $empty;
    }

    // Prosty cache w obrębie jednego żądania – unika wielokrotnych zapytań.
    static $cache = [];
    if (isset($cache[$ip])) {
        return $cache[$ip];
    }

    $url = sprintf(GEO_LOOKUP_URL, rawurlencode($ip));
    $response = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => GEO_LOOKUP_TIMEOUT,
            CURLOPT_TIMEOUT        => GEO_LOOKUP_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'AuthApp/1.0',
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
    } else {
        $context = stream_context_create([
            'http' => [
                'timeout'       => GEO_LOOKUP_TIMEOUT,
                'ignore_errors' => true,
                'user_agent'    => 'AuthApp/1.0',
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
    }

    $data = is_string($response) ? json_decode($response, true) : null;

    if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
        return $cache[$ip] = $empty;
    }

    return $cache[$ip] = [
        'country'   => isset($data['country']) ? mb_substr((string) $data['country'], 0, 100) : null,
        'region'    => isset($data['regionName']) ? mb_substr((string) $data['regionName'], 0, 100) : null,
        'city'      => isset($data['city']) ? mb_substr((string) $data['city'], 0, 100) : null,
        'latitude'  => isset($data['lat']) ? (float) $data['lat'] : null,
        'longitude' => isset($data['lon']) ? (float) $data['lon'] : null,
    ];
}

/** Czytelny opis lokalizacji na podstawie wpisu historii logowań. */
function format_geolocation(array $entry): string
{
    $parts = array_filter([
        $entry['city'] ?? null,
        $entry['region'] ?? null,
        $entry['country'] ?? null,
    ], static fn ($part): bool => is_string($part) && $part !== '');

    return $parts ? implode(', ', $parts) : 'Brak danych';
}

/**
 * Zapisuje wpis w historii logowań.
 *
 * @param string $status 'success' lub 'failed'
 */
function record_login(mysqli $conn, ?int $userId, string $username, string $status = 'success'): void
{
    $ip        = client_ip();
    $userAgent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
    $username  = mb_substr($username, 0, 50);
    $status    = $status === 'failed' ? 'failed' : 'success';
    $parsed    = parse_user_agent($userAgent);
    $geo       = geolocate_ip($ip);

    try {
        $stmt = $conn->prepare(
            'INSERT INTO login_history
                (user_id, username, ip_address, user_agent, browser, platform,
                 country, region, city, latitude, longitude, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param(
            'issssssssdds',
            $userId,
            $username,
            $ip,
            $userAgent,
            $parsed['browser'],
            $parsed['platform'],
            $geo['country'],
            $geo['region'],
            $geo['city'],
            $geo['latitude'],
            $geo['longitude'],
            $status
        );
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        // Brak tabeli lub błąd zapisu nie może blokować logowania.
        error_log('Nie udało się zapisać historii logowania: ' . $e->getMessage());
    }
}
