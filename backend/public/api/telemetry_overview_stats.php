<?php
/**
 * api/telemetry_overview_stats.php – czyste funkcje widoku zbiorczego.
 *
 * Plik nie łączy się z bazą i nie wysyła odpowiedzi. Korzysta z niego
 * api/telemetry_overview.php oraz testy uruchamiane z linii poleceń.
 *
 * Obliczenia pojedynczej trasy są współdzielone z api/telemetry_stats.php,
 * dzięki czemu dystans i kategorie ecodrivingu dają identyczne wyniki
 * jak w widoku pojedynczej trasy.
 */

declare(strict_types=1);

// Bezpośrednie wywołanie przez HTTP nie ma sensu – zwróć 404.
if (
    PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__
) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/telemetry_stats.php';

// Progi zdarzeń i próbki dla widoku zbiorczego.
const OVERVIEW_BRAKE_KMH_PER_SEC = -12.0;
const OVERVIEW_ACCEL_KMH_PER_SEC = 10.0;
const OVERVIEW_EVENT_DEBOUNCE_ROWS = 3;
const OVERVIEW_CHART_TRIP_LIMIT = 30;

/**
 * Zlicza ostre hamowania i mocne przyspieszenia w obrębie trasy.
 *
 * Analizowane są pary kolejnych rekordów. Dla braku znacznika czasu
 * przyjmowane jest dt = 1 s, a luki większe niż 2 s są pomijane.
 * Zdarzenie tego samego typu w odległości mniejszej niż 3 rekordy
 * (przy 1 Hz = 3 s) jest traktowane jako to samo zdarzenie.
 *
 * @param array<int, array<string, mixed>> $rows wiersze po normalizacji
 * @return array{hard_brakes:int, hard_accels:int}
 */
function telemetry_overview_events(array $rows): array
{
    $counts = [
        'hard_brakes' => 0,
        'hard_accels' => 0,
    ];
    $lastIndex = [
        'hard_brakes' => null,
        'hard_accels' => null,
    ];

    $count = count($rows);

    for ($i = 1; $i < $count; $i++) {
        $previous = $rows[$i - 1];
        $current = $rows[$i];
        $dt = 1;

        if ($previous['recorded_at'] !== null && $current['recorded_at'] !== null) {
            $previousTs = strtotime($previous['recorded_at']);
            $currentTs = strtotime($current['recorded_at']);

            if ($previousTs === false || $currentTs === false) {
                $dt = 0;
            } else {
                $diff = $currentTs - $previousTs;
                $dt = ($diff >= 1 && $diff <= 2) ? $diff : 0;
            }
        }

        if ($dt <= 0) {
            continue;
        }

        $acceleration = ($current['speed_kmh'] - $previous['speed_kmh']) / $dt;

        if ($acceleration <= OVERVIEW_BRAKE_KMH_PER_SEC) {
            $type = 'hard_brakes';
        } elseif ($acceleration >= OVERVIEW_ACCEL_KMH_PER_SEC) {
            $type = 'hard_accels';
        } else {
            continue;
        }

        if ($lastIndex[$type] !== null && ($i - $lastIndex[$type]) < OVERVIEW_EVENT_DEBOUNCE_ROWS) {
            continue;
        }

        $counts[$type]++;
        $lastIndex[$type] = $i;
    }

    return $counts;
}

/**
 * Buduje podsumowanie jednej trasy na potrzeby widoku zbiorczego.
 *
 * Dystans, KPI i ecodriving są liczone przez funkcje używane w widoku
 * pojedynczej trasy. Nie są liczone timeline, biegi ani nagrzewanie.
 *
 * @param int $trip identyfikator trasy
 * @param array<int, array<string, mixed>> $rows surowe wiersze z bazy
 * @return array<string, mixed>
 */
function telemetry_overview_trip_summary(int $trip, array $rows): array
{
    $normalized = telemetry_normalize_rows($rows);
    $count = count($normalized);
    $cumulative = telemetry_cumulative_distances($normalized);
    $kpi = telemetry_kpi($normalized, $cumulative);
    $ecodriving = telemetry_ecodriving($normalized);
    $events = telemetry_overview_events($normalized);

    $distance = $count > 0 ? (float) $cumulative[$count - 1] : 0.0;
    $movingSpeedSum = 0;
    $speedSum = 0;

    foreach ($normalized as $row) {
        $speedSum += $row['speed_kmh'];

        if ($row['speed_kmh'] > 0) {
            $movingSpeedSum += $row['speed_kmh'];
        }
    }

    $rpmSec = 0;
    foreach ($ecodriving as $category) {
        $rpmSec += (int) $category['sec'];
    }

    $brakes = (int) $events['hard_brakes'];
    $accels = (int) $events['hard_accels'];

    return [
        'trip'                 => $trip,
        'start_time'           => telemetry_start_time($normalized),
        'duration_sec'         => (int) $kpi['duration_sec'],
        'distance_km'          => round($distance, 2),
        'distance_km_exact'    => $distance,
        'moving_sec'           => (int) $kpi['moving_sec'],
        'idle_sec'             => (int) $kpi['idle_sec'],
        'avg_speed_kmh'        => (float) $kpi['avg_speed_kmh'],
        'avg_moving_speed_kmh' => (float) $kpi['avg_moving_speed_kmh'],
        'max_rpm'              => (int) $kpi['max_rpm'],
        'speed_sum'            => $speedSum,
        'moving_speed_sum'     => $movingSpeedSum,
        'rpm_sec'              => $rpmSec,
        'ecodriving'           => $ecodriving,
        'hard_brakes'          => $brakes,
        'hard_accels'          => $accels,
        'brakes_per_10km'      => $distance > 0 ? round($brakes / $distance * 10, 2) : 0.0,
        'accels_per_10km'      => $distance > 0 ? round($accels / $distance * 10, 2) : 0.0,
    ];
}

/**
 * Sumuje KPI dla wybranych tras.
 *
 * @param array<int, array<string, mixed>> $summaries
 * @return array{totals:array<string, int|float>}
 */
function telemetry_overview_aggregate(array $summaries): array
{
    $distance = 0.0;
    $duration = 0;
    $moving = 0;
    $idle = 0;
    $speedSum = 0;
    $movingSpeedSum = 0;
    $rpmSec = 0;
    $idleRpmSec = 0;

    foreach ($summaries as $summary) {
        $distance += (float) $summary['distance_km_exact'];
        $duration += (int) $summary['duration_sec'];
        $moving += (int) $summary['moving_sec'];
        $idle += (int) $summary['idle_sec'];
        $speedSum += (int) $summary['speed_sum'];
        $movingSpeedSum += (int) $summary['moving_speed_sum'];
        $rpmSec += (int) $summary['rpm_sec'];

        $idleRpmSec += (int) ($summary['ecodriving']['idle']['sec'] ?? 0);
    }

    return [
        'totals' => [
            'trips'                => count($summaries),
            'distance_km'          => round($distance, 2),
            'duration_sec'         => $duration,
            'moving_sec'           => $moving,
            'idle_sec'             => $idle,
            'avg_speed_kmh'        => $duration > 0 ? round($speedSum / $duration, 1) : 0.0,
            'avg_moving_speed_kmh' => $moving > 0 ? round($movingSpeedSum / $moving, 1) : 0.0,
            'traffic_share_pct'    => $rpmSec > 0 ? round($idleRpmSec / $rpmSec * 100, 1) : 0.0,
        ],
    ];
}
