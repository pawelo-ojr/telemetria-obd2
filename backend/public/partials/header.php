<?php
/**
 * partials/header.php – wspólny nagłówek (navbar + otwarcie <main>).
 * Wymaga wcześniejszego dołączenia db.php.
 */
$pageTitle     = $pageTitle ?? 'Telemetria - projekt';
$activePage    = $activePage ?? '';
$useDataTables = $useDataTables ?? false;
$isLogged      = is_logged_in();
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Aplikacja logowania i rejestracji – PHP + Bootstrap 5">
    <title><?= h($pageTitle) ?> – Telemetria - projekt</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php if ($useDataTables): ?>
        <link rel="stylesheet" href="https://cdn.datatables.net/2.1.8/css/dataTables.bootstrap5.min.css">
        <link rel="stylesheet" href="https://cdn.datatables.net/responsive/3.0.3/css/responsive.bootstrap5.min.css">
    <?php endif; ?>
    <link href="css/style.css" rel="stylesheet">
</head>
<body class="d-flex flex-column min-vh-100">

<nav class="navbar navbar-expand-lg navbar-dark bg-primary app-navbar fixed-top">
    <div class="container">
        <a class="navbar-brand fw-bold" href="<?= $isLogged ? 'index.php' : 'login.php' ?>">Telemetria - projekt</a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                aria-controls="mainNav" aria-expanded="false" aria-label="Przełącz nawigację">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto">
                <li class="nav-item">
                    <a class="nav-link <?= $activePage === 'telemetry' ? 'active' : '' ?>"
                       <?= $activePage === 'telemetry' ? 'aria-current="page"' : '' ?>
                       href="telemetry.php">Telemetria</a>
                </li>
                <?php if ($isLogged): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= $activePage === 'index' ? 'active' : '' ?>"
                           <?= $activePage === 'index' ? 'aria-current="page"' : '' ?>
                           href="index.php">Panel</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php">Wyloguj</a>
                    </li>
                    <li class="nav-item d-none d-lg-flex align-items-center">
                        <span class="navbar-text text-white-50 ps-lg-3"><?= h($_SESSION['username'] ?? '') ?></span>
                    </li>
                <?php else: ?>
                    <li class="nav-item">
                        <a class="nav-link <?= $activePage === 'login' ? 'active' : '' ?>"
                           <?= $activePage === 'login' ? 'aria-current="page"' : '' ?>
                           href="login.php">Logowanie</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $activePage === 'register' ? 'active' : '' ?>"
                           <?= $activePage === 'register' ? 'aria-current="page"' : '' ?>
                           href="register.php">Rejestracja</a>
                    </li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>

<main class="flex-grow-1 app-main">
    <div class="container py-4">
