<?php
/**
 * api/telemetry_overview.php – zbiorczy przegląd tras telemetrii (JSON).
 *
 * GET /api/telemetry_overview.php?limit=30&min_duration=60&min_distance=0.5&min_rpm=300
 * GET /api/telemetry_overview.php?trips=12,15,18
 *
 * Parametry:
 *  - limit        – liczba ostatnich istotnych tras: 10, 30 lub all,
 *  - trips        – ręczny wybór tras (ID oddzielone przecinkami); zastępuje
 *                   limit i pomija progi jakościowe,
 *  - min_duration – minimalny czas trasy w sekundach (0 wyłącza filtr),
 *  - min_distance – minimalny dystans w km (0 wyłącza filtr),
 *  - min_rpm      – minimalne maksymalne RPM trasy (0 wyłącza filtr).
 *
 * Dystans i kategorie ecodrivingu są liczone tymi samymi funkcjami co
 * w widoku pojedynczej trasy (api/telemetry_stats.php), dzięki czemu
 * wartości są identyczne.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/telemetry_overview_stats.php';

api_require_get();

api_run(static function (): void {
    $pdo = api_db();

    // Ręczny wybór tras: lista dodatnich ID oddzielonych przecinkami.
    $manualTrips = null;
    $rawTrips = $_GET['trips'] ?? null;

    if ($rawTrips !== null) {
        if (!is_string($rawTrips) || trim($rawTrips) === '') {
            json_response(400, [
                'status'  => 'error',
                'message' => 'Invalid trips parameter',
            ]);
        }

        $manualTrips = [];
        $seen = [];

        foreach (explode(',', $rawTrips) as $part) {
            $part = trim($part);

            if (!preg_match('/^[1-9][0-9]{0,9}$/', $part)) {
                json_response(400, [
                    'status'  => 'error',
                    'message' => 'Invalid trips parameter',
                ]);
            }

            $trip = (int) $part;

            if ($trip > 2147483647) {
                json_response(400, [
                    'status'  => 'error',
                    'message' => 'Invalid trips parameter',
                ]);
            }

            if (!isset($seen[$trip])) {
                $seen[$trip] = true;
                $manualTrips[] = $trip;
            }
        }

        if (count($manualTrips) > 100) {
            json_response(400, [
                'status'  => 'error',
                'message' => 'Too many trips selected',
            ]);
        }
    }

    $manual = $manualTrips !== null;
    $limit = null;

    if (!$manual) {
        $rawLimit = $_GET['limit'] ?? '30';

        if (is_string($rawLimit)) {
            if (strtolower($rawLimit) === 'all') {
                $limit = 'all';
            } else {
                $parsed = filter_var($rawLimit, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 200],
                ]);

                if ($parsed !== false) {
                    $limit = (int) $parsed;
                }
            }
        }

        if ($limit === null) {
            json_response(400, [
                'status'  => 'error',
                'message' => 'Invalid limit parameter',
            ]);
        }
    }

    $rawMinDuration = $_GET['min_duration'] ?? '60';
    $minDuration = is_string($rawMinDuration)
        ? filter_var($rawMinDuration, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 86400],
        ])
        : false;

    $rawMinDistance = $_GET['min_distance'] ?? '0.5';
    $minDistance = is_string($rawMinDistance)
        ? filter_var($rawMinDistance, FILTER_VALIDATE_FLOAT, [
            'options' => ['min_range' => 0.0, 'max_range' => 100000.0],
        ])
        : false;

    $rawMinRpm = $_GET['min_rpm'] ?? '300';
    $minRpm = is_string($rawMinRpm)
        ? filter_var($rawMinRpm, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 20000],
        ])
        : false;

    if ($minDuration === false || $minDistance === false || $minRpm === false) {
        json_response(400, [
            'status'  => 'error',
            'message' => 'Invalid filter parameter',
        ]);
    }

    if ($manual) {
        $placeholders = implode(',', array_fill(0, count($manualTrips), '?'));
        $rowStatement = $pdo->prepare(
            'SELECT id, trip, recorded_at, rpm, speed_kmh, throttle_pct, map_kpa, coolant_c, ecu_v
             FROM telemetry_records
             WHERE trip IN (' . $placeholders . ')
             ORDER BY trip ASC, id ASC'
        );
        $rowStatement->execute($manualTrips);

        $grouped = [];

        foreach ($rowStatement->fetchAll() as $row) {
            $grouped[(int) $row['trip']][] = $row;
        }

        $summaries = [];
        $missing = [];

        foreach ($manualTrips as $trip) {
            if (!isset($grouped[$trip]) || $grouped[$trip] === []) {
                $missing[] = $trip;
                continue;
            }

            $summaries[] = telemetry_overview_trip_summary($trip, $grouped[$trip]);
        }

        usort(
            $summaries,
            static fn (array $left, array $right): int => $left['trip'] <=> $right['trip']
        );

        // Ręczny wybór jest świadomy: pokazujemy wszystkie wybrane trasy.
        $chartTrips = $summaries;
        $candidatesCount = count($manualTrips);
        $chartTripLimit = count($summaries);
    } else {
        $having = [];
        $params = [];

        if ($minDuration > 0) {
            $having[] = 'COUNT(*) >= :min_duration';
            $params[':min_duration'] = (int) $minDuration;
        }

        if ($minRpm > 0) {
            $having[] = 'MAX(rpm) >= :min_rpm';
            $params[':min_rpm'] = (int) $minRpm;
        }

        // Tanie wstępne sito: czas i maksymalne RPM liczone po indeksie trip.
        $sql = 'SELECT trip, COUNT(*) AS duration_sec, MAX(rpm) AS max_rpm
                FROM telemetry_records
                GROUP BY trip';

        if ($having !== []) {
            $sql .= ' HAVING ' . implode(' AND ', $having);
        }

        $sql .= ' ORDER BY trip DESC';

        $candidateStatement = $pdo->prepare($sql);
        $candidateStatement->execute($params);
        $candidates = $candidateStatement->fetchAll();

        $rowStatement = $pdo->prepare(
            'SELECT id, recorded_at, rpm, speed_kmh, throttle_pct, map_kpa, coolant_c, ecu_v
             FROM telemetry_records
             WHERE trip = :trip
             ORDER BY id ASC'
        );

        $summaries = [];

        foreach ($candidates as $candidate) {
            $trip = (int) $candidate['trip'];

            $rowStatement->execute([':trip' => $trip]);
            $rows = $rowStatement->fetchAll();

            if ($rows === []) {
                continue;
            }

            $summary = telemetry_overview_trip_summary($trip, $rows);

            if ((float) $summary['distance_km_exact'] < (float) $minDistance) {
                continue;
            }

            $summaries[] = $summary;

            if ($limit !== 'all' && count($summaries) >= $limit) {
                break;
            }
        }

        // Podsumowania są pobierane od najnowszej trasy; wykresy mają porządek
        // chronologiczny, a wykres 1 pokazuje maksymalnie 30 ostatnich tras.
        $chronological = array_reverse($summaries);
        $chartTrips = array_slice($chronological, -OVERVIEW_CHART_TRIP_LIMIT);

        $missing = [];
        $candidatesCount = count($candidates);
        $chartTripLimit = OVERVIEW_CHART_TRIP_LIMIT;
    }

    $aggregate = telemetry_overview_aggregate($summaries);

    $tripCharts = [];

    foreach ($chartTrips as $summary) {
        $tripCharts[] = [
            'trip'                 => (int) $summary['trip'],
            'start_time'           => $summary['start_time'],
            'duration_sec'         => (int) $summary['duration_sec'],
            'distance_km'          => (float) $summary['distance_km'],
            'moving_sec'           => (int) $summary['moving_sec'],
            'idle_sec'             => (int) $summary['idle_sec'],
            'avg_speed_kmh'        => (float) $summary['avg_speed_kmh'],
            'avg_moving_speed_kmh' => (float) $summary['avg_moving_speed_kmh'],
            'max_rpm'              => (int) $summary['max_rpm'],
            'hard_brakes'          => (int) $summary['hard_brakes'],
            'hard_accels'          => (int) $summary['hard_accels'],
            'brakes_per_10km'      => (float) $summary['brakes_per_10km'],
            'accels_per_10km'      => (float) $summary['accels_per_10km'],
            'ecodriving'           => $summary['ecodriving'],
        ];
    }

    json_response(200, [
        'filters' => [
            'mode'         => $manual ? 'manual' : 'auto',
            'trips'        => $manual ? $manualTrips : [],
            'limit'        => $manual ? null : $limit,
            'min_duration' => (int) $minDuration,
            'min_distance' => (float) $minDistance,
            'min_rpm'      => (int) $minRpm,
        ],
        'filtering' => [
            'candidates'       => $candidatesCount,
            'selected'         => count($summaries),
            'missing'          => $missing,
            'chart_trips'      => count($tripCharts),
            'chart_trip_limit' => $chartTripLimit,
        ],
        'totals'      => $aggregate['totals'],
        'trip_charts' => $tripCharts,
    ]);
});
