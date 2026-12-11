<?php
/**
 * login.php – logowanie użytkownika.
 */

require __DIR__ . '/db.php';

$next = safe_next_path($_GET['next'] ?? $_POST['next'] ?? null);

if (is_logged_in()) {
    redirect($next ?? 'index.php');
}

$errors = [];
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Nieprawidłowy token bezpieczeństwa. Odśwież stronę i spróbuj ponownie.';
    }

    if ($username === '' || $password === '') {
        $errors[] = 'Podaj nazwę użytkownika i hasło.';
    }

    if (!$errors) {
        $stmt = $conn->prepare(
            'SELECT id, username, password FROM users WHERE username = ? OR email = ? LIMIT 1'
        );
        $stmt->bind_param('ss', $username, $username);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user && password_verify($password, $user['password'])) {
            // Opcjonalnie: aktualizacja hasha, jeśli zmienił się domyślny algorytm.
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
                $upd->bind_param('si', $newHash, $user['id']);
                $upd->execute();
                $upd->close();
            }

            session_regenerate_id(true);
            $_SESSION['user_id']  = (int) $user['id'];
            $_SESSION['username'] = $user['username'];

            record_login($conn, (int) $user['id'], $user['username'], 'success');

            add_flash('success', 'Zalogowano pomyślnie. Witaj, ' . $user['username'] . '!');
            redirect($next ?? 'index.php');
        }

        // Nieudana próba – jeśli login istnieje, przypisujemy wpis do konta,
        // aby użytkownik widział ją w swojej historii.
        record_login($conn, $user ? (int) $user['id'] : null, $username, 'failed');

        // Ten sam komunikat dla złego loginu i hasła (brak wycieku informacji).
        $errors[] = 'Nieprawidłowa nazwa użytkownika lub hasło.';
    }
}

$pageTitle  = 'Logowanie';
$activePage = 'login';
require __DIR__ . '/partials/header.php';
?>
<div class="row justify-content-center">
    <div class="col-12 col-sm-10 col-md-7 col-lg-5">
        <div class="text-center mb-4">
            <h1 class="h3 fw-bold mb-1">Witaj ponownie</h1>
            <p class="text-secondary mb-0">Zaloguj się, aby kontynuować</p>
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
                        <?php foreach ($errors as $error): ?>
                            <div><?= h($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="post" action="login.php" novalidate>
                    <?= csrf_field() ?>
                    <?php if ($next !== null): ?>
                        <input type="hidden" name="next" value="<?= h($next) ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="username" class="form-label">Nazwa użytkownika lub e-mail</label>
                        <input type="text" class="form-control form-control-lg" id="username"
                               name="username" value="<?= h($username) ?>"
                               autocomplete="username" required autofocus>
                    </div>

                    <div class="mb-4">
                        <label for="password" class="form-label">Hasło</label>
                        <div class="input-group input-group-lg">
                            <input type="password" class="form-control" id="password"
                                   name="password" autocomplete="current-password" required>
                            <button class="btn btn-outline-primary" type="button" id="togglePassword"
                                    aria-label="Pokaż hasło">Pokaż</button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100">
                        Zaloguj się
                    </button>
                </form>

                <hr class="my-4">

                <p class="text-center mb-0">
                    Nie masz konta?
                    <a href="register.php" class="fw-semibold text-decoration-none">Zarejestruj się</a>
                </p>
            </div>
        </div>
    </div>
</div>

<script>
    // Pokaż / ukryj hasło
    document.getElementById('togglePassword')?.addEventListener('click', function () {
        const input = document.getElementById('password');
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.textContent = show ? 'Ukryj' : 'Pokaż';
        this.setAttribute('aria-label', show ? 'Ukryj hasło' : 'Pokaż hasło');
    });
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
