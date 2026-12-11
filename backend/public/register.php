<?php
/**
 * register.php – rejestracja użytkownika.
 */

require __DIR__ . '/db.php';

// Zalogowany użytkownik nie potrzebuje tej strony.
if (is_logged_in()) {
    redirect('index.php');
}

$errors = [];
$username = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $email    = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $password2 = (string) ($_POST['password2'] ?? '');

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if (!preg_match('/^[\p{L}\p{N}_.-]{2,20}$/u', $username)) {
        $errors[] = 'Nazwa użytkownika musi mieć 2–20 znaków (litery, cyfry, _ . -).';
    }

    // E-mail jest opcjonalny – walidujemy tylko wtedy, gdy został podany.
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Podaj poprawny adres e-mail.';
    }

    if (mb_strlen($password) < 8) {
        $errors[] = 'Hasło musi mieć co najmniej 8 znaków.';
    }

    if ($password !== $password2) {
        $errors[] = 'Hasła nie są identyczne.';
    }

    if (!$errors) {
        // Sprawdzenie duplikatów: nazwa użytkownika zawsze, e-mail tylko gdy podany.
        $stmt = $conn->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($exists) {
            $errors[] = 'Ta nazwa użytkownika jest już zajęta.';
        }
    }

    if (!$errors && $email !== '') {
        $stmt = $conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($exists) {
            $errors[] = 'Konto z tym adresem e-mail już istnieje.';
        }
    }

    if (!$errors) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $emailDb = $email !== '' ? $email : null;

        try {
            $stmt = $conn->prepare('INSERT INTO users (username, email, password) VALUES (?, ?, ?)');
            $stmt->bind_param('sss', $username, $emailDb, $hash);
            $stmt->execute();
            $stmt->close();

            // Automatyczne logowanie po rejestracji.
            session_regenerate_id(true);
            $_SESSION['user_id']  = $conn->insert_id;
            $_SESSION['username'] = $username;

            record_login($conn, (int) $conn->insert_id, $username, 'success');

            add_flash('success', 'Konto zostało utworzone. Witaj, ' . $username . '!');
            redirect('index.php');
        } catch (mysqli_sql_exception $e) {
            $errors[] = 'Nie udało się utworzyć konta. Spróbuj ponownie później.';
        }
    }
}

$pageTitle  = 'Rejestracja';
$activePage = 'register';
require __DIR__ . '/partials/header.php';
?>
<div class="row justify-content-center">
    <div class="col-12 col-sm-10 col-md-7 col-lg-5">
        <div class="text-center mb-4">
            <h1 class="h3 fw-bold mb-1">Utwórz konto</h1>
            <p class="text-secondary mb-0">Dołącz do nas w kilka sekund</p>
        </div>

        <div class="card">
            <div class="card-body p-4 p-md-5">

                <?php foreach (flash_messages() as $flash): ?>
                    <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
                        <?= h($flash['text']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
                    </div>
                <?php endforeach; ?>

                <?php if ($errors): ?>
                    <div class="alert alert-danger" role="alert">
                        <ul class="mb-0 ps-3">
                            <?php foreach ($errors as $error): ?>
                                <li><?= h($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" action="register.php" novalidate>
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label for="username" class="form-label">Nazwa użytkownika</label>
                        <input type="text" class="form-control form-control-lg" id="username"
                               name="username" value="<?= h($username) ?>"
                               autocomplete="username" required minlength="2" maxlength="20">
                        <div class="form-text">2–20 znaków: litery, cyfry, _ . -</div>
                    </div>

                    <div class="mb-3">
                        <label for="email" class="form-label">Adres e-mail (opcjonalnie)</label>
                        <input type="email" class="form-control form-control-lg" id="email"
                               name="email" value="<?= h($email) ?>"
                               autocomplete="email">
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Hasło</label>
                        <input type="password" class="form-control form-control-lg" id="password"
                               name="password" autocomplete="new-password" required minlength="8">
                        <div class="form-text">Minimum 8 znaków.</div>
                    </div>

                    <div class="mb-4">
                        <label for="password2" class="form-label">Powtórz hasło</label>
                        <input type="password" class="form-control form-control-lg" id="password2"
                               name="password2" autocomplete="new-password" required minlength="8">
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100">
                        Zarejestruj się
                    </button>
                </form>

                <hr class="my-4">

                <p class="text-center mb-0">
                    Masz już konto?
                    <a href="login.php" class="fw-semibold text-decoration-none">Zaloguj się</a>
                </p>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
