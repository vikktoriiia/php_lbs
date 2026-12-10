<?php
$start = microtime(true);
$memoryStart = memory_get_peak_usage(true);
$sqlQueryCount = 0;
$cacheStatus = 'NONE';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');
ini_set('log_errors', '1');

set_error_handler(static function(int $severity, string $message): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity);
});

function countedQuery(PDO $pdo, string $sql): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    return $pdo->query($sql);
}

function countedExecute(PDOStatement $stmt, array $params = []): void
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    $stmt->execute($params);
}

// Формування JSON-відповіді та заголовків профілювання
function jsonResponse(array $data, int $status = 200): void
{
    global $start, $memoryStart, $sqlQueryCount, $cacheStatus;

    http_response_code($status);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $elapsed = (microtime(true) - $start) * 1000;
    $peakMemory = memory_get_peak_usage(true) / 1024 / 1024;
    $memoryDelta = (memory_get_peak_usage(true) - $memoryStart) / 1024 / 1024;

    error_log(sprintf(
        'Час: %.2f мс, пам’ять: %.2f МБ, SQL-запитів: %d, кеш: %s',
        $elapsed, $peakMemory, $sqlQueryCount, $cacheStatus
    ));

    header('X-Execution-Time-Ms: ' . number_format($elapsed, 2, '.', ''));
    header('X-Peak-Memory-MB: ' . number_format($peakMemory, 2, '.', ''));
    header('X-Memory-Delta-MB: ' . number_format($memoryDelta, 2, '.', ''));
    header('X-SQL-Queries: ' . $sqlQueryCount);
    header('X-Cache: ' . $cacheStatus);

    echo $json;
    exit;
}

function apiError(string $message, int $status): void
{
    jsonResponse([
        'success' => false,
        'error' => $message
    ], $status);
}

// Перевірка авторизації
function requireApiAuth(): int
{
    $userId = currentUserId();
    if ($userId === null) {
        apiError('Необхідно увійти до облікового запису', 401);
    }
    return $userId;
}

// Перевірка CSRF-токена
function requireApiCsrfToken(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        apiError('Недійсний або відсутній CSRF-токен', 403);
    }
}

// Оптимізований список власних завдань без N+1
function listTasks(PDO $pdo, int $userId, ?string $q): void
{
    $sql = '
        SELECT t.id, t.title, t.due_date, t.priority,
               t.done, p.same_priority_count
        FROM tasks AS t
        JOIN (
            SELECT priority, COUNT(*) AS same_priority_count
            FROM tasks
            WHERE user_id = :group_user_id
            GROUP BY priority
        ) AS p ON t.priority = p.priority
        WHERE t.user_id = :user_id
    ';

    $params = [
        'group_user_id' => $userId,
        'user_id' => $userId
    ];

    if ($q !== null && trim($q) !== '') {
        $sql .= ' AND t.priority LIKE :q';
        $params['q'] = '%' . trim($q) . '%';
    }

    $sql .= ' ORDER BY t.id DESC';
    $stmt = $pdo->prepare($sql);
    countedExecute($stmt, $params);
    $tasks = $stmt->fetchAll();

    foreach ($tasks as &$task) {
        $task['same_priority_count'] = (int)$task['same_priority_count'];
    }
    unset($task);

    jsonResponse([
        'success' => true,
        'data' => $tasks
    ]);
}

// Отримання невиконаних завдань із персонального кешу
function pendingTasks(int $userId): void
{
    global $cacheStatus;

    lockPendingCache($userId);
    $cachedData = readPendingCache($userId);

    if ($cachedData !== null) {
        $cacheStatus = 'HIT';
        jsonResponse([
            'success' => true,
            'data' => $cachedData
        ]);
    }

    $cacheStatus = 'MISS';
    require __DIR__ . '/db.php';

    $stmt = $pdo->prepare(
        'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE done = 0 AND user_id = :user_id
         ORDER BY due_date ASC, id ASC'
    );

    countedExecute($stmt, ['user_id' => $userId]);
    $tasks = $stmt->fetchAll();
    writePendingCache($userId, $tasks);

    jsonResponse([
        'success' => true,
        'data' => $tasks
    ]);
}

// Отримання власного завдання за ID
function getTask(PDO $pdo, int $userId, int $id): void
{
    $stmt = $pdo->prepare(
        'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );

    countedExecute($stmt, [
        'id' => $id,
        'user_id' => $userId
    ]);

    $task = $stmt->fetch();
    if ($task === false) {
        apiError('Завдання не знайдено', 404);
    }

    jsonResponse([
        'success' => true,
        'data' => $task
    ]);
}

// Отримання даних POST-запиту
function getRequestData(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $contentType = strtolower(trim(explode(';', $contentType, 2)[0]));

    if ($contentType === 'application/json') {
        $rawData = file_get_contents('php://input');
        $data = json_decode($rawData);

        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data)) {
            apiError('Некоректне JSON-тіло запиту', 400);
        }
        return (array)$data;
    }
    return $_POST;
}

