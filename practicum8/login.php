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

        if (!is_string($rawUsername) ||
            !is_string($password)) {

            http_response_code(400);
            $error = 'Некоректні дані';

        } else {

            $username = trim($rawUsername);

            if ($username === '' ||
                strlen($username) > 50 ||
                $password === '' ||
                strlen($password) > 72 ||
                str_contains($password, "\0") ||
                strcasecmp(
                    $username,
                    '__legacy__'
                ) === 0) {

                $error = 'Неправильне ім’я користувача або пароль';

            } else {

                require __DIR__ . '/db.php';

                $stmt = $pdo->prepare(
                    'SELECT id, username, password_hash
                     FROM users
                     WHERE username = :username'
                );

                $stmt->execute([
                    'username' => $username
                ]);

                $user = $stmt->fetch();

                if ($user &&
                    password_verify(
                        $password,
                        $user['password_hash']
                    )) {

                    loginUser(
                        (int)$user['id'],
                        $user['username']
                    );

                    header('Location: index.php');
                    exit;

                } else {

                    $error = 'Неправильне ім’я користувача або пароль';
                }
            }
        }

        if ($error !== '') {
            http_response_code(401);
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

    <title>Вхід — Трекер завдань</title>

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

        .success {
            color: green;
        }
    </style>
</head>

<body>

<h1>Вхід до трекера завдань</h1>

<?php if (($_GET['registered'] ?? '') === '1'): ?>

    <p class="success">
        Реєстрація успішна. Увійдіть до облікового запису.
    </p>

<?php endif; ?>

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
               maxlength="50"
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
               maxlength="72"
               autocomplete="current-password"
               required>
    </label>

    <button type="submit">
        Увійти
    </button>

</form>

<p>
    Ще не маєте облікового запису?
    <a href="register.php">Зареєструватися</a>
</p>

</body>
</html>
