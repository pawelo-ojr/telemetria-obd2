<?php
/**
 * api/telemetry.php – endpoint odbierający paczki CSV z ESP32-C6 (OBD-II).
 *
 * Kontrakt:
 *   POST /api/telemetry.php
 *   Content-Type: text/csv
 *   X-API-Key:   <klucz>
 *   X-Device-Id: <identyfikator urządzenia>
 *
 * Body: wiersze CSV (8 kolumn), separator ",", bez nagłówka:
 *   trip,timestamp,rpm,speed_kmh,throttle_pct,map_kpa,coolant_c,ecu_v
 */

declare(strict_types=1);

require_once __DIR__ . '/../app_config.php';

header('Content-Type: application/json; charset=utf-8');

const MAX_BODY_BYTES        = 65536; // 64 KB
const MAX_ROWS              = 50;
const MAX_DEVICE_ID_LENGTH  = 64;
const MAX_RAW_TIMESTAMP_LEN = 32;

/**
 * Zwraca odpowiedź JSON i kończy działanie skryptu.
 */
function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Odczyt nagłówka żądania z fallbackiem na getallheaders().
 */
function requestHeader(string $name): ?string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverKey]) && is_string($_SERVER[$serverKey])) {
        return trim($_SERVER[$serverKey]);
    }

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) {
                return trim((string) $value);
            }
        }
    }

    return null;
}

/**
 * Wczytuje konfigurację endpointu (klucz API).
 */
function loadConfig(): array
{
    $configFile = __DIR__ . '/config.local.php';

    if (!is_file($configFile)) {
        error_log('[telemetry] Brak pliku konfiguracji: ' . $configFile);
        respond(500, ['status' => 'error', 'message' => 'Missing endpoint configuration']);
    }

    $config = require $configFile;

    if (
        !is_array($config)
        || !isset($config['api_key'])
        || !is_string($config['api_key'])
        || $config['api_key'] === ''
    ) {
        error_log('[telemetry] Nieprawidłowa konfiguracja endpointu');
        respond(500, ['status' => 'error', 'message' => 'Invalid endpoint configuration']);
    }

    return $config;
}

/**
 * Otwiera połączenie z bazą na podstawie _private/db.local.php
 * (katalog blokowany przez .htaccess). Nie używa db.php, żeby nie
 * uruchamiać sesji ani nie zwracać HTML.
 */
function connectDatabase(): mysqli
{
    if (!load_app_config()) {
        error_log('[telemetry] Brak pliku konfiguracji bazy: ' . app_db_config_path());
        respond(500, ['status' => 'error', 'message' => 'Database configuration missing']);
    }

    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $constant) {
        if (!defined($constant)) {
            error_log('[telemetry] Brak stałej konfiguracyjnej: ' . $constant);
            respond(500, ['status' => 'error', 'message' => 'Incomplete database configuration']);
        }
    }

    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $connection->set_charset('utf8mb4');
        return $connection;
    } catch (Throwable $e) {
        error_log('[telemetry] Błąd połączenia z bazą: ' . $e->getMessage());
        respond(500, ['status' => 'error', 'message' => 'Database connection error']);
    }
}

/**
 * Waliduje liczbę całkowitą w podanym zakresie.
 */
function parseIntRange(string $value, int $min, int $max): ?int
{
    $result = filter_var($value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => $min, 'max_range' => $max],
    ]);

    return $result === false ? null : (int) $result;
}

/**
 * Waliduje napięcie ECU w formacie DECIMAL(4,2) i zwraca je jako string.
 */
function parseDecimal2(string $value): ?string
{
    if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $value)) {
        return null;
    }

    $number = (float) $value;
    if ($number < 0 || $number > 99.99) {
        return null;
    }

    return number_format($number, 2, '.', '');
}

/**
 * Zwraca timestamp w formacie Y-m-d H:i:s albo null, gdy czas nie jest
 * zsynchronizowany (np. T1_42s) lub wartość jest niepoprawna.
 */
function parseRecordedAt(string $value): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return null;
    }

    $date = DateTime::createFromFormat('!Y-m-d H:i:s', $value);
    if ($date === false) {
        return null;
    }

    $errors = DateTime::getLastErrors();
    if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
        return null;
    }

    // Odrzuca daty znormalizowane przez PHP, np. 2026-02-30.
    return $date->format('Y-m-d H:i:s') === $value ? $value : null;
}

/**
 * Parsuje i waliduje jeden wiersz CSV.
 *
 * @param array<int, string> $columns
 * @return array<string, mixed>|null
 */
