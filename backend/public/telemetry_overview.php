<?php
/**
 * telemetry_overview.php – zbiorczy przegląd tras telemetrii OBD-II
 * (wymaga logowania).
 *
 * Dane pobiera z api/telemetry_overview.php. Dystans i kategorie
 * ecodrivingu są liczone tymi samymi funkcjami co widok pojedynczej trasy.
 */

declare(strict_types=1);

require __DIR__ . '/db.php';

require_login();

$pageTitle = 'Przegląd zbiorczy';
$activePage = 'telemetry';
$activeTelemetryTab = 'overview';
$useOverviewCharts = true;

require __DIR__ . '/partials/header.php';
?>

<div class="mb-3">
    <h1 class="h3 fw-bold mb-1">Przegląd zbiorczy</h1>
    <p class="text-secondary mb-0">Trendy dystansu, dynamiki jazdy i ecodrivingu na wielu trasach.</p>
</div>

<?php require __DIR__ . '/partials/telemetry-tabs.php'; ?>

<section class="card trip-toolbar mb-4">
    <div class="trip-toolbar-main">
        <div class="trip-toolbar-row">
            <div class="trip-toolbar-field">
                <label for="overviewLimit" class="form-label">Zakres automatyczny</label>
                <div class="trip-toolbar-controls">
                    <select id="overviewLimit" class="form-select">
                        <option value="10">Ostatnie 10 istotnych tras</option>
                        <option value="30" selected>Ostatnie 30 istotnych tras</option>
                        <option value="all">Wszystkie istotne trasy</option>
                    </select>
                    <button id="overviewRefresh" class="btn btn-primary" type="button">Odśwież</button>
                </div>
            </div>
            <div id="overviewStatus" class="trip-toolbar-status" role="status" aria-live="polite"></div>
        </div>
    </div>

    <fieldset class="trip-filters">
        <legend class="visually-hidden">Filtry jakościowe tras</legend>
        <div class="trip-filters-title" aria-hidden="true">Filtry jakościowe</div>
        <div class="trip-filters-list">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="overviewFiltersEnabled" checked>
                <label class="form-check-label fw-semibold" for="overviewFiltersEnabled">Pomijaj krótkie i testowe trasy</label>
            </div>
            <div class="overview-threshold">
                <label for="overviewMinDuration">Min. czas (s)</label>
                <input type="number" class="form-control form-control-sm" id="overviewMinDuration" value="60" min="0" step="10" inputmode="numeric">
            </div>
            <div class="overview-threshold">
                <label for="overviewMinDistance">Min. dystans (km)</label>
                <input type="number" class="form-control form-control-sm" id="overviewMinDistance" value="0.5" min="0" step="0.1" inputmode="decimal">
            </div>
            <div class="overview-threshold">
                <label for="overviewMinRpm">Min. max RPM</label>
                <input type="number" class="form-control form-control-sm" id="overviewMinRpm" value="300" min="0" step="100" inputmode="numeric">
            </div>
        </div>
    </fieldset>

    <fieldset class="trip-filters overview-picker">
        <legend class="visually-hidden">Ręczny wybór tras</legend>
        <div class="trip-filters-title" aria-hidden="true">Ręczny wybór tras</div>
        <p class="overview-picker-hint">Filtry jakościowe określają, które trasy są dostępne na liście.</p>
        <details class="overview-picker-details">
            <summary>
                <span>Wybierz trasy</span>
                <span id="overviewPickerCount" class="overview-picker-count">Ładowanie…</span>
            </summary>
            <div id="overviewPickerList" class="overview-picker-list" role="group" aria-label="Dostępne trasy">
                <p class="overview-picker-empty">Ładowanie listy tras…</p>
            </div>
        </details>
        <div id="overviewPickerChips" class="overview-picker-chips" aria-live="polite"></div>
        <div class="overview-picker-actions">
            <button id="overviewGenerate" class="btn btn-primary" type="button" disabled>Generuj podsumowanie</button>
            <button id="overviewClearSelection" class="btn btn-outline-secondary" type="button" disabled>Wyczyść wybór</button>
        </div>
    </fieldset>
</section>

<div class="card kpi-panel mb-4">
    <div class="card-header">
        <h2 class="h6 mb-0">Podsumowanie zbiorcze</h2>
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
                    <th scope="row" class="kpi-table-name">Dystans łączny</th>
                    <td class="kpi-table-value" id="ovDistanceValue">—</td>
                    <td class="kpi-table-sub" id="ovDistanceSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Liczba przejazdów</th>
                    <td class="kpi-table-value" id="ovTripsValue">—</td>
                    <td class="kpi-table-sub" id="ovTripsSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Czas za kierownicą</th>
                    <td class="kpi-table-value" id="ovTimeValue">—</td>
                    <td class="kpi-table-sub" id="ovTimeSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Średnia prędkość w ruchu</th>
                    <td class="kpi-table-value" id="ovAvgValue">—</td>
                    <td class="kpi-table-sub" id="ovAvgSub">&nbsp;</td>
                </tr>
                <tr>
                    <th scope="row" class="kpi-table-name">Udział korków</th>
                    <td class="kpi-table-value" id="ovTrafficValue">—</td>
                    <td class="kpi-table-sub" id="ovTrafficSub">&nbsp;</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="row g-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h6 mb-0">Dystans i tempo kolejnych tras</h2>
                <span id="overviewChartNote" class="small fw-normal text-secondary"></span>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-lg" id="overviewChart1Box">
                    <canvas id="overviewChartDistance"></canvas>
                </div>
                <div id="overviewChart1Empty" class="chart-empty" hidden>
                    Brak tras spełniających wybrane kryteria.
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0">Indeks dynamiki jazdy</h2>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-lg" id="overviewChart2Box">
                    <canvas id="overviewChartEvents"></canvas>
                </div>
                <div id="overviewChart2Empty" class="chart-empty" hidden>
                    Brak danych o zdarzeniach w wybranych trasach.
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0">Trend ecodrivingu</h2>
            </div>
            <div class="card-body">
                <div class="chart-box chart-box-lg" id="overviewChart3Box">
                    <canvas id="overviewChartEco"></canvas>
                </div>
                <div id="overviewChart3Empty" class="chart-empty" hidden>
                    Brak sekund z pracującym silnikiem w wybranych trasach.
                </div>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
