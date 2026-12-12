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

    if (isset($_GET['id']) || isset($_GET['action'])) {
        jsonResponse(['success' => false, 'error' => 'Контрольна версія підтримує лише список'], 404);
    }
    require_once __DIR__ . '/list_query.php';
    $options = listOptions($_GET);
    require_once __DIR__ . '/db.php';
    [$sql, $params] = listQuery($options, false);
    $stmt = $pdo->prepare($sql);
    $sqlQueryCount++;
    $stmt->execute($params);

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

} catch (InvalidArgumentException $e) {
    jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {

    error_log((string)$e);

    jsonResponse([
        'success' => false,
        'error' => 'Внутрішня помилка сервера'
    ], 500);
}