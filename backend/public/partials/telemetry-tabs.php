<?php
/**
 * partials/telemetry-tabs.php – przełącznik widoków telemetrii.
 *
 * Wymaga ustawienia $activeTelemetryTab na 'single' albo 'overview'.
 */
$activeTelemetryTab = $activeTelemetryTab ?? 'single';
?>
<nav class="telemetry-tabs mb-4" aria-label="Widoki telemetrii">
    <ul class="nav nav-pills">
        <li class="nav-item">
            <a class="nav-link <?= $activeTelemetryTab === 'single' ? 'active' : '' ?>"
               <?= $activeTelemetryTab === 'single' ? 'aria-current="page"' : '' ?>
               href="telemetry.php">Pojedyncza trasa</a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $activeTelemetryTab === 'overview' ? 'active' : '' ?>"
               <?= $activeTelemetryTab === 'overview' ? 'aria-current="page"' : '' ?>
               href="telemetry_overview.php">Przegląd zbiorczy</a>
        </li>
    </ul>
</nav>
