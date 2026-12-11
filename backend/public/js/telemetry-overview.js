/**
 * js/telemetry-overview.js – zbiorczy przegląd tras telemetrii (Chart.js 4).
 *
 * Pobiera dane z api/telemetry_overview.php. Dystans i kategorie
 * ecodrivingu pochodzą z tych samych funkcji co widok pojedynczej trasy.
 */
(() => {
    'use strict';

    const API_OVERVIEW = 'api/telemetry_overview.php';
    const API_TRIPS = 'api/trips.php';
    const DEFAULT_LIMIT = '30';
    const CHART_TRIP_LIMIT = 30;
    const MAX_MANUAL_TRIPS = 100;

    const COLORS = {
        primary: '#4E494B',
        accent: '#C59577',
        secondary: '#8D6E65',
        speed: '#8D6E65',
        distance: 'rgba(197, 149, 119, 0.78)',
        brakes: 'rgba(192, 96, 63, 0.85)',
        accels: 'rgba(197, 149, 119, 0.85)',
        idle: '#8D8A87',
        dfco: '#6E9E6A',
        normal: '#5B7FA6',
        highLoad: '#C0603F',
        grid: 'rgba(78, 73, 75, 0.10)',
        text: '#4E494B',
    };

    const ECO_ORDER = [
        ['idle', 'Postój w korku', COLORS.idle],
        ['dfco', 'Hamowanie silnikiem (DFCO)', COLORS.dfco],
        ['normal', 'Normalna jazda', COLORS.normal],
        ['high_load', 'Wysokie obciążenie / duszenie', COLORS.highLoad],
    ];

    const state = {
        controller: null,
        timer: null,
        pickerTimer: null,
        data: null,
        trips: [],
        tripsLoaded: false,
        selected: new Set(),
        mode: 'auto',
    };

    const charts = {
        distance: null,
        events: null,
        eco: null,
    };

    const chartBoxes = {
        distance: ['overviewChart1Box', 'overviewChart1Empty'],
        events: ['overviewChart2Box', 'overviewChart2Empty'],
        eco: ['overviewChart3Box', 'overviewChart3Empty'],
    };

    const el = (id) => document.getElementById(id);

    function setStatus(text, isError = false) {
        const status = el('overviewStatus');
        if (!status) {
            return;
        }
        status.textContent = text;
        status.classList.toggle('text-danger', isError);
        status.classList.toggle('text-secondary', !isError);
    }

    function formatClock(seconds) {
        const total = Math.max(0, Math.round(Number(seconds) || 0));
        const minutes = Math.floor(total / 60);
        const secs = total % 60;
        return `${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    }

    function formatDuration(seconds) {
        const total = Math.max(0, Math.round(Number(seconds) || 0));
        const minutes = Math.floor(total / 60);
        const secs = total % 60;
        return `${minutes}m ${String(secs).padStart(2, '0')}s`;
    }

    function formatLongDuration(seconds) {
        const total = Math.max(0, Math.round(Number(seconds) || 0));
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);

        if (hours > 0) {
            return `${hours}h ${String(minutes).padStart(2, '0')}m`;
        }

        return `${minutes}m ${String(total % 60).padStart(2, '0')}s`;
    }

    function formatStartTime(value) {
        if (!value) {
            return 'brak danych o godzinie przejazdu';
        }
        const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/.exec(String(value));
        if (!match) {
            return String(value);
        }
        return `${match[1]}-${match[2]}-${match[3]} ${match[4]}:${match[5]}:${match[6]}`;
    }

    function formatShortDate(value) {
        if (!value) {
            return '—';
        }
        const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value));
        return match ? `${match[3]}.${match[2]}` : '—';
    }

    function tripWord(count) {
        const value = Math.abs(Number(count) || 0);
        if (value === 1) {
            return 'trasa';
        }
        if (value % 10 >= 2 && value % 10 <= 4 && (value % 100 < 12 || value % 100 > 14)) {
            return 'trasy';
        }
        return 'tras';
    }

    function tripLabels(trips) {
        return trips.map((trip) => [`#${trip.trip}`, formatShortDate(trip.start_time)]);
    }

    function inputNumber(id, fallback) {
        const raw = el(id).value;
        const value = Number(raw);
        return raw !== '' && Number.isFinite(value) && value >= 0 ? value : fallback;
    }

    function filtersEnabled() {
        return el('overviewFiltersEnabled').checked;
    }

    function filterThresholds() {
        if (!filtersEnabled()) {
            return { duration: 0, distance: 0, rpm: 0 };
        }

        return {
            duration: inputNumber('overviewMinDuration', 60),
            distance: inputNumber('overviewMinDistance', 0.5),
            rpm: inputNumber('overviewMinRpm', 300),
        };
    }

    function tripPassesFilters(trip) {
        const thresholds = filterThresholds();
        const duration = Number(trip.duration_sec) || 0;
        const distance = Number(trip.distance_km) || 0;
        const rpm = Number(trip.max_rpm) || 0;

        if (thresholds.duration > 0 && duration < thresholds.duration) {
            return false;
        }

        if (thresholds.distance > 0 && distance < thresholds.distance) {
            return false;
        }

        return !(thresholds.rpm > 0 && rpm < thresholds.rpm);
    }

    function availableTrips() {
        return state.trips.filter(tripPassesFilters);
    }

    function tripById(id) {
        return state.trips.find((trip) => Number(trip.trip) === Number(id)) || null;
    }

    function parseTripsParam(raw) {
        if (!raw) {
            return [];
        }

        const ids = [];
        const seen = new Set();

        raw.split(',').forEach((part) => {
            const trimmed = part.trim();

            if (!/^[1-9][0-9]{0,9}$/.test(trimmed)) {
                return;
            }

            const id = Number(trimmed);

            if (!Number.isSafeInteger(id) || id <= 0 || seen.has(id)) {
                return;
            }

            if (ids.length >= MAX_MANUAL_TRIPS) {
                return;
            }

            seen.add(id);
            ids.push(id);
        });

        return ids;
    }

    function formatTripOption(trip) {
        const parts = [`#${trip.trip}`];

        if (trip.start_time) {
            parts.push(formatShortDate(trip.start_time));
        }

        parts.push(`${(Number(trip.distance_km) || 0).toFixed(2)} km`);
        parts.push(formatDuration(trip.duration_sec));

        return parts.join(' · ');
    }

    function setChartEmpty(key, isEmpty) {
        const [boxId, emptyId] = chartBoxes[key];
        const box = el(boxId);
        const empty = el(emptyId);

        if (box) {
            box.hidden = isEmpty;
        }
        if (empty) {
            empty.hidden = !isEmpty;
        }
    }

    function destroyChart(key) {
        if (charts[key]) {
            charts[key].destroy();
            charts[key] = null;
        }
    }

    function destroyAllCharts() {
        Object.keys(charts).forEach(destroyChart);
    }

    function resetKpi() {
        [
            'ovDistanceValue', 'ovTripsValue', 'ovTimeValue', 'ovAvgValue', 'ovTrafficValue',
        ].forEach((id) => {
            el(id).textContent = '—';
        });

        [
            'ovDistanceSub', 'ovTripsSub', 'ovTimeSub', 'ovAvgSub', 'ovTrafficSub',
        ].forEach((id) => {
            el(id).textContent = '\u00a0';
        });

        el('overviewChartNote').textContent = '';
    }

    function updateKpi(data) {
        const totals = data.totals || {};
        const filtering = data.filtering || {};

        const trips = Number(totals.trips) || 0;
        const distance = Number(totals.distance_km) || 0;
        const duration = Number(totals.duration_sec) || 0;
        const moving = Number(totals.moving_sec) || 0;
        const idle = Number(totals.idle_sec) || 0;
        const avgMoving = Number(totals.avg_moving_speed_kmh) || 0;
        const avg = Number(totals.avg_speed_kmh) || 0;
        const traffic = Number(totals.traffic_share_pct) || 0;
        const candidates = Number(filtering.candidates) || 0;
        const missing = Array.isArray(filtering.missing) ? filtering.missing : [];
        const manual = data.filters && data.filters.mode === 'manual';

        el('ovDistanceValue').textContent = `${distance.toFixed(2)} km`;
        el('ovDistanceSub').textContent = `łącznie ${formatLongDuration(duration)} jazdy`;

        el('ovTripsValue').textContent = String(trips);

        if (manual) {
            el('ovTripsSub').textContent = missing.length
                ? `wybrane ręcznie; brakuje ${missing.length}`
                : 'wybrane ręcznie';
        } else {
            el('ovTripsSub').textContent = candidates > trips
                ? `z ${candidates} kandydatów po wstępnym sicie`
                : 'wszystkie istotne trasy w analizie';
        }

        el('ovTimeValue').textContent = formatLongDuration(duration);
        el('ovTimeSub').textContent = `w ruchu ${formatClock(moving)} / postój ${formatClock(idle)}`;

        el('ovAvgValue').textContent = `${avgMoving.toFixed(1)} km/h`;
        el('ovAvgSub').textContent = `średnia ogólna ${avg.toFixed(1)} km/h`;

        el('ovTrafficValue').textContent = `${traffic.toFixed(1)}%`;
        el('ovTrafficSub').textContent = 'postój z pracującym silnikiem';
    }

    function tooltipFooter(lines) {
        return lines.filter(Boolean);
    }

    function renderDistanceChart(trips) {
        destroyChart('distance');

        if (!trips.length) {
            setChartEmpty('distance', true);
            return;
        }

        setChartEmpty('distance', false);

        charts.distance = new Chart(el('overviewChartDistance').getContext('2d'), {
            type: 'bar',
            data: {
                labels: tripLabels(trips),
                datasets: [
                    {
                        type: 'bar',
                        label: 'Dystans (km)',
                        data: trips.map((trip) => Number(trip.distance_km) || 0),
                        yAxisID: 'y',
                        backgroundColor: COLORS.distance,
                        borderWidth: 0,
                        borderRadius: 2,
                        maxBarThickness: 34,
                    },
                    {
                        type: 'line',
                        label: 'Śr. prędkość w ruchu (km/h)',
                        data: trips.map((trip) => Number(trip.avg_moving_speed_kmh) || 0),
                        yAxisID: 'y1',
                        borderColor: COLORS.speed,
                        backgroundColor: COLORS.speed,
                        borderWidth: 2,
                        pointRadius: 2,
                        pointHoverRadius: 4,
                        tension: 0.25,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                onClick: (event, elements) => {
                    if (!elements.length || elements[0].datasetIndex !== 0) {
                        return;
                    }

                    const trip = trips[elements[0].index];
                    if (trip) {
                        window.location.href = `telemetry.php?trip=${encodeURIComponent(trip.trip)}`;
                    }
                },
                onHover: (event, elements) => {
                    if (event.native && event.native.target) {
                        event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    }
                },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            title: (items) => {
                                if (!items.length) {
                                    return '';
                                }
                                const trip = trips[items[0].dataIndex];
                                return trip ? `Trasa #${trip.trip}` : '';
                            },
                            label: (context) => {
                                const value = Number(context.parsed.y) || 0;
                                return context.datasetIndex === 0
                                    ? `Dystans: ${value.toFixed(2)} km`
                                    : `Śr. w ruchu: ${value.toFixed(1)} km/h`;
                            },
                            afterBody: (items) => {
                                if (!items.length) {
                                    return '';
                                }
                                const trip = trips[items[0].dataIndex];
                                if (!trip) {
                                    return '';
                                }

                                return tooltipFooter([
                                    `Start: ${formatStartTime(trip.start_time)}`,
                                    `Czas: ${formatDuration(trip.duration_sec)}`,
                                    `Śr. ogólna: ${(Number(trip.avg_speed_kmh) || 0).toFixed(1)} km/h`,
                                    'Kliknij słupek, aby otworzyć trasę.',
                                ]);
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 16 },
                    },
                    y: {
                        beginAtZero: true,
                        position: 'left',
                        title: { display: true, text: 'Dystans (km)' },
                        grid: { color: COLORS.grid },
                    },
                    y1: {
                        beginAtZero: true,
                        position: 'right',
                        title: { display: true, text: 'km/h' },
                        grid: { drawOnChartArea: false },
                    },
                },
            },
        });
    }

    function renderEventsChart(trips) {
        destroyChart('events');

        if (!trips.length) {
            setChartEmpty('events', true);
            return;
        }

        setChartEmpty('events', false);

        charts.events = new Chart(el('overviewChartEvents').getContext('2d'), {
            type: 'bar',
            data: {
                labels: tripLabels(trips),
                datasets: [
                    {
                        label: 'Ostre hamowania / 10 km',
                        data: trips.map((trip) => Number(trip.brakes_per_10km) || 0),
                        backgroundColor: COLORS.brakes,
                        borderWidth: 0,
                        borderRadius: 2,
                        maxBarThickness: 24,
                    },
                    {
                        label: 'Mocne przyspieszenia / 10 km',
                        data: trips.map((trip) => Number(trip.accels_per_10km) || 0),
                        backgroundColor: COLORS.accels,
                        borderWidth: 0,
                        borderRadius: 2,
                        maxBarThickness: 24,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            title: (items) => {
                                if (!items.length) {
                                    return '';
                                }
                                const trip = trips[items[0].dataIndex];
                                return trip ? `Trasa #${trip.trip}` : '';
                            },
                            label: (context) => {
                                const value = Number(context.parsed.y) || 0;
                                return `${context.dataset.label}: ${value.toFixed(2)}`;
                            },
                            afterBody: (items) => {
                                if (!items.length) {
                                    return '';
                                }
                                const trip = trips[items[0].dataIndex];
                                if (!trip) {
                                    return '';
                                }

                                return tooltipFooter([
                                    `Hamowania: ${trip.hard_brakes} / ${(Number(trip.distance_km) || 0).toFixed(2)} km`,
                                    `Przyspieszenia: ${trip.hard_accels} / ${(Number(trip.distance_km) || 0).toFixed(2)} km`,
                                ]);
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 16 },
                    },
                    y: {
                        beginAtZero: true,
                        title: { display: true, text: 'Zdarzenia / 10 km' },
                        grid: { color: COLORS.grid },
                    },
                },
            },
        });
    }

    function renderEcoChart(trips) {
        destroyChart('eco');

        const hasData = trips.some((trip) => ECO_ORDER.some(
            ([key]) => (Number(trip.ecodriving && trip.ecodriving[key] && trip.ecodriving[key].sec) || 0) > 0
        ));

        if (!hasData) {
            setChartEmpty('eco', true);
            return;
        }

        setChartEmpty('eco', false);

        charts.eco = new Chart(el('overviewChartEco').getContext('2d'), {
            type: 'bar',
            data: {
                labels: tripLabels(trips),
                datasets: ECO_ORDER.map(([key, label, color]) => ({
                    label,
                    data: trips.map((trip) => Number(trip.ecodriving && trip.ecodriving[key] && trip.ecodriving[key].pct) || 0),
                    backgroundColor: color,
                    borderWidth: 0,
                    stack: 'eco',
                    maxBarThickness: 34,
                })),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, boxWidth: 10 },
                    },
                    tooltip: {
                        callbacks: {
                            title: (items) => {
                                if (!items.length) {
                                    return '';
                                }
                                const trip = trips[items[0].dataIndex];
                                return trip ? `Trasa #${trip.trip}` : '';
                            },
                            label: (context) => {
                                const value = Number(context.parsed.y) || 0;
                                const trip = trips[context.dataIndex];
                                const key = ECO_ORDER[context.datasetIndex][0];
                                const seconds = Number(trip && trip.ecodriving && trip.ecodriving[key] && trip.ecodriving[key].sec) || 0;
                                return `${context.dataset.label}: ${value.toFixed(1)}% (${formatClock(seconds)})`;
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        stacked: true,
                        grid: { display: false },
                        ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 16 },
                    },
                    y: {
                        stacked: true,
                        beginAtZero: true,
                        max: 100,
                        title: { display: true, text: 'Udział czasu z pracującym silnikiem (%)' },
                        ticks: { callback: (value) => `${value}%` },
                        grid: { color: COLORS.grid },
                    },
                },
            },
        });
    }

    function render(data) {
        const trips = Array.isArray(data.trip_charts) ? data.trip_charts : [];
        const mode = data.filters && data.filters.mode;

        updateKpi(data);

        const shown = Math.min(trips.length, CHART_TRIP_LIMIT);
        el('overviewChartNote').textContent = trips.length
            ? (mode === 'manual'
                ? `Wybrane trasy: ${trips.length}`
                : `Trend: ${shown} ${tripWord(shown)}`)
            : '';

        renderDistanceChart(trips);
        renderEventsChart(trips);
        renderEcoChart(trips);
    }

    function selectedLimit() {
        const value = el('overviewLimit').value;
        return value === 'all' ? 'all' : String(Math.max(1, Number(value) || 30));
    }

    function renderPicker() {
        const list = el('overviewPickerList');
        const count = el('overviewPickerCount');

        if (!list || !count) {
            return;
        }

        if (!state.tripsLoaded) {
            count.textContent = 'Ładowanie…';
            return;
        }

        const available = availableTrips();
        count.textContent = `${available.length} ${tripWord(available.length)}`;
        list.innerHTML = '';

        if (!available.length) {
            const empty = document.createElement('p');
            empty.className = 'overview-picker-empty';
            empty.textContent = state.trips.length
                ? 'Brak tras spełniających filtry jakościowe.'
                : 'Brak tras w bazie.';
            list.appendChild(empty);
            return;
        }

        const fragment = document.createDocumentFragment();

        available.forEach((trip) => {
            const id = `overviewTrip${trip.trip}`;
            const wrapper = document.createElement('div');
            wrapper.className = 'form-check overview-picker-option';

            const input = document.createElement('input');
            input.className = 'form-check-input';
            input.type = 'checkbox';
            input.id = id;
            input.value = String(trip.trip);
            input.checked = state.selected.has(Number(trip.trip));

            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = id;
            label.textContent = formatTripOption(trip);

            wrapper.appendChild(input);
            wrapper.appendChild(label);
            fragment.appendChild(wrapper);
        });

        list.appendChild(fragment);
    }

    function renderChips() {
        const container = el('overviewPickerChips');

        if (!container) {
            return;
        }

        container.innerHTML = '';

        Array.from(state.selected).sort((a, b) => a - b).forEach((id) => {
            const trip = tripById(id);
            const chip = document.createElement('span');
            chip.className = 'overview-picker-chip';

            const text = document.createElement('span');
            text.textContent = trip
                ? `#${trip.trip} · ${formatShortDate(trip.start_time)}`
                : `#${id}`;
            chip.appendChild(text);

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'overview-picker-chip-remove';
            remove.dataset.trip = String(id);
            remove.setAttribute('aria-label', `Usuń trasę #${id} z wyboru`);
            remove.textContent = '×';
            chip.appendChild(remove);

            container.appendChild(chip);
        });
    }

    function syncMode() {
        const manual = state.mode === 'manual';
        const hasSelection = state.selected.size > 0;

        el('overviewLimit').disabled = manual;
        el('overviewGenerate').disabled = !manual || !hasSelection;
        el('overviewClearSelection').disabled = !manual;
    }

    function updatePickerUi() {
        renderPicker();
        renderChips();
        syncMode();
    }

    function selectionStatus() {
        if (state.selected.size === 0) {
            setStatus('Brak wybranych tras. Zaznacz trasy albo wyczyść wybór, aby wrócić do zakresu automatycznego.');
            return;
        }

        setStatus(`Tryb ręczny: ${state.selected.size} ${tripWord(state.selected.size)} — kliknij „Generuj podsumowanie”.`);
    }

    function buildUrl() {
        const params = new URLSearchParams();
        const thresholds = filterThresholds();

        if (state.mode === 'manual') {
            params.set('trips', Array.from(state.selected).sort((a, b) => a - b).join(','));
        } else {
            params.set('limit', selectedLimit());
        }

        params.set('min_duration', String(thresholds.duration));
        params.set('min_distance', String(thresholds.distance));
        params.set('min_rpm', String(thresholds.rpm));

        return `${API_OVERVIEW}?${params.toString()}`;
    }

    function syncUrl() {
        const params = new URLSearchParams();

        if (state.mode === 'manual' && state.selected.size > 0) {
            params.set('trips', Array.from(state.selected).sort((a, b) => a - b).join(','));
        } else {
            params.set('limit', selectedLimit());
        }

        params.set('filters', filtersEnabled() ? '1' : '0');
        params.set('min_duration', String(inputNumber('overviewMinDuration', 60)));
        params.set('min_distance', String(inputNumber('overviewMinDistance', 0.5)));
        params.set('min_rpm', String(inputNumber('overviewMinRpm', 300)));

        window.history.replaceState(null, '', `${window.location.pathname}?${params.toString()}`);
    }

    function syncFilterInputs() {
        const enabled = filtersEnabled();
        ['overviewMinDuration', 'overviewMinDistance', 'overviewMinRpm'].forEach((id) => {
            el(id).disabled = !enabled;
        });
    }

    function readUrl() {
        const params = new URLSearchParams(window.location.search);

        const limit = params.get('limit');
        if (limit === 'all' || limit === '10' || limit === '30') {
            el('overviewLimit').value = limit;
        } else {
            el('overviewLimit').value = DEFAULT_LIMIT;
        }

        const filters = params.get('filters');
        el('overviewFiltersEnabled').checked = filters !== '0';

        const values = [
            ['overviewMinDuration', 'min_duration', 60],
            ['overviewMinDistance', 'min_distance', 0.5],
            ['overviewMinRpm', 'min_rpm', 300],
        ];

        values.forEach(([id, key, fallback]) => {
            const raw = params.get(key);
            const parsed = raw === null ? NaN : Number(raw);
            el(id).value = String(Number.isFinite(parsed) && parsed >= 0 ? parsed : fallback);
        });

        const trips = parseTripsParam(params.get('trips'));
        state.selected = new Set(trips);
        state.mode = trips.length > 0 ? 'manual' : 'auto';

        syncFilterInputs();
    }

    async function fetchJson(url, signal) {
        const response = await fetch(url, {
            signal,
            headers: { Accept: 'application/json' },
        });

        let body = null;
        try {
            body = await response.json();
        } catch (error) {
            body = null;
        }

        if (!response.ok) {
            const message = body && body.message ? body.message : `HTTP ${response.status}`;
            throw new Error(message);
        }

        return body || {};
    }

    async function loadTrips() {
        try {
            const data = await fetchJson(API_TRIPS);
            state.trips = Array.isArray(data.trips) ? data.trips : [];
        } catch (error) {
            state.trips = [];
            setStatus(`Nie udało się pobrać listy tras: ${error.message}`, true);
        } finally {
            state.tripsLoaded = true;
        }
    }

    function applyStatus(data) {
        const filtering = data.filtering || {};
        const filters = data.filters || {};
        const selected = Number(filtering.selected) || 0;
        const candidates = Number(filtering.candidates) || 0;
        const missing = Array.isArray(filtering.missing) ? filtering.missing : [];

        if (filters.mode === 'manual') {
            if (selected === 0) {
                setStatus('Nie znaleziono danych dla wybranych tras.', true);
                return;
            }

            const parts = [`Analiza ręczna: ${selected} ${tripWord(selected)}.`];

            if (missing.length) {
                parts.push(`Pominięto nieistniejące: ${missing.map((id) => `#${id}`).join(', ')}.`);
            }

            setStatus(parts.join(' '), missing.length > 0);
            return;
        }

        if (selected === 0) {
            setStatus(candidates === 0
                ? 'Brak tras w bazie.'
                : 'Brak tras spełniających wybrane kryteria.');
            return;
        }

        const scope = filters.limit === 'all'
            ? `wszystkie istotne trasy (${selected})`
            : `ostatnie ${selected} ${tripWord(selected)}`;

        setStatus(`Analiza: ${scope} · kandydatów po wstępnym sicie: ${candidates}.`);
    }

    async function loadOverview(mode) {
        if (state.controller) {
            state.controller.abort();
        }

        const controller = new AbortController();
        state.controller = controller;

        syncUrl();
        el('overviewRefresh').disabled = true;
        setStatus(mode === 'manual' ? 'Ładowanie wybranych tras…' : 'Ładowanie danych zbiorczych…');

        try {
            const data = await fetchJson(buildUrl(), controller.signal);
            state.data = data;
            destroyAllCharts();
            render(data);
            applyStatus(data);
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            destroyAllCharts();
            resetKpi();
            Object.keys(chartBoxes).forEach((key) => setChartEmpty(key, true));
            setStatus(`Błąd: ${error.message}`, true);
        } finally {
            if (state.controller === controller) {
                state.controller = null;
                el('overviewRefresh').disabled = false;
            }
        }
    }

    function refreshAuto() {
        state.mode = 'auto';
        syncMode();
        return loadOverview('auto');
    }

    function refreshManual() {
        if (state.mode !== 'manual' || state.selected.size === 0) {
            return;
        }

        return loadOverview('manual');
    }

    function handlePickerChange(event) {
        const input = event.target;

        if (!(input instanceof HTMLInputElement) || input.type !== 'checkbox') {
            return;
        }

        const id = Number(input.value);

        if (!Number.isSafeInteger(id) || id <= 0) {
            return;
        }

        if (input.checked) {
            if (state.selected.size >= MAX_MANUAL_TRIPS) {
                input.checked = false;
                setStatus(`Można wybrać maksymalnie ${MAX_MANUAL_TRIPS} tras.`, true);
                return;
            }

            state.selected.add(id);
            state.mode = 'manual';
            renderChips();
            syncMode();
            syncUrl();
            selectionStatus();
            return;
        }

        state.selected.delete(id);
        renderChips();
        syncMode();
        syncUrl();

        if (state.selected.size === 0) {
            refreshAuto();
        } else {
            selectionStatus();
        }
    }

    function handleChipClick(event) {
        const button = event.target.closest('button[data-trip]');

        if (!button) {
            return;
        }

        const id = Number(button.dataset.trip);

        if (!Number.isSafeInteger(id) || id <= 0) {
            return;
        }

        state.selected.delete(id);

        const input = el('overviewPickerList').querySelector(`input[value="${id}"]`);
        if (input) {
            input.checked = false;
        }

        renderChips();
        syncMode();
        syncUrl();

        if (state.selected.size === 0) {
            refreshAuto();
        } else {
            selectionStatus();
        }
    }

    function clearSelection() {
        state.selected.clear();
        state.mode = 'auto';
        updatePickerUi();
        syncUrl();
        refreshAuto();
    }

    function handleFiltersChanged() {
        const available = new Set(availableTrips().map((trip) => Number(trip.trip)));
        let pruned = 0;

        state.selected.forEach((id) => {
            if (!available.has(id)) {
                state.selected.delete(id);
                pruned++;
            }
        });

        if (state.selected.size === 0 && state.mode === 'manual') {
            state.mode = 'auto';
        }

        updatePickerUi();
        syncUrl();

        if (state.mode === 'manual') {
            if (pruned > 0) {
                setStatus(`Filtry ukryły ${pruned} ${tripWord(pruned)} z wyboru. Wybierz trasy ponownie i kliknij „Generuj podsumowanie”.`);
            } else {
                selectionStatus();
            }

            return;
        }

        scheduleRefresh();
    }

    function scheduleRefresh() {
        if (state.timer) {
            window.clearTimeout(state.timer);
        }

        state.timer = window.setTimeout(() => {
            state.timer = null;
            refreshAuto();
        }, 450);
    }

    function scheduleFilterUpdate() {
        if (state.pickerTimer) {
            window.clearTimeout(state.pickerTimer);
        }

        state.pickerTimer = window.setTimeout(() => {
            state.pickerTimer = null;
            handleFiltersChanged();
        }, 250);
    }

    function bindEvents() {
        el('overviewLimit').addEventListener('change', () => {
            if (state.mode !== 'manual') {
                refreshAuto();
            }
        });

        el('overviewFiltersEnabled').addEventListener('change', () => {
            syncFilterInputs();
            handleFiltersChanged();
        });

        ['overviewMinDuration', 'overviewMinDistance', 'overviewMinRpm'].forEach((id) => {
            el(id).addEventListener('input', scheduleFilterUpdate);
        });

        el('overviewRefresh').addEventListener('click', () => {
            if (state.mode === 'manual') {
                refreshManual();
            } else {
                refreshAuto();
            }
        });

        el('overviewGenerate').addEventListener('click', refreshManual);
        el('overviewClearSelection').addEventListener('click', clearSelection);
        el('overviewPickerList').addEventListener('change', handlePickerChange);
        el('overviewPickerChips').addEventListener('click', handleChipClick);
    }

    async function init() {
        if (typeof Chart === 'undefined') {
            setStatus('Nie udało się załadować biblioteki Chart.js.', true);
            return;
        }

        Chart.defaults.color = COLORS.text;
        Chart.defaults.borderColor = COLORS.grid;
        Chart.defaults.font.family = "'Segoe UI', system-ui, -apple-system, sans-serif";

        readUrl();
        bindEvents();

        await loadTrips();

        if (state.mode === 'manual') {
            const available = new Set(availableTrips().map((trip) => Number(trip.trip)));

            state.selected.forEach((id) => {
                if (!available.has(id)) {
                    state.selected.delete(id);
                }
            });

            if (state.selected.size === 0) {
                state.mode = 'auto';
            }
        }

        updatePickerUi();
        syncFilterInputs();

        if (state.mode === 'manual' && state.selected.size > 0) {
            await refreshManual();
        } else {
            await refreshAuto();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
