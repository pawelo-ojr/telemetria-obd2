<?php
/**
 * partials/footer.php – stopka, skrypty Bootstrapa i zamknięcie dokumentu.
 */
?>
    </div>
</main>

<footer class="page-footer mt-auto">
    <div class="container d-flex flex-wrap justify-content-between gap-2">
        <span>&copy; <?= date('Y') ?> Auth App</span>
        <span>PHP + Bootstrap 5</span>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (!empty($useDataTables)): ?>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.8/js/dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.8/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/3.0.3/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/3.0.3/js/responsive.bootstrap5.min.js"></script>
    <script>
        $(function () {
            const table = document.getElementById('loginHistoryTable');
            if (!table) {
                return;
            }

            $('#loginHistoryTable').DataTable({
                order: [[0, 'desc']],
                pageLength: 10,
                lengthMenu: [5, 10, 25, 50],
                responsive: true,
                language: {
                    search: 'Szukaj:',
                    lengthMenu: 'Pokaż _MENU_ wpisów',
                    info: 'Pozycje _START_–_END_ z _TOTAL_',
                    infoEmpty: 'Brak wpisów',
                    infoFiltered: '(filtrowano z _MAX_ wszystkich)',
                    zeroRecords: 'Nie znaleziono pasujących wpisów',
                    emptyTable: 'Brak zapisanych logowań',
                    paginate: {
                        first: 'Pierwsza',
                        previous: 'Poprzednia',
                        next: 'Następna',
                        last: 'Ostatnia'
                    }
                }
            });
        });
    </script>
<?php endif; ?>
<?php if (!empty($useCharts)): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
    <script src="js/telemetry-charts.js"></script>
<?php endif; ?>
<?php if (!empty($useOverviewCharts)): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
    <script src="js/telemetry-overview.js"></script>
<?php endif; ?>
</body>
</html>
