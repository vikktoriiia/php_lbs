<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/cache.php';
// Отримання невиконаних завдань
function pendingTasks(int $userId): array
{
    global $pdo;
    lockPendingCache($userId);
    $cached = readPendingCache($userId);
    if ($cached !== null) {
        return $cached;
    }
    $stmt = $pdo->prepare(
        'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE done = 0 AND user_id = :user_id
         ORDER BY due_date ASC, id ASC'
    );
    $stmt->execute(['user_id' => $userId]);
    $tasks = $stmt->fetchAll();
    writePendingCache($userId, $tasks);
    return $tasks;
}

// Пошук власних завдань за пріоритетом
function findByPriority(int $userId, string $priority): array
{
    global $pdo;
    $stmt = $pdo->prepare(
        'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE priority = :priority AND user_id = :user_id'
    );
    $stmt->execute([
        'priority' => $priority,
        'user_id' => $userId
    ]);
    return $stmt->fetchAll();
}

// Створення завдання
function addTask(int $userId, string $title, ?string $due_date, string $priority): void
{
    global $pdo;
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 255) {
        throw new InvalidArgumentException('Некоректна назва завдання');
    }
    if (!in_array($priority, ['Низький', 'Середній', 'Високий'], true)) {
        throw new InvalidArgumentException('Некоректний пріоритет');
    }
    if ($due_date === '') {
        $due_date = null;
    }
    if ($due_date !== null) {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $due_date)) {
            throw new InvalidArgumentException('Некоректний формат дати');
        }
        [$year, $month, $day] = explode('-', $due_date);
        if ((int)$year < 1000 || !checkdate((int)$month, (int)$day, (int)$year)) {
            throw new InvalidArgumentException('Некоректна дата');
        }
    }
    lockPendingCache($userId);
    invalidatePendingCache($userId);
    $stmt = $pdo->prepare(
        'INSERT INTO tasks (user_id, title, due_date, priority, done)
         VALUES (:user_id, :title, :due_date, :priority, 0)'
    );
    $stmt->execute([
        'user_id' => $userId,
        'title' => $title,
        'due_date' => $due_date,
        'priority' => $priority
    ]);
}

// Завершення власного завдання
function markDone(int $userId, int $id): bool
{
    global $pdo;
    lockPendingCache($userId);
    $stmt = $pdo->prepare(
        'SELECT id FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute(['id' => $id, 'user_id' => $userId]);
    if ($stmt->fetch() === false) {
        return false;
    }
    invalidatePendingCache($userId);
    $stmt = $pdo->prepare(
        'UPDATE tasks SET done = 1
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute(['id' => $id, 'user_id' => $userId]);
    return true;
}

// Видалення лише власного завдання
function deleteTask(int $userId, int $id): bool
{
    global $pdo;
    lockPendingCache($userId);
    $stmt = $pdo->prepare(
        'SELECT id FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute(['id' => $id, 'user_id' => $userId]);
    if ($stmt->fetch() === false) {
        return false;
    }
    invalidatePendingCache($userId);
    $stmt = $pdo->prepare(
        'DELETE FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute(['id' => $id, 'user_id' => $userId]);
    return $stmt->rowCount() > 0;
}