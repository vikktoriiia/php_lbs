<?php
// Практична робота №7
// Генерація 10 000 тестових завдань
// Дозволяємо запуск лише через термінал
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/cache.php';

const TEST_TASK_COUNT = 10000;

// Варіанти назв тестових завдань
$titles = [
    'Підготувати звіт',
    'Виконати лабораторну роботу',
    'Перевірити роботу API',
    'Опрацювати документацію',
    'Протестувати застосунок',
    'Виправити помилки',
    'Оновити базу даних',
    'Підготувати презентацію',
    'Виконати практичну роботу',
    'Перевірити SQL-запити'
];

// Можливі пріоритети
$priorities = [
    'Низький',
    'Середній',
    'Високий'
];

try {
    // Блокування кешу перед зміною даних
    lockPendingCache();

    $pdo->beginTransaction();

    // Видалення раніше згенерованих записів
    // Початкові завдання зберігаються
    $pdo->exec(
        "DELETE FROM tasks
         WHERE title LIKE 'SEED:%'"
    );

    // Видалення завдань попередніх перевірок кешу
    $pdo->exec(
        "DELETE FROM tasks
         WHERE title IN (
             'CacheInvalidationTest',
             'CacheTest2'
         )"
    );

    // Підготовлений SQL-запит
    $stmt = $pdo->prepare(
        'INSERT INTO tasks
         (title, due_date, priority, done)
         VALUES
         (:title, :due_date, :priority, :done)'
    );

    // Фіксоване зерно для відтворюваності даних
    mt_srand(7);

    for ($i = 1; $i <= TEST_TASK_COUNT; $i++) {

        $title = 'SEED: '
            . $titles[mt_rand(0, count($titles) - 1)]
            . ' №' . $i;

        $priority = $priorities[mt_rand(0, 2)];

        // Приблизно 30% завдань виконані
        $done = mt_rand(1, 100) <= 30 ? 1 : 0;

        // Різні дати виконання
        $dueDate = date(
            'Y-m-d',
            strtotime(
                '2026-12-01 +' . mt_rand(0, 365) . ' days'
            )
        );

        $stmt->execute([
            'title' => $title,
            'due_date' => $dueDate,
            'priority' => $priority,
            'done' => $done
        ]);
    }

    $pdo->commit();

    // Скидання кешу після зміни даних
    invalidatePendingCache();

    echo "Generated tasks: " . TEST_TASK_COUNT . PHP_EOL;

    // Загальна кількість записів
    $total = $pdo->query(
        'SELECT COUNT(*) FROM tasks'
    )->fetchColumn();

    echo "Total tasks: " . $total . PHP_EOL;

    // Кількість невиконаних завдань
    $pending = $pdo->query(
        'SELECT COUNT(*) FROM tasks WHERE done = 0'
    )->fetchColumn();

    echo "Pending tasks: " . $pending . PHP_EOL;

    // Кількість виконаних завдань
    $completed = $pdo->query(
        'SELECT COUNT(*) FROM tasks WHERE done = 1'
    )->fetchColumn();

    echo "Completed tasks: " . $completed . PHP_EOL;

    echo "Cache invalidated successfully." . PHP_EOL;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "Error: " . $e->getMessage() . PHP_EOL;
    exit(1);
}