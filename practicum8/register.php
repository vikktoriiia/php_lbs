<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/auth.php';

if (currentUserId() !== null) {
    header('Location: index.php');
    exit;
}

$error = '';
$username = '';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        requireCsrfToken();

        $rawUsername = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        $confirmation = $_POST['confirmation'] ?? '';

        if (!is_string($rawUsername) ||
            !is_string($password) ||
            !is_string($confirmation)) {

            http_response_code(400);
            $error = 'Некоректні дані';

        } else {
            $username = trim($rawUsername);

            if (!preg_match(
                '/^[a-zA-Z0-9_]{3,50}$/D',
                $username
            )) {

                $error = 'Ім’я користувача має містити від 3 до 50 латинських літер, цифр або символів підкреслення';

            } elseif (strcasecmp(
                    $username,
                    '__legacy__'
                ) === 0) {

                $error = 'Це ім’я користувача недоступне';

            } elseif (
                strlen($password) < 8 ||
                strlen($password) > 72 ||
                str_contains($password, "\0")
            ) {

                $error = 'Пароль має містити від 8 до 72 байтів і не містити нульових символів';

            } elseif ($password !== $confirmation) {

                $error = 'Паролі не збігаються';

            } else {

                require __DIR__ . '/db.php';

                // Безпечне хешування пароля
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                try {
                    $stmt = $pdo->prepare(
                        'INSERT INTO users
                         (username, password_hash)
                         VALUES (:username, :password_hash)'
                    );

                    $stmt->execute([
                        'username' => $username,
                        'password_hash' => $passwordHash
                    ]);

                    header(
                        'Location: login.php?registered=1'
                    );
                    exit;

                } catch (PDOException $e) {

                    if ($e->getCode() === '23000') {
                        $error = 'Це ім’я користувача вже зайнято';
                    } else {
                        throw $e;
                    }
                }
            }
        }
    }

} catch (Throwable $e) {

    error_log((string)$e);

    http_response_code(500);
    $error = 'Внутрішня помилка сервера';
}

?>

<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Реєстрація — Трекер завдань</title>

    <style>
        body {
            font: 16px/1.5 Arial, sans-serif;
            max-width: 440px;
            margin: 50px auto;
            padding: 0 16px;
        }

        label {
            display: block;
            margin-top: 12px;
        }

        input {
            box-sizing: border-box;
            width: 100%;
            padding: 8px;
            margin-top: 4px;
        }

        button {
            padding: 8px 16px;
            margin-top: 16px;
            cursor: pointer;
        }

        .error {
            color: darkred;
        }
    </style>
</head>

<body>

<h1>Реєстрація</h1>

<?php if ($error !== ''): ?>

    <p class="error">
        <?= htmlspecialchars(
            $error,
            ENT_QUOTES,
            'UTF-8'
        ) ?>
    </p>

<?php endif; ?>

<form method="POST">

    <input type="hidden"
           name="csrf_token"
           value="<?= htmlspecialchars(
               csrfToken(),
               ENT_QUOTES,
               'UTF-8'
           ) ?>">

    <label>
        Ім’я користувача:

        <input type="text"
               name="username"
               minlength="3"
               maxlength="50"
               pattern="[a-zA-Z0-9_]+"
               autocomplete="username"
               value="<?= htmlspecialchars(
                   $username,
                   ENT_QUOTES,
                   'UTF-8'
               ) ?>"
               required>
    </label>

    <label>
        Пароль:

        <input type="password"
               name="password"
               minlength="8"
               maxlength="72"
               autocomplete="new-password"
               required>
    </label>

    <label>
        Підтвердження пароля:

        <input type="password"
               name="confirmation"
               minlength="8"
               maxlength="72"
               autocomplete="new-password"
               required>
    </label>

    <button type="submit">
        Зареєструватися
    </button>

</form>

<p>
    Уже маєте обліковий запис?
    <a href="login.php">Увійти</a>
</p>

</body>
</html>

