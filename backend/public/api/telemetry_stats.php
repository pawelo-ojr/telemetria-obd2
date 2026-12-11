<?php
/**
 * api/telemetry_stats.php – czyste funkcje obliczające metryki trasy.
 *
 * Plik nie łączy się z bazą i nie wysyła odpowiedzi. Korzystają z niego
 * api/trip_details.php oraz testy uruchamiane z linii poleceń.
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

/**
 * Normalizuje typy wierszy pobranych z PDO.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array{id:int, recorded_at:?string, rpm:int, speed_kmh:int,
 *                          throttle_pct:int, map_kpa:int, coolant_c:int, ecu_v:float}>
 */
function telemetry_normalize_rows(array $rows): array
{
    $normalized = [];

    foreach ($rows as $row) {
        $recordedAt = $row['recorded_at'] ?? null;

        $normalized[] = [
            'id'           => (int) ($row['id'] ?? 0),
            'recorded_at'  => $recordedAt !== null ? (string) $recordedAt : null,
            'rpm'          => (int) ($row['rpm'] ?? 0),
            'speed_kmh'    => (int) ($row['speed_kmh'] ?? 0),
            'throttle_pct' => (int) ($row['throttle_pct'] ?? 0),
            'map_kpa'      => (int) ($row['map_kpa'] ?? 0),
            'coolant_c'    => (int) ($row['coolant_c'] ?? 0),
            'ecu_v'        => (float) ($row['ecu_v'] ?? 0),
        ];
    }

    return $normalized;
}

/**
 * Wylicza narastający dystans (km) dla każdego wiersza.
 *
 * Metoda trapezów. Dla pary wierszy:
 *  - oba recorded_at istnieją i różnica wynosi 1–5 s → dt z różnicy,
 *  - którykolwiek recorded_at jest NULL → dt = 1 s,
 *  - luka większa niż 5 s → 0.
 *
 * @param array<int, array<string, mixed>> $rows wiersze po normalizacji
 * @return array<int, float> tablica o długości count($rows); [0] = 0.0
 */
function telemetry_cumulative_distances(array $rows): array
{
    $count = count($rows);
    $cumulative = [0.0];
    $total = 0.0;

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
                $dt = ($diff >= 1 && $diff <= 5) ? $diff : 0;
            }
        }

        if ($dt > 0) {
            $total += (($previous['speed_kmh'] + $current['speed_kmh']) / 2) * ($dt / 3600);
        }

        $cumulative[] = $total;
    }

    return $cumulative;
}

/**
 * Etykieta osi czasu: zawsze czas względny od startu trasy (+MM:SS).
 *
 * Oś wykresu nie zależy od synchronizacji NTP — liczy się kolejność
 * rekordów (przy założeniu próbkowania 1 Hz).
 */
function telemetry_label(int $index): string
{
    return sprintf('+%02d:%02d', intdiv($index, 60), $index % 60);
}

/**
 * Wylicza rzeczywistą godzinę rozpoczęcia trasy.
 *
 * Bierze pierwszy zsynchronizowany rekord i odejmuje od jego znacznika
 * liczbę rekordów przed nim (przy założeniu 1 Hz). Gdy trasa nie ma
 * żadnego zsynchronizowanego rekordu, zwraca null.
 *
 * @param array<int, array<string, mixed>> $rows wiersze po normalizacji
 */
function telemetry_start_time(array $rows): ?string
{
    foreach ($rows as $index => $row) {
        if ($row['recorded_at'] === null) {
            continue;
        }

        $timestamp = strtotime($row['recorded_at']);
        if ($timestamp === false) {
            return null;
        }

        return date('Y-m-d H:i:s', $timestamp - $index);
    }

    return null;
}

/**
 * Sekcja KPI.
 *
 * @param array<int, array<string, mixed>> $rows
 * @param array<int, float> $cumulative
 * @return array<string, int|float|null>
 */
