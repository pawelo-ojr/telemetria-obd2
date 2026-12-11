/**
 * js/telemetry-charts.js – panel wykresów telemetrii OBD-II (Chart.js 4).
 *
 * Pobiera listę tras z api/trips.php i szczegóły z api/trip_details.php.
 */
(() => {
    'use strict';

    const API_TRIPS = 'api/trips.php';
    const API_DETAILS = 'api/trip_details.php';
    const SHORT_TRIP_SEC = 60;
    const NO_ENGINE_RPM = 300;
    const LOW_DISTANCE_M = 100;

    const COLORS = {
        primary: '#4E494B',
        accent: '#C59577',
        secondary: '#8D6E65',
        speed: '#8D6E65',
        rpm: '#C59577',
        map: '#5B7FA6',
        idle: '#8D8A87',
        dfco: '#6E9E6A',
        normal: '#5B7FA6',
        highLoad: '#C0603F',
        grid: 'rgba(78, 73, 75, 0.10)',
        text: '#4E494B',
        tooltipBg: 'rgba(78, 73, 75, 0.94)',
    };

    const LOAD_COLORS = {
        low: 'rgba(91, 127, 166, 0.85)',
        mid: 'rgba(110, 158, 106, 0.85)',
        high: 'rgba(192, 96, 63, 0.85)',
        neutral: 'rgba(141, 138, 135, 0.85)',
    };

    const state = {
        trips: [],
        currentTrip: null,
        detailsController: null,
    };

    const charts = {
        timeline: null,
        eco: null,
        gears: null,
        warmup: null,
    };

    const el = (id) => document.getElementById(id);

    function setStatus(text, isError = false) {
        const status = el('statusMessage');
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

    function formatDateTime(value) {
        if (!value) {
            return 'brak danych o godzinie przejazdu';
        }
        const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(value));
        if (!match) {
            return String(value);
        }
        return `${match[1]}-${match[2]}-${match[3]} ${match[4]}:${match[5]}`;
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

    function tripLabel(trip) {
        const date = formatDateTime(trip.start_time);
        const km = Number(trip.distance_km || 0).toFixed(2);
        return `Trasa #${trip.trip} | ${date} | ${km} km | ${formatDuration(trip.duration_sec)}`;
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

    function visibleTrips() {
        const hideShort = el('hideShort').checked;
        const hideNoEngine = el('hideNoEngine').checked;
        const hideLowDistance = el('hideLowDistance').checked;

        return state.trips.filter((trip) =>
            (!hideShort || Number(trip.duration_sec) >= SHORT_TRIP_SEC) &&
            (!hideNoEngine || Number(trip.max_rpm) >= NO_ENGINE_RPM) &&
            (!hideLowDistance || Number(trip.distance_m) >= LOW_DISTANCE_M)
        );
    }

    function syncMasterFilter() {
        const boxes = [el('hideShort'), el('hideNoEngine'), el('hideLowDistance')];
        const checked = boxes.filter((box) => box.checked).length;
        const master = el('filterAll');

        master.checked = checked === boxes.length;
        master.indeterminate = checked > 0 && checked < boxes.length;
    }

    function applyFilters() {
        const trips = visibleTrips();

        if (trips.length === 0) {
            populateSelect([], null);
            clearCharts();
            resetKpi();
            setStatus(state.trips.length === 0
                ? 'Brak tras do wyświetlenia.'
                : 'Brak tras spełniających wybrane filtry.');
            return;
        }

        const currentVisible = trips.some((trip) => trip.trip === state.currentTrip);
        const target = currentVisible ? state.currentTrip : trips[0].trip;

        populateSelect(trips, target);

        if (target !== state.currentTrip) {
            loadDetails(target);
        }
    }

    function populateSelect(trips, selectedTrip) {
        const select = el('tripSelect');
        select.replaceChildren();

        trips.forEach((trip) => {
            const option = document.createElement('option');
            option.value = String(trip.trip);
            option.textContent = tripLabel(trip);
            option.selected = trip.trip === selectedTrip;
            select.appendChild(option);
        });

        select.disabled = trips.length === 0;
    }

    function destroyChart(key) {
        if (charts[key]) {
            charts[key].destroy();
            charts[key] = null;
        }
    }

    function clearCharts() {
        Object.keys(charts).forEach(destroyChart);

        const ecoBox = el('chartEco').closest('.chart-box');
        const gearsBox = el('chartGears').closest('.chart-box');
        if (ecoBox) {
            ecoBox.hidden = false;
        }
        if (gearsBox) {
            gearsBox.hidden = false;
        }
        el('ecoEmpty').hidden = true;
        el('gearsEmpty').hidden = true;
        el('bucketNote').textContent = '';
    }

    function resetKpi() {
        [
            'kpiDistanceValue', 'kpiTimeValue', 'kpiAvgValue', 'kpiVmaxValue', 'kpiWarmupValue',
        ].forEach((id) => {
            el(id).textContent = '—';
        });

        [
            'kpiDistanceSub', 'kpiTimeSub', 'kpiAvgSub', 'kpiVmaxSub', 'kpiWarmupSub',
        ].forEach((id) => {
            el(id).textContent = '\u00a0';
        });
    }

    function updateKpi(kpi) {
        const distance = Number(kpi.distance_km) || 0;
        const duration = Number(kpi.duration_sec) || 0;
        const moving = Number(kpi.moving_sec) || 0;
        const idle = Number(kpi.idle_sec) || 0;
        const avgMoving = Number(kpi.avg_moving_speed_kmh) || 0;
        const avg = Number(kpi.avg_speed_kmh) || 0;
        const vmax = Number(kpi.max_speed_kmh) || 0;
        const maxRpm = Number(kpi.max_rpm) || 0;

        el('kpiDistanceValue').textContent = `${distance.toFixed(2)} km`;
        el('kpiDistanceSub').textContent = `Całkowity czas przejazdu: ${formatClock(duration)}`;

        el('kpiTimeValue').textContent = `${formatClock(moving)} / ${formatClock(idle)}`;
        el('kpiTimeSub').textContent = 'jazda / postój';

        el('kpiAvgValue').textContent = `${avgMoving.toFixed(1)} km/h`;
        el('kpiAvgSub').textContent = `średnia ogólna ${avg.toFixed(1)} km/h`;

        el('kpiVmaxValue').textContent = `${vmax} km/h`;
        el('kpiVmaxSub').textContent = `max RPM: ${maxRpm}`;

        if (kpi.warmup_time_sec === null || kpi.warmup_time_sec === undefined) {
            el('kpiWarmupValue').textContent = '—';
            el('kpiWarmupSub').textContent = 'nie osiągnięto 85 °C';
        } else {
            el('kpiWarmupValue').textContent = formatClock(kpi.warmup_time_sec);
            el('kpiWarmupSub').textContent = `${(Number(kpi.warmup_distance_km) || 0).toFixed(2)} km`;
        }
    }

    function renderTimeline(timeline) {
        destroyChart('timeline');

        const bucket = Number(timeline.bucket_sec) || 1;
        el('bucketNote').textContent = bucket > 1 ? `Uśredniono co ${bucket}s` : '';

        charts.timeline = new Chart(el('chartTimeline').getContext('2d'), {
            type: 'line',
            data: {
                labels: timeline.labels || [],
                datasets: [
                    {
                        label: 'Prędkość (km/h)',
                        data: timeline.speed_kmh || [],
                        yAxisID: 'y',
                        borderColor: COLORS.speed,
                        backgroundColor: 'transparent',
                        borderWidth: 2,
                        pointRadius: 0,
                        tension: 0.2,
                    },
                    {
                        label: 'Obroty (RPM)',
                        data: timeline.rpm || [],
                        yAxisID: 'y1',
                        borderColor: COLORS.rpm,
                        backgroundColor: 'transparent',
                        borderWidth: 1.5,
                        pointRadius: 0,
                        tension: 0.2,
                    },
                    {
                        label: 'MAP (kPa)',
                        data: timeline.map_kpa || [],
                        yAxisID: 'y2',
                        borderColor: COLORS.map,
                        backgroundColor: 'transparent',
                        borderWidth: 1,
                        pointRadius: 0,
                        tension: 0.2,
                        hidden: true,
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
                            label: (context) => `${context.dataset.label}: ${context.parsed.y}`,
                        },
                    },
                },
                scales: {
                    x: {
                        title: { display: true, text: 'Czas od startu' },
                        ticks: { maxTicksLimit: 12, maxRotation: 0, autoSkip: true },
                        grid: { color: COLORS.grid },
                    },
                    y: {
                        beginAtZero: true,
                        position: 'left',
                        title: { display: true, text: 'km/h' },
                        grid: { color: COLORS.grid },
                    },
                    y1: {
                        beginAtZero: true,
                        position: 'right',
                        title: { display: true, text: 'RPM' },
                        grid: { drawOnChartArea: false },
                    },
                    y2: {
                        beginAtZero: true,
                        position: 'right',
                        display: false,
                        title: { display: true, text: 'kPa' },
                        grid: { drawOnChartArea: false },
                    },
                },
            },
        });
    }

    function renderEco(ecodriving) {
        destroyChart('eco');

        const order = [
            ['idle', 'Postój w korku', COLORS.idle],
            ['dfco', 'Hamowanie silnikiem (DFCO)', COLORS.dfco],
            ['normal', 'Normalna jazda', COLORS.normal],
            ['high_load', 'Wysokie obciążenie / duszenie', COLORS.highLoad],
        ];

        const values = order.map(([key]) => Number(ecodriving[key] && ecodriving[key].sec) || 0);
        const total = values.reduce((sum, value) => sum + value, 0);

        const box = el('chartEco').closest('.chart-box');
        box.hidden = total === 0;
        el('ecoEmpty').hidden = total > 0;

        if (total === 0) {
            return;
        }

        charts.eco = new Chart(el('chartEco').getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: order.map(([, label]) => label),
                datasets: [{
                    data: values,
                    backgroundColor: order.map(([, , color]) => color),
                    borderColor: '#fff',
                    borderWidth: 2,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                cutout: '58%',
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: (context) => {
                                const value = Number(context.parsed) || 0;
                                const pct = total > 0 ? (value / total) * 100 : 0;
                                return `${context.label}: ${formatClock(value)} (${pct.toFixed(1)}%)`;
                            },
                        },
                    },
                },
            },
        });
    }

    function renderGearsLoad(gearLoad) {
        destroyChart('gears');

        const gears = Array.isArray(gearLoad.gears) ? gearLoad.gears : [];
        const levels = Array.isArray(gearLoad.levels) ? gearLoad.levels : [];
        const gearTotals = Array.isArray(gearLoad.gear_totals_sec) ? gearLoad.gear_totals_sec : [];
        const total = Number(gearLoad.total_sec) || 0;

        const box = el('chartGears').closest('.chart-box');
        box.hidden = total === 0;
        el('gearsEmpty').hidden = total > 0;

        if (total === 0 || gears.length === 0 || levels.length === 0) {
            return;
        }

        const percent = (seconds) => (Number(seconds) || 0) / total * 100;

        charts.gears = new Chart(el('chartGears').getContext('2d'), {
            type: 'bar',
            data: {
                labels: gears,
                datasets: levels.map((level) => ({
                    label: level.label,
                    data: (level.seconds || []).map(percent),
                    backgroundColor: LOAD_COLORS[level.key] || COLORS.secondary,
                    borderWidth: 0,
                    stack: 'load',
                })),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'nearest', intersect: true },
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom',
                        labels: { usePointStyle: true, boxWidth: 10 },
                    },
                    tooltip: {
                        filter: (item) => Number(item.raw) > 0,
                        callbacks: {
                            label: (context) => {
                                const level = levels[context.datasetIndex];
                                if (!level) {
                                    return '';
                                }

                                const seconds = Number((level.seconds || [])[context.dataIndex]) || 0;
                                return `${level.label}: ${formatClock(seconds)} (${percent(seconds).toFixed(1)}%)`;
                            },
                            footer: (items) => {
                                if (!items.length) {
                                    return '';
                                }

                                const index = items[0].dataIndex;
                                const seconds = Number(gearTotals[index]) || 0;
                                const label = index === 0 ? 'Razem na luzie' : 'Razem na biegu';
                                return `${label}: ${formatClock(seconds)}`;
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                    },
                    y: {
                        beginAtZero: true,
                        grace: '10%',
                        title: { display: true, text: 'Udział czasu jazdy (%)' },
                        ticks: { callback: (value) => `${value}%` },
                        grid: { color: COLORS.grid },
                    },
                },
            },
        });
    }

    const coldZonePlugin = {
        id: 'coldZone',
        beforeDatasetsDraw(chart) {
            const { ctx, chartArea, scales } = chart;
            if (!ctx || !chartArea || !scales.y) {
                return;
            }

            const yCold = scales.y.getPixelForValue(70);
            const yWarm = scales.y.getPixelForValue(85);

            const coldTop = Math.max(chartArea.top, Math.min(yCold, chartArea.bottom));
            if (coldTop < chartArea.bottom) {
                ctx.save();
                ctx.fillStyle = 'rgba(91, 127, 166, 0.10)';
                ctx.fillRect(chartArea.left, coldTop, chartArea.width, chartArea.bottom - coldTop);
                ctx.restore();
            }

            if (yWarm >= chartArea.top && yWarm <= chartArea.bottom) {
                ctx.save();
                ctx.beginPath();
                ctx.setLineDash([6, 4]);
                ctx.strokeStyle = 'rgba(192, 96, 63, 0.85)';
                ctx.lineWidth = 1;
                ctx.moveTo(chartArea.left, yWarm);
                ctx.lineTo(chartArea.right, yWarm);
                ctx.stroke();
                ctx.setLineDash([]);
                ctx.fillStyle = 'rgba(192, 96, 63, 0.95)';
                ctx.font = '11px system-ui, sans-serif';
                ctx.textAlign = 'right';
                ctx.fillText('85 °C', chartArea.right - 4, yWarm - 4);
                ctx.restore();
            }
        },
    };

    function renderWarmup(warmup, kpi) {
        destroyChart('warmup');

        const distance = warmup.distance_km || [];
        const elapsed = warmup.elapsed_min || [];
        const coolant = warmup.coolant_c || [];
        const rpmMax = warmup.rpm_max || [];
        const useDistance = (Number(kpi.distance_km) || 0) > 0 && distance.some((value) => Number(value) > 0);
        const xValues = useDistance ? distance : elapsed;

        const coolantPoints = coolant.map((value, index) => ({
            x: Number(xValues[index]) || 0,
            y: Number(value) || 0,
        }));

        const rpmPoints = rpmMax.map((value, index) => ({
            x: Number(xValues[index]) || 0,
            y: Number(value) || 0,
        }));

        charts.warmup = new Chart(el('chartWarmup').getContext('2d'), {
            type: 'line',
            data: {
                datasets: [
                    {
                        label: 'Temperatura płynu (°C)',
                        data: coolantPoints,
                        yAxisID: 'y',
                        borderColor: COLORS.secondary,
                        backgroundColor: 'transparent',
                        borderWidth: 2,
                        pointRadius: 2,
                        pointBackgroundColor: COLORS.secondary,
                        tension: 0.25,
                    },
                    {
                        label: 'Maks. obroty w oknie (RPM)',
                        data: rpmPoints,
                        yAxisID: 'y1',
                        borderColor: 'rgba(197, 149, 119, 0.55)',
                        backgroundColor: 'transparent',
                        borderWidth: 1.5,
                        pointRadius: 0,
                        tension: 0.2,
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
                                const x = Number(items[0].parsed.x) || 0;
                                return useDistance ? `Dystans: ${x.toFixed(2)} km` : `Czas: ${x.toFixed(1)} min`;
                            },
                            label: (context) => `${context.dataset.label}: ${context.parsed.y}`,
                        },
                    },
                },
                scales: {
                    x: {
                        type: 'linear',
                        title: {
                            display: true,
                            text: useDistance ? 'Dystans (km)' : 'Czas (min)',
                        },
                        ticks: { maxTicksLimit: 12, maxRotation: 0, autoSkip: true },
                        grid: { color: COLORS.grid },
                    },
                    y: {
                        position: 'left',
                        suggestedMin: 0,
                        suggestedMax: 100,
                        title: { display: true, text: '°C' },
                        grid: { color: COLORS.grid },
                    },
                    y1: {
                        beginAtZero: true,
                        position: 'right',
                        title: { display: true, text: 'RPM' },
                        grid: { drawOnChartArea: false },
                    },
                },
            },
            plugins: [coldZonePlugin],
        });
    }

    async function loadDetails(trip) {
        if (!Number.isFinite(trip)) {
            return;
        }

        if (state.detailsController) {
            state.detailsController.abort();
        }

        const controller = new AbortController();
        state.detailsController = controller;

        setStatus('Ładowanie danych trasy…');

        try {
            const data = await fetchJson(`${API_DETAILS}?trip=${encodeURIComponent(trip)}`, controller.signal);

            state.currentTrip = trip;
            clearCharts();
            updateKpi(data.kpi || {});
            renderTimeline(data.timeline || {});
            renderEco(data.ecodriving || {});
            renderGearsLoad(data.gears_load || {});
            renderWarmup(data.warmup || {}, data.kpi || {});

            const url = new URL(window.location.href);
            url.searchParams.set('trip', String(trip));
            window.history.replaceState(null, '', url);

            setStatus(`Trasa #${trip} — ${Number(data.record_count) || 0} rekordów. Start: ${formatStartTime(data.start_time)}`);
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            clearCharts();
            resetKpi();
            setStatus(`Błąd: ${error.message}`, true);
        } finally {
            if (state.detailsController === controller) {
                state.detailsController = null;
            }
        }
    }

    async function loadTrips(preferredTrip) {
        setStatus('Ładowanie listy tras…');

        const data = await fetchJson(API_TRIPS);
        state.trips = Array.isArray(data.trips) ? data.trips : [];
        syncMasterFilter();

        const trips = visibleTrips();

        if (trips.length === 0) {
            populateSelect([], null);
            clearCharts();
            resetKpi();
            setStatus(state.trips.length === 0
                ? 'Brak tras do wyświetlenia.'
                : 'Brak tras spełniających wybrane filtry.');
            return;
        }

        const wanted = trips.some((trip) => trip.trip === preferredTrip)
            ? preferredTrip
            : trips[0].trip;

        populateSelect(trips, wanted);
        await loadDetails(wanted);
    }

    async function refresh() {
        el('refreshBtn').disabled = true;
        try {
            await loadTrips(state.currentTrip);
        } catch (error) {
            clearCharts();
            resetKpi();
            setStatus(`Błąd: ${error.message}`, true);
        } finally {
            el('refreshBtn').disabled = false;
        }
    }

    function init() {
        if (typeof Chart === 'undefined') {
            setStatus('Nie udało się załadować biblioteki Chart.js.', true);
            return;
        }

        Chart.defaults.color = COLORS.text;
        Chart.defaults.borderColor = COLORS.grid;
        Chart.defaults.font.family = "'Segoe UI', system-ui, -apple-system, sans-serif";

        const requestedTrip = Number(new URLSearchParams(window.location.search).get('trip'));
        if (Number.isInteger(requestedTrip) && requestedTrip > 0) {
            state.currentTrip = requestedTrip;
        }

        el('tripSelect').addEventListener('change', () => {
            const trip = Number(el('tripSelect').value);
            if (Number.isFinite(trip)) {
                loadDetails(trip);
            }
        });

        el('filterAll').addEventListener('change', () => {
            const checked = el('filterAll').checked;
            ['hideShort', 'hideNoEngine', 'hideLowDistance'].forEach((id) => {
                el(id).checked = checked;
            });
            syncMasterFilter();
            applyFilters();
        });

        ['hideShort', 'hideNoEngine', 'hideLowDistance'].forEach((id) => {
            el(id).addEventListener('change', () => {
                syncMasterFilter();
                applyFilters();
            });
        });

        el('refreshBtn').addEventListener('click', refresh);

        syncMasterFilter();
        refresh();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