// Перевірка ID
function validateId(mixed $rawId): int
{
    if (!is_string($rawId) && !is_int($rawId)) {
        apiError('Некоректний або відсутній параметр id', 400);
    }

    $id = filter_var($rawId, FILTER_VALIDATE_INT, [
        'options' => [
            'min_range' => 1,
            'max_range' => 2147483647
        ]
    ]);

    if ($id === false) {
        apiError('Некоректний параметр id', 400);
    }
    return $id;
}

// Створення завдання
function createTask(int $userId): void
{
    $data = getRequestData();
    $title = $data['title'] ?? null;
    $dueDate = $data['due_date'] ?? null;
    $priority = $data['priority'] ?? null;

    if (!is_string($title)) {
        apiError('Поле title є обов’язковим', 400);
    }

    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 255) {
        apiError('Назва має містити від 1 до 255 символів', 400);
    }

    if (!is_string($priority) ||
        !in_array($priority, ['Низький', 'Середній', 'Високий'], true)) {
        apiError('Некоректне або відсутнє поле priority', 400);
    }

    if ($dueDate !== null) {
        if (!is_string($dueDate)) {
            apiError('Некоректний тип поля due_date', 400);
        }

        if ($dueDate === '') {
            $dueDate = null;
        } else {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $dueDate)) {
                apiError('Дата має бути у форматі YYYY-MM-DD', 400);
            }

            [$year, $month, $day] = explode('-', $dueDate);
            if ((int)$year < 1000 ||
                !checkdate((int)$month, (int)$day, (int)$year)) {
                apiError('Некоректна дата виконання', 400);
            }
        }
    }

    lockPendingCache($userId);
    require __DIR__ . '/db.php';

    invalidatePendingCache($userId);

    $stmt = $pdo->prepare(
        'INSERT INTO tasks (user_id, title, due_date, priority, done)
         VALUES (:user_id, :title, :due_date, :priority, 0)'
    );

    countedExecute($stmt, [
        'user_id' => $userId,
        'title' => $title,
        'due_date' => $dueDate,
        'priority' => $priority
    ]);

    $id = (int)$pdo->lastInsertId();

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

// Завершення лише власного завдання
function completeTask(int $userId): void
{
    $data = getRequestData();
    $id = validateId($data['id'] ?? null);

    lockPendingCache($userId);
    require __DIR__ . '/db.php';

    $stmt = $pdo->prepare(
        'SELECT id FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );

    countedExecute($stmt, [
        'id' => $id,
        'user_id' => $userId
    ]);

    if ($stmt->fetch() === false) {
        apiError('Завдання не знайдено', 404);
    }

    invalidatePendingCache($userId);

    $stmt = $pdo->prepare(
        'UPDATE tasks SET done = 1
         WHERE id = :id AND user_id = :user_id'
    );

    countedExecute($stmt, [
        'id' => $id,
        'user_id' => $userId
    ]);

    getTask($pdo, $userId, $id);
}

// Маршрутизація REST API
try {
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/cache.php';

    $method = $_SERVER['REQUEST_METHOD'];
    $resource = $_GET['resource'] ?? null;
    $id = $_GET['id'] ?? null;
    $action = $_GET['action'] ?? null;
    $q = $_GET['q'] ?? null;

    foreach ([
                 'resource' => $resource,
                 'id' => $id,
                 'action' => $action,
                 'q' => $q
             ] as $name => $value) {
        if ($value !== null && !is_string($value)) {
            apiError('Некоректний параметр ' . $name, 400);
        }
    }

    if ($resource !== 'tasks') {
        apiError('Невідомий ресурс', 404);
    }

    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        apiError('Метод не підтримується', 405);
    }

    $userId = requireApiAuth();

    if ($method === 'GET' && $action === 'complete') {
        header('Allow: POST');
        apiError('Метод не підтримується', 405);
    }

    if ($method === 'POST') {
        requireApiCsrfToken();
    }

    session_write_close();

    if ($id !== null) {
        $id = validateId($id);
    }

    if ($method === 'GET' && $action === 'pending' &&
        $id === null && $q === null) {
        pendingTasks($userId);

    } elseif ($method === 'GET' && $id === null && $action === null) {
        require __DIR__ . '/db.php';
        listTasks($pdo, $userId, $q);

    } elseif ($method === 'GET' && $id !== null && $action === null) {
        require __DIR__ . '/db.php';
        getTask($pdo, $userId, $id);

    } elseif ($method === 'POST' && $action === null && $id === null) {
        createTask($userId);

    } elseif ($method === 'POST' && $action === 'complete' && $id === null) {
        completeTask($userId);

    } else {
        apiError('Невідомий маршрут або дія', 404);
    }
} catch (Throwable $e) {
    error_log((string)$e);
    apiError('Внутрішня помилка сервера', 500);
}