function telemetry_kpi(array $rows, array $cumulative): array
{
    $count = count($rows);

    $speeds = array_column($rows, 'speed_kmh');
    $rpms = array_column($rows, 'rpm');
    $coolants = array_column($rows, 'coolant_c');

    $sumSpeed = array_sum($speeds);
    $moving = 0;
    $movingSpeedSum = 0;
    $idle = 0;
    $warmupIndex = null;

    foreach ($rows as $index => $row) {
        if ($row['speed_kmh'] > 0) {
            $moving++;
            $movingSpeedSum += $row['speed_kmh'];
        } elseif ($row['rpm'] > 0) {
            $idle++;
        }

        if ($warmupIndex === null && $row['coolant_c'] >= 85) {
            $warmupIndex = $index;
        }
    }

    $distance = $count > 0 ? $cumulative[$count - 1] : 0.0;

    return [
        'duration_sec'          => $count,
        'moving_sec'            => $moving,
        'idle_sec'              => $idle,
        'distance_km'           => round($distance, 2),
        'avg_speed_kmh'         => $count > 0 ? round($sumSpeed / $count, 1) : 0.0,
        'avg_moving_speed_kmh'  => $moving > 0 ? round($movingSpeedSum / $moving, 1) : 0.0,
        'max_speed_kmh'         => $speeds !== [] ? max($speeds) : 0,
        'max_rpm'               => $rpms !== [] ? max($rpms) : 0,
        'max_coolant_c'         => $coolants !== [] ? max($coolants) : 0,
        'warmup_time_sec'       => $warmupIndex,
        'warmup_distance_km'    => $warmupIndex !== null ? round($cumulative[$warmupIndex], 2) : null,
    ];
}

/**
 * Sekcja timeline (Wykres 1).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>
 */
function telemetry_timeline(array $rows): array
{
    $count = count($rows);
    $bucket = $count > 1200 ? (int) ceil($count / 900) : 1;
    $bucket = max(1, $bucket);

    $labels = [];
    $speed = [];
    $rpm = [];
    $map = [];
    $throttle = [];

    for ($start = 0; $start < $count; $start += $bucket) {
        $end = min($start + $bucket, $count);
        $size = $end - $start;

        $speedSum = 0;
        $rpmSum = 0;
        $mapSum = 0;
        $throttleSum = 0;

        for ($i = $start; $i < $end; $i++) {
            $speedSum += $rows[$i]['speed_kmh'];
            $rpmSum += $rows[$i]['rpm'];
            $mapSum += $rows[$i]['map_kpa'];
            $throttleSum += $rows[$i]['throttle_pct'];
        }

        $labels[] = telemetry_label($start);
        $speed[] = round($speedSum / $size, 1);
        $rpm[] = (int) round($rpmSum / $size);
        $map[] = round($mapSum / $size, 1);
        $throttle[] = round($throttleSum / $size, 1);
    }

    return [
        'bucket_sec'   => $bucket,
        'labels'       => $labels,
        'speed_kmh'    => $speed,
        'rpm'          => $rpm,
        'map_kpa'      => $map,
        'throttle_pct' => $throttle,
    ];
}

/**
 * Sekcja ecodriving (Wykres 2). Każdy wiersz z rpm > 0 trafia do jednej kategorii.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, array{sec:int, pct:float}>
 */
function telemetry_ecodriving(array $rows): array
{
    $counts = [
        'idle'      => 0,
        'dfco'      => 0,
        'high_load' => 0,
        'normal'    => 0,
    ];
    $total = 0;

    foreach ($rows as $row) {
        if ($row['rpm'] <= 0) {
            continue;
        }

        $total++;

        $speed = $row['speed_kmh'];
        $rpm = $row['rpm'];
        $map = $row['map_kpa'];

        if ($speed === 0) {
            $counts['idle']++;
        } elseif ($speed > 10 && $rpm > 1300 && $map <= 27) {
            $counts['dfco']++;
        } elseif ($map > 80 || ($rpm < 1700 && $map > 75)) {
            $counts['high_load']++;
        } else {
            $counts['normal']++;
        }
    }

    $result = [];
    foreach ($counts as $key => $seconds) {
        $result[$key] = [
            'sec' => $seconds,
            'pct' => $total > 0 ? round($seconds / $total * 100, 1) : 0.0,
        ];
    }

    return $result;
}

/**
 * Sekcja gears_load (Wykres 3). Rozkład czasu jazdy na biegach.
 *
 * Biegi 1–5 są dzielone na poziom obciążenia silnika (map_kpa).
 * Luz jest jedną neutralną kategorią i nie jest dzielony według MAP.
 *
 * Liczone są wyłącznie rekordy w ruchu (speed_kmh > 0 && rpm > 0).
 * Rekordy z przedziałów przejściowych przy rpm >= 1050 są pomijane
 * (zmiana biegu / sprzęgło).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array{
 *     gears: array<int, string>,
 *     levels: array<int, array{key:string, label:string, seconds:array<int, int>}>,
 *     gear_totals_sec: array<int, int>,
 *     total_sec: int
 * }
 */