function parseRow(array $columns, string $deviceId): ?array
{
    if (count($columns) !== 8) {
        return null;
    }

    $trip = parseIntRange($columns[0], 0, 4294967295);
    $rpm = parseIntRange($columns[2], 0, 65535);
    $speed = parseIntRange($columns[3], 0, 255);
    $throttle = parseIntRange($columns[4], 0, 100);
    $map = parseIntRange($columns[5], 0, 255);
    $coolant = parseIntRange($columns[6], -40, 215);
    $ecu = parseDecimal2($columns[7]);

    $rawTimestamp = trim($columns[1]);

    if (
        $trip === null
        || $rpm === null
        || $speed === null
        || $throttle === null
        || $map === null
        || $coolant === null
        || $ecu === null
        || $rawTimestamp === ''
        || strlen($rawTimestamp) > MAX_RAW_TIMESTAMP_LEN
    ) {
        return null;
    }

    return [
        'device_id' => $deviceId,
        'trip' => $trip,
        'recorded_at' => parseRecordedAt($rawTimestamp),
        'raw_timestamp' => $rawTimestamp,
        'rpm' => $rpm,
        'speed_kmh' => $speed,
        'throttle_pct' => $throttle,
        'map_kpa' => $map,
        'coolant_c' => $coolant,
        'ecu_v' => $ecu,
    ];
}

// --- Metoda HTTP ---------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['status' => 'error', 'message' => 'Method not allowed']);
}

$config = loadConfig();
$apiKey = requestHeader('X-API-Key');

if ($apiKey === null || $apiKey === '' || !hash_equals($config['api_key'], $apiKey)) {
    respond(401, ['status' => 'error', 'message' => 'Unauthorized']);
}

$deviceId = requestHeader('X-Device-Id');
if (
    $deviceId === null
    || $deviceId === ''
    || strlen($deviceId) > MAX_DEVICE_ID_LENGTH
    || preg_match('/^[A-Za-z0-9._-]+$/', $deviceId) !== 1
) {
    respond(400, ['status' => 'error', 'message' => 'Missing or invalid X-Device-Id']);
}

// --- Body ----------------------------------------------------------------
$rawBody = file_get_contents('php://input');
if ($rawBody === false || trim($rawBody) === '') {
    respond(400, ['status' => 'error', 'message' => 'Empty body']);
}

if (strlen($rawBody) > MAX_BODY_BYTES) {
    respond(400, ['status' => 'error', 'message' => 'Payload too large']);
}

// Usuń ewentualny BOM UTF-8.
$rawBody = preg_replace('/^\xEF\xBB\xBF/', '', $rawBody) ?? $rawBody;

$lines = preg_split('/\r\n|\n|\r/', $rawBody) ?: [];
$rows = [];
$skipped = 0;
$dataLines = 0;

foreach ($lines as $index => $line) {
    $line = trim($line);

    if ($line === '') {
        continue;
    }

    // Pomiń opcjonalny wiersz nagłówkowy.
    if (stripos($line, 'trip,') === 0) {
        continue;
    }

    $dataLines++;
    if ($dataLines > MAX_ROWS) {
        respond(400, ['status' => 'error', 'message' => 'Too many rows']);
    }

    $columns = array_map('trim', str_getcsv($line, ','));
    $row = parseRow($columns, $deviceId);

    if ($row === null) {
        $skipped++;
        error_log(sprintf(
            '[telemetry] Pominięto niepoprawny wiersz: device=%s line=%d',
            $deviceId,
            $index + 1
        ));
        continue;
    }

    $rows[] = $row;
}

// --- Zapis do bazy -------------------------------------------------------
$connection = connectDatabase();

$sql = 'INSERT IGNORE INTO telemetry_records
    (device_id, trip, recorded_at, raw_timestamp, is_time_synced,
     rpm, speed_kmh, throttle_pct, map_kpa, coolant_c, ecu_v)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

$statement = null;
$inTransaction = false;
$inserted = 0;
$duplicates = 0;

try {
    $statement = $connection->prepare($sql);
    if ($statement === false) {
        throw new RuntimeException('Nie udało się przygotować zapytania');
    }

    $connection->begin_transaction();
    $inTransaction = true;

    foreach ($rows as $row) {
        $recordedAt = $row['recorded_at'];
        $isTimeSynced = $recordedAt === null ? 0 : 1;

        $device = $row['device_id'];
        $trip = $row['trip'];
        $rawTimestamp = $row['raw_timestamp'];
        $rpm = $row['rpm'];
        $speed = $row['speed_kmh'];
        $throttle = $row['throttle_pct'];
        $map = $row['map_kpa'];
        $coolant = $row['coolant_c'];
        $ecu = $row['ecu_v'];

        $statement->bind_param(
            'sissiiiiiis',
            $device,
            $trip,
            $recordedAt,
            $rawTimestamp,
            $isTimeSynced,
            $rpm,
            $speed,
            $throttle,
            $map,
            $coolant,
            $ecu
        );

        $statement->execute();

        if ($connection->affected_rows > 0) {
            $inserted++;
        } else {
            $duplicates++;
        }
    }

    $connection->commit();
    $inTransaction = false;
} catch (Throwable $e) {
    if ($inTransaction) {
        try {
            $connection->rollback();
        } catch (Throwable $rollbackError) {
            error_log('[telemetry] Błąd rollbacku: ' . $rollbackError->getMessage());
        }
    }

    error_log('[telemetry] Błąd zapisu do bazy: ' . $e->getMessage());
    respond(500, ['status' => 'error', 'message' => 'Database write error']);
} finally {
    if ($statement instanceof mysqli_stmt) {
        $statement->close();
    }
    $connection->close();
}

respond(200, [
    'status' => 'ok',
    'inserted' => $inserted,
    'duplicates' => $duplicates,
    'skipped' => $skipped,
]);
