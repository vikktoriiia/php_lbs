<?php
// Запуск сесії
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true
    ]);
}
// Генерація CSRF-токена для поточної сесії
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] =
            bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
// Перевірка CSRF-токена
function verifyCsrfToken(mixed $token): bool
{
    $storedToken = $_SESSION['csrf_token'] ?? null;
    return is_string($token)
        && is_string($storedToken)
        && $storedToken !== ''
        && hash_equals($storedToken, $token);
}
// Перевірка токена для звичайних HTML-форм
function requireCsrfToken(): void
{
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Недійсний або відсутній CSRF-токен');
    }
}