function telemetry_gears_load(array $rows): array
{
    $gears = ['Luz', 'Bieg 1', 'Bieg 2', 'Bieg 3', 'Bieg 4', 'Bieg 5'];

    $levels = [
        'low'     => ['key' => 'low',     'label' => 'Odpuszczony gaz',    'seconds' => array_fill(0, 6, 0)],
        'mid'     => ['key' => 'mid',     'label' => 'Spokojna jazda',     'seconds' => array_fill(0, 6, 0)],
        'high'    => ['key' => 'high',    'label' => 'Wysokie obciążenie', 'seconds' => array_fill(0, 6, 0)],
        'neutral' => ['key' => 'neutral', 'label' => 'Bieg jałowy / luz',  'seconds' => array_fill(0, 6, 0)],
    ];

    $gearTotals = array_fill(0, 6, 0);
    $total = 0;

    foreach ($rows as $row) {
        $speed = $row['speed_kmh'];
        $rpm = $row['rpm'];
        $map_kpa = $row['map_kpa'];

        if ($speed <= 0 || $rpm <= 0) {
            continue;
        }

        $gearIndex = null;

        if ($speed < 8) {
            $gearIndex = $rpm < 1050 && $map_kpa <= 50 ? 0 : 1;
        } else {
            $ratio = $rpm / $speed;

            if ($ratio >= 105.0 && $ratio <= 155.0) {
                $gearIndex = 1;
            } elseif ($ratio >= 56.0 && $ratio <= 74.0) {
                $gearIndex = 2;
            } elseif ($ratio >= 37.0 && $ratio <= 49.0) {
                $gearIndex = 3;
            } elseif ($ratio >= 27.5 && $ratio <= 35.5) {
                $gearIndex = 4;
            } elseif ($ratio >= 21.0 && $ratio <= 27.0) {
                $gearIndex = 5;
            } elseif ($rpm < 1050 && $map_kpa <=50) {
                $gearIndex = 0;
            }
        }

        if ($gearIndex === null) {
            continue;
        }

        if ($gearIndex === 0) {
            // Luz: jedna neutralna kategoria, bez podziału na MAP.
            $levels['neutral']['seconds'][0]++;
        } else {
            if ($map_kpa <= 30) {
                $levelKey = 'low';
            } elseif ($map_kpa <= 75) {
                $levelKey = 'mid';
            } else {
                $levelKey = 'high';
            }

            $levels[$levelKey]['seconds'][$gearIndex]++;
        }

        $gearTotals[$gearIndex]++;
        $total++;
    }

    return [
        'gears'            => $gears,
        'levels'           => array_values($levels),
        'gear_totals_sec'  => $gearTotals,
        'total_sec'        => $total,
    ];
}

/**
 * Sekcja warmup (Wykres 4). Okna po 10 wierszy (10 s).
 *
 * @param array<int, array<string, mixed>> $rows
 * @param array<int, float> $cumulative
 * @return array<string, array<int, int|float>>
 */
function telemetry_warmup(array $rows, array $cumulative): array
{
    $count = count($rows);
    $distance = [];
    $elapsed = [];
    $coolant = [];
    $rpmMax = [];

    for ($start = 0; $start < $count; $start += 10) {
        $end = min($start + 10, $count);
        $maxRpm = 0;

        for ($i = $start; $i < $end; $i++) {
            $maxRpm = max($maxRpm, $rows[$i]['rpm']);
        }

        $distance[] = round($cumulative[$start], 2);
        $elapsed[] = round($start / 60, 2);
        $coolant[] = $rows[$start]['coolant_c'];
        $rpmMax[] = $maxRpm;
    }

    return [
        'distance_km' => $distance,
        'elapsed_min' => $elapsed,
        'coolant_c'   => $coolant,
        'rpm_max'     => $rpmMax,
    ];
}

/**
 * Liczy wszystkie sekcje dla podanej trasy.
 *
 * @param array<int, array<string, mixed>> $rows surowe wiersze z bazy
 * @return array<string, mixed>
 */
function telemetry_compute(array $rows): array
{
    $rows = telemetry_normalize_rows($rows);
    $cumulative = telemetry_cumulative_distances($rows);

    return [
        'record_count'   => count($rows),
        'start_time'     => telemetry_start_time($rows),
        'kpi'            => telemetry_kpi($rows, $cumulative),
        'timeline'       => telemetry_timeline($rows),
        'ecodriving'     => telemetry_ecodriving($rows),
        'gears_load'     => telemetry_gears_load($rows),
        'warmup'         => telemetry_warmup($rows, $cumulative),
    ];
}
