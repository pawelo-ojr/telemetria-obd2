<?php
/**
 * index.php – panel użytkownika (strona chroniona).
 */

require __DIR__ . '/db.php';

// Link z powiadomienia Android: /?trip={id} → panel pojedynczej trasy.
if (isset($_GET['trip'])) {
    $tripId = filter_var($_GET['trip'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($tripId !== false) {
        redirect('telemetry.php?trip=' . $tripId);
    }
}

if (!is_logged_in()) {
    add_flash('warning', 'Musisz się zalogować, aby zobaczyć tę stronę.');
    redirect('login.php');
}

$stmt = $conn->prepare('SELECT id, username, email, created_at FROM users WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $_SESSION['user_id']);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Konto zostało usunięte, a sesja pozostała.
if (!$user) {
    session_destroy();
    redirect('login.php');
}

// Historia logowań użytkownika (wszystkie wpisy – tabela obsługuje stronicowanie).
$loginHistory = [];
try {
    $stmt = $conn->prepare(
        'SELECT username, ip_address, browser, platform, country, region, city,
                latitude, longitude, status, created_at
         FROM login_history
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC'
    );
    $stmt->bind_param('i', $user['id']);
    $stmt->execute();
    $loginHistory = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('Nie udało się odczytać historii logowania: ' . $e->getMessage());
}

$pageTitle     = 'Panel';
$activePage    = 'index';
$useDataTables = true;
require __DIR__ . '/partials/header.php';
?>
<?php foreach (flash_messages() as $flash): ?>
    <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['text']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
    </div>
<?php endforeach; ?>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-body p-4 p-md-5">
                <h1 class="h3 fw-bold mb-1">Witaj, <?= h($user['username']) ?>!</h1>
                <p class="text-secondary mb-4">Jesteś zalogowany do swojego konta.</p>

                <div class="alert alert-success d-flex align-items-center gap-2 mb-4" role="alert">
                    <span class="fs-5">✓</span>
                    <span>Sesja aktywna — dostęp przyznany.</span>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <a href="telemetry.php" class="btn btn-outline-primary">Wykresy telemetrii</a>
                    <a href="logout.php" class="btn btn-outline-danger">Wyloguj się</a>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header py-2 px-3">
                <h2 class="h6 mb-0">Twoje konto</h2>
            </div>
            <div class="card-body p-3">
                <dl class="mb-0 row g-2">
                    <dt class="col-5 text-secondary fw-normal">Login</dt>
                    <dd class="col-7 mb-0 text-break"><?= h($user['username']) ?></dd>

                    <dt class="col-5 text-secondary fw-normal">E-mail</dt>
                    <dd class="col-7 mb-0 text-break">
                        <?= $user['email'] !== null && $user['email'] !== '' ? h($user['email']) : '—' ?>
                    </dd>

                    <dt class="col-5 text-secondary fw-normal">Utworzono</dt>
                    <dd class="col-7 mb-0"><?= h(date('d.m.Y H:i', strtotime($user['created_at']))) ?></dd>
                </dl>
            </div>
        </div>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 px-3">
        <h2 class="h6 mb-0">Historia logowań</h2>
        <span class="small fw-normal text-secondary">Wszystkie wpisy</span>
    </div>
    <div class="card-body p-3">
        <?php if (!$loginHistory): ?>
            <p class="text-secondary mb-0">Brak zapisanych logowań.</p>
        <?php else: ?>
            <table id="loginHistoryTable" class="table table-sm table-striped table-hover align-middle mb-0 w-100">
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Użytkownik</th>
                        <th scope="col">Adres IP</th>
                        <th scope="col">Przeglądarka</th>
                        <th scope="col">Lokalizacja</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($loginHistory as $entry): ?>
                    <tr>
                        <td class="text-nowrap" data-order="<?= (int) strtotime($entry['created_at']) ?>">
                            <?= h(date('d.m.Y H:i:s', strtotime($entry['created_at']))) ?>
                        </td>
                        <td class="text-break"><?= h($entry['username']) ?></td>
                        <td class="text-nowrap"><code><?= h($entry['ip_address']) ?></code></td>
                        <td>
                            <?= h($entry['browser'] !== '' ? $entry['browser'] : 'Nieznana') ?>
                            <?php if ($entry['platform'] !== ''): ?>
                                <div class="small text-secondary"><?= h($entry['platform']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= h(format_geolocation($entry)) ?>
                            <?php if ($entry['latitude'] !== null && $entry['longitude'] !== null): ?>
                                <div class="small text-secondary">
                                    <?= h(number_format((float) $entry['latitude'], 4)) ?>,
                                    <?= h(number_format((float) $entry['longitude'], 4)) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($entry['status'] === 'success'): ?>
                                <span class="badge text-bg-success">Udane</span>
                            <?php else: ?>
                                <span class="badge text-bg-danger">Nieudane</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
