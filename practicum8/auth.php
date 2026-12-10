<?php
require_once __DIR__ . '/csrf.php';
// Отримання ID авторизованого користувача
function currentUserId(): ?int
{
    $id = $_SESSION['user_id'] ?? null;

    return is_int($id) && $id > 0
        ? $id
        : null;
}
// Отримання імені користувача
function currentUsername(): ?string
{
    $username = $_SESSION['username'] ?? null;

    return is_string($username)
        ? $username
        : null;
}

// Перевірка авторизації для HTML-сторінок
function requireAuth(): int
{
    $userId = currentUserId();

    if ($userId === null) {
        header('Location: login.php');
        exit;
    }

    return $userId;
}

// Авторизація користувача
function loginUser(int $id, string $username): void
{
    session_regenerate_id(true);

    $_SESSION = [];

    $_SESSION['user_id'] = $id;
    $_SESSION['username'] = $username;

    // Генерація нового CSRF-токена
    csrfToken();
}

// Завершення сесії
function logoutUser(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax'
        ]);
    }

    session_destroy();
}
