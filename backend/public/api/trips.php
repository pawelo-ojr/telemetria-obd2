<?php
/**
 * api/trips.php – lista tras telemetrii (JSON).
 *
 * GET /api/trips.php
 *
 * Widok publiczny (zgodnie z decyzją na tym etapie). Zabezpieczenie
 * logowaniem jest planowane w kolejnym kroku.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

api_require_get();

api_run(static function (): void {
    $pdo = api_db();

    $statement = $pdo->query(
        'SELECT trip,
                MIN(recorded_at)                  AS first_sync_time,
                COUNT(*)                          AS duration_sec,
                SUM(CASE WHEN recorded_at IS NULL THEN 1 ELSE 0 END) AS null_rows,
                ROUND(SUM(speed_kmh) / 3600.0, 2) AS distance_km,
                ROUND(SUM(speed_kmh) / 3.6)       AS distance_m,
                ROUND(AVG(speed_kmh), 1)          AS avg_speed_kmh,
                MAX(speed_kmh)                    AS max_speed_kmh,
                MAX(rpm)                          AS max_rpm
         FROM telemetry_records
         GROUP BY trip
         ORDER BY trip DESC'
    );

    $trips = [];

    foreach ($statement->fetchAll() as $row) {
        $startTime = null;

        if ($row['first_sync_time'] !== null) {
            $firstSync = strtotime((string) $row['first_sync_time']);

            if ($firstSync !== false) {
                // Wiersze z NULL występują na początku trasy (przed NTP),
                // więc ich liczba to liczba rekordów przed synchronizacją.
                $startTime = date('Y-m-d H:i:s', $firstSync - (int) $row['null_rows']);
            }
        }

        $trips[] = [
            'trip'          => (int) $row['trip'],
            'start_time'    => $startTime,
            'duration_sec'  => (int) $row['duration_sec'],
            'distance_km'   => round((float) $row['distance_km'], 2),
            'distance_m'    => (int) $row['distance_m'],
            'avg_speed_kmh' => round((float) $row['avg_speed_kmh'], 1),
            'max_speed_kmh' => (int) $row['max_speed_kmh'],
            'max_rpm'       => (int) $row['max_rpm'],
        ];
    }

    json_response(200, ['trips' => $trips]);
});
