<?php
/**
 * api/trip_details.php – pełne dane pojedynczej trasy (JSON).
 *
 * GET /api/trip_details.php?trip={id}
 *
 * Widok publiczny (zgodnie z decyzją na tym etapie). Zabezpieczenie
 * logowaniem jest planowane w kolejnym kroku.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/telemetry_stats.php';

api_require_get();

api_run(static function (): void {
    $rawTrip = $_GET['trip'] ?? null;
    $trip = is_string($rawTrip)
        ? filter_var($rawTrip, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

    if ($trip === false) {
        json_response(400, [
            'status'  => 'error',
            'message' => 'Invalid trip parameter',
        ]);
    }

    $pdo = api_db();

    $statement = $pdo->prepare(
        'SELECT id, recorded_at, rpm, speed_kmh, throttle_pct, map_kpa, coolant_c, ecu_v
         FROM telemetry_records
         WHERE trip = :trip
         ORDER BY id ASC'
    );
    $statement->execute([':trip' => $trip]);

    $rows = $statement->fetchAll();

    if ($rows === []) {
        json_response(404, [
            'status'  => 'error',
            'message' => 'Trip not found',
        ]);
    }

    $data = telemetry_compute($rows);
    $data = ['trip' => (int) $trip] + $data;

    json_response(200, $data);
});
