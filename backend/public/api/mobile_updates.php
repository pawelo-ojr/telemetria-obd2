<?php
/**
 * api/mobile_updates.php – zakończone trasy dla aplikacji mobilnej (JSON).
 *
 * GET /api/mobile_updates.php?since_trip={id}
 * Nagłówek: X-App-Token: <token aplikacji mobilnej>
 *
 * Zwraca gołą tablicę (bez wrappera) tras nowszych niż `since_trip`,
 * które są już zakończone. Token jest niezależny od klucza API ESP32
 * (`api/config.local.php`) i jest przechowywany w `_private/db.local.php`
 * (katalog zablokowany przez .htaccess).
 *
 * Filtr tras jest spójny z domyślnymi progami widoku zbiorczego:
 *  - maks. RPM > 300 (silnik pracował),
 *  - co najmniej 60 sekund (próbek 1 Hz),
 *  - dystans >= 0,5 km,
 *  - ostatni zapis na serwerze starszy niż 5 minut (trasa zakończona).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

header('Cache-Control: no-store');

api_require_get();

api_run(static function (): void {
    // Token jest w _private/db.local.php; api_db() wczytuje konfigurację
    // dopiero później, więc ładujemy ją przed weryfikacją nagłówka.
    load_app_config();

    $providedToken = $_SERVER['HTTP_X_APP_TOKEN'] ?? '';
    $configuredToken = defined('MOBILE_APP_TOKEN') ? (string) MOBILE_APP_TOKEN : '';

    if ($configuredToken === '' || !hash_equals($configuredToken, (string) $providedToken)) {
        json_response(403, ['error' => 'Forbidden']);
    }

    $rawSince = filter_input(INPUT_GET, 'since_trip', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0],
    ]);
    $sinceTrip = is_int($rawSince) ? $rawSince : 0;

    $pdo = api_db();

    $statement = $pdo->prepare(
        'SELECT trip,
                COUNT(*)                                                        AS duration_sec,
                ROUND(SUM(speed_kmh) / 3600.0, 2)                               AS distance_km,
                ROUND(AVG(CASE WHEN speed_kmh > 0 THEN speed_kmh END), 1)       AS avg_moving_kmh,
                MAX(coolant_c)                                                  AS max_coolant_c,
                MIN(CASE WHEN rpm > 500 AND ecu_v > 0 THEN ecu_v END)           AS min_ecu_v,
                MAX(rpm)                                                        AS max_rpm
         FROM telemetry_records
         WHERE trip > :since_trip
         GROUP BY trip
         HAVING max_rpm > 300
            AND COUNT(*) >= 60
            AND SUM(speed_kmh) / 3600.0 >= 0.5
            AND MAX(received_at) <= (NOW() - INTERVAL 5 MINUTE)
         ORDER BY trip DESC
         LIMIT 10'
    );
    $statement->bindValue(':since_trip', $sinceTrip, PDO::PARAM_INT);
    $statement->execute();

    $trips = [];

    foreach (array_reverse($statement->fetchAll()) as $row) {
        $trips[] = [
            'trip'           => (int) $row['trip'],
            'duration_sec'   => (int) $row['duration_sec'],
            'distance_km'    => round((float) $row['distance_km'], 2),
            'avg_moving_kmh' => round((float) ($row['avg_moving_kmh'] ?? 0), 1),
            'max_coolant_c'  => (int) ($row['max_coolant_c'] ?? 0),
            'min_ecu_v'      => round((float) ($row['min_ecu_v'] ?? 0), 2),
        ];
    }

    json_response(200, $trips);
});
