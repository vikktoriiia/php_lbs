<?php
// Початок вимірювання продуктивності
$start = microtime(true);
$memoryStart = memory_get_peak_usage(true);
$sqlQueryCount = 0;
$cacheStatus = 'NONE';
// Налаштування JSON API
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// Перетворення попереджень на винятки
set_error_handler(static function (
    int $severity,
    string $message
): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity);
});
// Підрахунок викликів query()
function countedQuery(PDO $pdo, string $sql): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    return $pdo->query($sql);
}
// Підрахунок викликів execute()
function countedExecute(
    PDOStatement $stmt,
    array $params = []
): void {
    global $sqlQueryCount;

    $sqlQueryCount++;
    $stmt->execute($params);
}

// Формування JSON-відповіді
function jsonResponse(array $data, int $status = 200): void
{
    global $start, $memoryStart, $sqlQueryCount, $cacheStatus;

    http_response_code($status);

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    $elapsed = (microtime(true) - $start) * 1000;

    $peakMemory = memory_get_peak_usage(true) / 1024 / 1024;

    $memoryDelta = (
            memory_get_peak_usage(true) - $memoryStart
        ) / 1024 / 1024;

    error_log(sprintf(
        'Час: %.2f мс, пам’ять: %.2f МБ, приріст: %.2f МБ, SQL-запитів: %d, кеш: %s',
        $elapsed,
        $peakMemory,
        $memoryDelta,
        $sqlQueryCount,
        $cacheStatus
    ));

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
    header('X-Cache: ' . $cacheStatus);

    echo $json;
    exit;
}

// Кешування всіх списків; cache=off використовується для контрольних вимірювань.
function cachedList(string $key, callable $loader, bool $bypass): void {
    global $cacheStatus;
    require_once __DIR__ . '/cache.php';
    if ($bypass) {
        $cacheStatus = 'NONE';
        $tasks = $loader();
    } else {
        lockTaskCache();
        try {
            $tasks = readTaskCache($key);
            if ($tasks !== null) { $cacheStatus = 'HIT'; }
            else {
                $cacheStatus = 'MISS';
                $tasks = $loader();
                writeTaskCache($key, $tasks);
            }
        } finally { unlockTaskCache(); }
    }
    jsonResponse(['success' => true, 'data' => $tasks]);
}
function listTasks(array $options, bool $bypass): void {
    cachedList('list:v2:' . json_encode($options, JSON_THROW_ON_ERROR), static function () use ($options) {
        require __DIR__ . '/db.php';
        [$sql, $params] = listQuery($options);
        $stmt = $pdo->prepare($sql);
        countedExecute($stmt, $params);
        $tasks = $stmt->fetchAll();
        foreach ($tasks as &$task) { $task['same_priority_count'] = (int)$task['same_priority_count']; }
        unset($task);
        return $tasks;
    }, $bypass);
}
function pendingTasks(bool $bypass): void {
    cachedList('pending', static function () {
        require __DIR__ . '/db.php';
        return countedQuery($pdo, 'SELECT id, title, due_date, priority, done FROM tasks WHERE done = 0 ORDER BY due_date ASC, id ASC')->fetchAll();
    }, $bypass);
}

// Отримання одного завдання за ID
function getTask(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare(
        'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE id = :id'
    );

    countedExecute($stmt, ['id' => $id]);

    $task = $stmt->fetch();

    if ($task === false) {
        jsonResponse([
            'success' => false,
            'error' => 'Завдання не знайдено'
        ], 404);
    }

    jsonResponse([
        'success' => true,
        'data' => $task
    ], 200);
}

// Отримання даних POST-запиту
function getRequestData(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    $contentType = strtolower(
        trim(explode(';', $contentType, 2)[0])
    );

    if ($contentType === 'application/json') {

        $rawData = file_get_contents('php://input');
        $data = json_decode($rawData);

        if (json_last_error() !== JSON_ERROR_NONE ||
            !is_object($data)) {

            jsonResponse([
                'success' => false,
                'error' => 'Некоректне JSON-тіло запиту'
            ], 400);
        }

        return (array)$data;
    }

    return $_POST;
}

// Створення нового завдання
function createTask(): void
{
    $data = getRequestData();

    $title = $data['title'] ?? null;
    $dueDate = $data['due_date'] ?? null;
    $priority = $data['priority'] ?? null;

    // Перевірка типу назви
    if (!is_string($title)) {
        jsonResponse([
            'success' => false,
            'error' => 'Поле title є обов’язковим і має бути рядком'
        ], 400);
    }

    $title = trim($title);

    if ($title === '' || mb_strlen($title) > 255) {
        jsonResponse([
            'success' => false,
            'error' => 'Назва має містити від 1 до 255 символів'
        ], 400);
    }

    // Перевірка пріоритету
    if (!is_string($priority) ||
        !in_array($priority, [
            'Низький',
            'Середній',
            'Високий'
        ], true)) {

        jsonResponse([
            'success' => false,
            'error' => 'Некоректне або відсутнє поле priority'
        ], 400);
    }

    // Перевірка дати виконання
    if ($dueDate !== null) {

        if (!is_string($dueDate)) {
            jsonResponse([
                'success' => false,
                'error' => 'Некоректний тип поля due_date'
            ], 400);
        }

        if ($dueDate === '') {

            $dueDate = null;

        } else {

            if (!preg_match(
                '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',
                $dueDate
            )) {
                jsonResponse([
                    'success' => false,
                    'error' => 'Дата має бути у форматі YYYY-MM-DD'
                ], 400);
            }

            [$year, $month, $day] = explode('-', $dueDate);

            if ((int)$year < 1000 ||
                !checkdate(
                    (int)$month,
                    (int)$day,
                    (int)$year
                )) {

                jsonResponse([
                    'success' => false,
                    'error' => 'Некоректна дата виконання'
                ], 400);
            }
        }
    }

    require __DIR__ . '/db.php';
    require_once __DIR__ . '/cache.php';

    /** @var PDO $pdo */

    // Блокування кешу перед зміною даних
    lockTaskCache();

    $stmt = $pdo->prepare(
        'INSERT INTO tasks (title, due_date, priority, done)
         VALUES (:title, :due_date, :priority, 0)'
    );

    countedExecute($stmt, [
        'title' => $title,
        'due_date' => $dueDate,
        'priority' => $priority
    ]);

    $id = (int)$pdo->lastInsertId();

    // Інвалідація кешу після створення завдання
    invalidateTaskCache();
    unlockTaskCache();

    jsonResponse([
        'success' => true,
        'data' => [
            'id' => $id,
            'title' => $title,
            'due_date' => $dueDate,
            'priority' => $priority,
            'done' => 0
        ]
    ], 201);
}

