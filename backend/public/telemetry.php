<?php
/**
 * telemetry.php – panel wykresów telemetrii OBD-II (wymaga logowania).
 *
 * Dane pobiera z api/trips.php i api/trip_details.php.
 * Link z powiadomienia Android (?trip=ID) wraca tu po zalogowaniu.
 */

declare(strict_types=1);

require __DIR__ . '/db.php';

require_login();

$pageTitle = 'Telemetria';
$activePage = 'telemetry';
$activeTelemetryTab = 'single';
$useCharts = true;

require __DIR__ . '/partials/header.php';
?>

<div class="mb-3">
    <h1 class="h3 fw-bold mb-1">Telemetria OBD-II</h1>
    <p class="text-secondary mb-0">Przebieg trasy, ecodriving, mapa biegów i nagrzewanie silnika.</p>
</div>

<?php require __DIR__ . '/partials/telemetry-tabs.php'; ?>

<section class="card trip-toolbar mb-4">
    <div class="trip-toolbar-main">
        <div class="trip-toolbar-row">
            <div class="trip-toolbar-field">
                <label for="tripSelect" class="form-label">Trasa</label>
                <div class="trip-toolbar-controls">
                    <select id="tripSelect" class="form-select" disabled>
                        <option>Ładowanie…</option>
                    </select>
                    <button id="refreshBtn" class="btn btn-primary" type="button">Odśwież</button>
                </div>
            </div>
            <div id="statusMessage" class="trip-toolbar-status" role="status" aria-live="polite"></div>
        </div>
    </div>

    <fieldset class="trip-filters">
        <legend class="visually-hidden">Filtry tras</legend>
        <div class="trip-filters-title" aria-hidden="true">Ukryj trasy</div>
        <div class="trip-filters-list">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="filterAll">
                <label class="form-check-label fw-semibold" for="filterAll">Zaznacz wszystkie</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="hideShort" checked>
                <label class="form-check-label" for="hideShort">Krótkie (&lt; 60 s)</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="hideNoEngine">
                <label class="form-check-label" for="hideNoEngine">Bez silnika (RPM &lt; 300)</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="hideLowDistance">
                <label class="form-check-label" for="hideLowDistance">Dystans (&lt; 100 m)</label>
            </div>
        </div>
    </fieldset>
</section>

<div class="card kpi-panel mb-4">
    <div class="card-header">
        <h2 class="h6 mb-0">Podsumowanie trasy</h2>
    </div>
    <div class="card-body p-0">
        <table class="table table-sm kpi-table mb-0">
            <thead>
                <tr>
                    <th scope="col">Parametr</th>
                    <th scope="col">Wartość</th>
                    <th scope="col">Szczegóły</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th scope="row" class="kpi-table-name">Dystans</th>
                    <td class="kpi-table-value" id="kpiDistanceValue">—</td>
                    <td class="kpi-table-sub" id="kpiDistanceSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Czas jazdy / postoju</th>
                    <td class="kpi-table-value" id="kpiTimeValue">—</td>
                    <td class="kpi-table-sub" id="kpiTimeSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Średnia prędkość w ruchu</th>
                    <td class="kpi-table-value" id="kpiAvgValue">—</td>
                    <td class="kpi-table-sub" id="kpiAvgSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Prędkość maksymalna</th>
                    <td class="kpi-table-value" id="kpiVmaxValue">—</td>
                    <td class="kpi-table-sub" id="kpiVmaxSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Nagrzewanie do 85&nbsp;°C</th>
                    <td class="kpi-table-value" id="kpiWarmupValue">—</td>
                    <td class="kpi-table-sub" id="kpiWarmupSub">&nbsp;</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="row g-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h6 mb-0">Przebieg trasy</h2>
                <span id="bucketNote" class="small fw-normal text-secondary"></span>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-lg">
                    <canvas id="chartTimeline"></canvas>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <h2 class="h6 mb-0">Struktura jazdy i ecodriving</h2>
            </div>
            <div class="card-body">
                <div class="chart-box">
                    <canvas id="chartEco"></canvas>
                </div>
                <div id="ecoEmpty" class="chart-empty" hidden>
                    Brak danych z pracującym silnikiem dla tej trasy.
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100 chart-card-fill">
            <div class="card-header">
                <h2 class="h6 mb-0">Rozkład biegów i obciążenia</h2>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-fill">
                    <canvas id="chartGears"></canvas>
                </div>
                <div id="gearsEmpty" class="chart-empty" hidden>
                    Brak sklasyfikowanych danych w ruchu dla tej trasy.
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0">Krzywa nagrzewania silnika</h2>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-lg">
                    <canvas id="chartWarmup"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
