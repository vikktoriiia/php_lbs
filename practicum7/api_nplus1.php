<?php
// Практична робота №7
// Контрольний експеримент із проблемою N+1
$start = microtime(true);
$memoryStart = memory_get_peak_usage(true);
$sqlQueryCount = 0;

header('Content-Type: application/json; charset=utf-8');

ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Формування JSON-відповіді
function jsonResponse(array $data, int $status = 200): void
{
    global $start, $memoryStart, $sqlQueryCount;

    http_response_code($status);

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    $elapsed = (microtime(true) - $start) * 1000;

    $peakMemory =
        memory_get_peak_usage(true) / 1024 / 1024;

    $memoryDelta = (
            memory_get_peak_usage(true) - $memoryStart
        ) / 1024 / 1024;

    header(
        'X-Execution-Time-Ms: ' .
        number_format($elapsed, 2, '.', '')
    );

    header(
        'X-Peak-Memory-MB: ' .
        number_format($peakMemory, 2, '.', '')
    );

    header(
        'X-Memory-Delta-MB: ' .
        number_format($memoryDelta, 2, '.', '')
    );

    header('X-SQL-Queries: ' . $sqlQueryCount);
    header('X-Cache: NONE');

    error_log(sprintf(
        'Час: %.2f мс, пам’ять: %.2f МБ, приріст: %.2f МБ, SQL-запитів: %d, кеш: NONE',
        $elapsed,
        $peakMemory,
        $memoryDelta,
        $sqlQueryCount
    ));

    echo $json;
    exit;
}

try {

    // Перевірка HTTP-методу
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {

        header('Allow: GET');

        jsonResponse([
            'success' => false,
            'error' => 'Метод не підтримується'
        ], 405);
    }

    // Перевірка ресурсу
    if (($_GET['resource'] ?? null) !== 'tasks') {

        jsonResponse([
            'success' => false,
            'error' => 'Невідомий ресурс'
        ], 404);
    }

    // Перевірка параметра пошуку
    $q = $_GET['q'] ?? null;

    if ($q !== null && !is_string($q)) {

        jsonResponse([
            'success' => false,
            'error' => 'Некоректний параметр q'
        ], 400);
    }

    require_once __DIR__ . '/db.php';

    // Перший SQL-запит:
    // отримання списку завдань
    $sql = '
        SELECT id, title, due_date, priority, done
        FROM tasks
    ';

    if ($q === null || trim($q) === '') {

        $sql .= ' ORDER BY id DESC';

        $sqlQueryCount++;

        $stmt = $pdo->query($sql);

    } else {

        $sql .= '
            WHERE priority LIKE :q
            ORDER BY id DESC
        ';

        $stmt = $pdo->prepare($sql);

        $sqlQueryCount++;

        $stmt->execute([
            'q' => '%' . trim($q) . '%'
        ]);
    }

    $tasks = $stmt->fetchAll();

    // Реалізація проблеми N+1:
    // додатковий запит для кожного завдання
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM tasks
         WHERE priority = :priority'
    );

    foreach ($tasks as &$task) {

        $sqlQueryCount++;

        $countStmt->execute([
            'priority' => $task['priority']
        ]);

        $task['same_priority_count'] =
            (int)$countStmt->fetchColumn();
    }

    unset($task);

    jsonResponse([
        'success' => true,
        'data' => $tasks
    ], 200);

} catch (Throwable $e) {

    error_log((string)$e);

    jsonResponse([
        'success' => false,
        'error' => 'Внутрішня помилка сервера'
    ], 500);
}