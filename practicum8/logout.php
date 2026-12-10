<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require_once __DIR__ . '/auth.php';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        exit('Метод не підтримується');
    }
    requireAuth();
    requireCsrfToken();
    logoutUser();
    header('Location: login.php');
    exit;
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    exit('Внутрішня помилка сервера');
}
