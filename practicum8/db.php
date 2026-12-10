<?php
// Підключення до бази даних
$dbDsn = 'mysql:host=localhost;dbname=practicum8;charset=utf8mb4';
$dbUsername = 'root';
$dbPassword = '';

$pdo = new PDO($dbDsn, $dbUsername, $dbPassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false
]);