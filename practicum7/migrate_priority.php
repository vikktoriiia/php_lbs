<?php
// Перевірка та обмеження допустимих пріоритетів
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/db.php';
try {
    $column = $pdo->query("SELECT COLLATION_NAME, IS_NULLABLE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tasks'
        AND COLUMN_NAME = 'priority'")->fetch();

    if (!$column || $column['COLLATION_NAME'] !== 'utf8mb4_unicode_ci' || $column['IS_NULLABLE'] !== 'NO') {
        throw new RuntimeException('Unexpected priority collation or nullable column; migration stopped.');
    }
    $invalid = $pdo->query("SELECT COUNT(*) FROM tasks
        WHERE BINARY priority NOT IN
        (BINARY 'Низький', BINARY 'Середній', BINARY 'Високий')")->fetchColumn();

    if ((int)$invalid !== 0) {
        throw new RuntimeException("Noncanonical priorities: $invalid. No data changed.");
    }
    $exists = $pdo->query("SELECT COUNT(*)
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tasks'
        AND CONSTRAINT_NAME = 'chk_tasks_priority_domain'
        AND CONSTRAINT_TYPE = 'CHECK'")->fetchColumn();

    if (!(int)$exists) {
        $pdo->exec("ALTER TABLE tasks
            ADD CONSTRAINT chk_tasks_priority_domain CHECK (
                BINARY priority IN
                (BINARY 'Низький', BINARY 'Середній', BINARY 'Високий')
            )");
    }
    echo "Priority domain: PASS; collation: utf8mb4_unicode_ci; CHECK installed.\n";
    foreach ($pdo->query('SELECT priority, COUNT(*) AS total FROM tasks GROUP BY priority')->fetchAll() as $row) {
        echo json_encode($row, JSON_UNESCAPED_UNICODE), PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}