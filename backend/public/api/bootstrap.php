<?php
/**
 * api/bootstrap.php – wspólny start endpointów JSON czytających telemetrię.
 *
 * Zapewnia:
 *  - nagłówek JSON,
 *  - połączenie PDO na podstawie _private/db.local.php (poza zasięgiem HTTP),
 *  - kontrolowane odpowiedzi błędów (bez ujawniania szczegółów).
 *
 * Nie jest używany przez api/telemetry.php – endpoint zapisu ma własne
 * połączenie mysqli, ale korzysta z tego samego app_config.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../app_config.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * Wysyła odpowiedź JSON i kończy działanie skryptu.
 */
function json_response(int $status, array $data): void
{
    http_response_code($status);

    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        error_log('[telemetry-api] Błąd kodowania JSON: ' . json_last_error_msg());
        http_response_code(500);
        $json = '{"status":"error","message":"Internal server error"}';
    }

    echo $json;
    exit;
}

/**
 * Zezwala wyłącznie na metodę GET.
 */
function api_require_get(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        json_response(405, ['status' => 'error', 'message' => 'Method not allowed']);
    }
}

/**
 * Uruchamia logikę endpointu i zamienia nieoczekiwane wyjątki na HTTP 500.
 */
function api_run(callable $handler): void
{
    try {
        $handler();
    } catch (Throwable $e) {
        error_log('[telemetry-api] ' . $e->getMessage());
        json_response(500, ['status' => 'error', 'message' => 'Internal server error']);
    }
}

/**
 * Zwraca współdzielone połączenie PDO.
 */
function api_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!load_app_config()) {
        error_log('[telemetry-api] Brak pliku konfiguracji bazy: ' . app_db_config_path());
        json_response(500, ['status' => 'error', 'message' => 'Database configuration missing']);
    }

    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $constant) {
        if (!defined($constant)) {
            error_log('[telemetry-api] Brak stałej konfiguracyjnej: ' . $constant);
            json_response(500, ['status' => 'error', 'message' => 'Incomplete database configuration']);
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (Throwable $e) {
        error_log('[telemetry-api] Błąd połączenia z bazą: ' . $e->getMessage());
        json_response(500, ['status' => 'error', 'message' => 'Database connection error']);
    }

    return $pdo;
}
