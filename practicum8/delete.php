<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Cache-Control: no-store');
try {
    require_once __DIR__ . '/auth.php';
    // Видалення дозволено лише через POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        exit('Метод не підтримується');
    }
    // Перевірка авторизації та CSRF-токена
    $userId = requireAuth();
    requireCsrfToken();
    // Перевірка ID завдання
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if (!$id || $id < 1 || $id > 2147483647) {
        http_response_code(400);
        exit('Некоректний ID завдання');
    }
    require_once __DIR__ . '/tasks.php';
    // Видалення з перевіркою власника
    if (!deleteTask($userId, $id)) {
        http_response_code(404);
        exit('Завдання не знайдено');
    }
    header('Location: index.php');
    exit;
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    exit('Внутрішня помилка сервера');
}