// Позначення завдання виконаним
function completeTask(): void
{
    $data = getRequestData();
    $rawId = $data['id'] ?? null;

    if (!is_string($rawId) && !is_int($rawId)) {
        jsonResponse([
            'success' => false,
            'error' => 'Некоректний або відсутній параметр id'
        ], 400);
    }

    $id = filter_var(
        $rawId,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 2147483647
            ]
        ]
    );

    if ($id === false) {
        jsonResponse([
            'success' => false,
            'error' => 'Некоректний параметр id'
        ], 400);
    }

    require __DIR__ . '/db.php';
    require_once __DIR__ . '/cache.php';

    /** @var PDO $pdo */

    // Блокування кешу перед зміною даних
    lockTaskCache();

    // Перевірка наявності завдання
    $stmt = $pdo->prepare(
        'SELECT id FROM tasks WHERE id = :id'
    );

    countedExecute($stmt, ['id' => $id]);

    if ($stmt->fetch() === false) {
        jsonResponse([
            'success' => false,
            'error' => 'Завдання не знайдено'
        ], 404);
    }

    // Оновлення статусу завдання
    $stmt = $pdo->prepare(
        'UPDATE tasks
         SET done = 1
         WHERE id = :id'
    );

    countedExecute($stmt, ['id' => $id]);

    // Інвалідація кешу після завершення завдання
    invalidateTaskCache();
    unlockTaskCache();

    getTask($pdo, $id);
}

try {

    $method = $_SERVER['REQUEST_METHOD'];
    $resource = $_GET['resource'] ?? null;
    $id = $_GET['id'] ?? null;
    $action = $_GET['action'] ?? null;
    $q = $_GET['q'] ?? null;
    $cacheMode = $_GET['cache'] ?? '';
    if (!in_array($cacheMode, ['', 'off'], true)) {
        jsonResponse(['success' => false, 'error' => 'Некоректний cache'], 400);
    }
    $bypass = $cacheMode === 'off';
    require_once __DIR__ . '/list_query.php';

    // Перевірка типів параметрів
    foreach ([
                 'resource' => $resource,
                 'id' => $id,
                 'action' => $action,
                 'q' => $q
             ] as $name => $value) {

        if ($value !== null && !is_string($value)) {
            jsonResponse([
                'success' => false,
                'error' => 'Некоректний параметр ' . $name
            ], 400);
        }
    }

    // Перевірка ресурсу
    if ($resource !== 'tasks') {
        jsonResponse([
            'success' => false,
            'error' => 'Невідомий ресурс'
        ], 404);
    }

    // Перевірка HTTP-методу
    if (!in_array($method, ['GET', 'POST'], true)) {

        header('Allow: GET, POST');

        jsonResponse([
            'success' => false,
            'error' => 'Метод не підтримується'
        ], 405);
    }

    // Перевірка ID
    if ($id !== null) {

        $id = filter_var(
            $id,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 2147483647
                ]
            ]
        );

        if ($id === false) {
            jsonResponse([
                'success' => false,
                'error' => 'Некоректний параметр id'
            ], 400);
        }
    }

    // Додаткові фільтри застосовуються лише до основного списку.
    if ($method === 'GET' && ($id !== null || $action !== null)) {
        foreach (['q', 'priority', 'due_from', 'due_to', 'limit'] as $name) {
            if (array_key_exists($name, $_GET)) {
                jsonResponse(['success' => false, 'error' => 'Фільтр ' . $name . ' доступний лише для основного списку'], 400);
            }
        }
    }

    // Маршрутизація запитів
    if ($method === 'GET' &&
        $action === 'pending' &&
        $id === null &&
        $q === null) {

        // Кешований список невиконаних завдань
        pendingTasks($bypass);

    } elseif ($method === 'GET' &&
        $id === null &&
        $action === null) {

        listTasks(listOptions($_GET), $bypass);

    } elseif ($method === 'GET' &&
        $id !== null &&
        $action === null) {

        require __DIR__ . '/db.php';

        /** @var PDO $pdo */

        getTask($pdo, $id);

    } elseif ($method === 'POST' &&
        $action === null &&
        $id === null) {

        createTask();

    } elseif ($method === 'POST' &&
        $action === 'complete' &&
        $id === null) {

        completeTask();

    } else {

        jsonResponse([
            'success' => false,
            'error' => 'Невідомий маршрут або дія'
        ], 404);
    }

} catch (InvalidArgumentException $e) {
    jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {

    // Запис помилки в журнал сервера
    error_log((string)$e);

    // Коректна JSON-відповідь у разі помилки
    jsonResponse([
        'success' => false,
        'error' => 'Внутрішня помилка сервера'
    ], 500);
}