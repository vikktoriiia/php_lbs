<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__) . '/list_query.php';

function verify(bool $ok, string $what): void {
    if (!$ok) {
        throw new RuntimeException($what);
    }
    echo "PASS: $what\n";
}

// Новий пошук q
$o = listOptions(['q' => ' Вис ', 'limit' => '050']);
[$sql, $params] = listQuery($o);
verify(
    $params === ['q0' => '%Вис%', 'q1' => '%Вис%', 'q2' => '%Вис%']
    && !str_contains($sql, 't.priority LIKE')
    && substr_count($sql, 't.priority = _utf8mb4') === 3
    && substr_count($sql, ' LIKE :q') === 3
    && str_ends_with($sql, ' LIMIT 50'),
    'constant-domain search and numeric limit'
);

// Стара реалізація для порівняння
[$legacy, $legacyParams] = listQuery($o, true, false, true);
verify(
    $legacyParams === ['q' => '%Вис%']
    && str_contains($legacy, 't.priority LIKE :q'),
    'legacy comparison preserved'
);

// Незалежне дослідження індексів основної таблиці
[$isolated] = listQuery($o, true, true);
verify(
    substr_count($isolated, 'IGNORE INDEX') === 1
    && str_contains($isolated, 'FROM tasks AS t IGNORE INDEX'),
    'main table index isolated'
);

// Однакова фільтрація для N+1
[$old, $oldParams] = listQuery($o, false);
verify(
    $oldParams === $params
    && !str_contains($old, 'GROUP BY')
    && str_ends_with($old, ' LIMIT 50'),
    'N+1 uses identical filtering'
);

// Точний пріоритет і діапазон дат
$o = listOptions([
    'priority' => 'Високий',
    'due_from' => '2026-12-01',
    'due_to' => '2026-12-07'
]);
[$sql, $params] = listQuery($o, true, true, false, true);
verify(
    substr_count($sql, 'IGNORE INDEX') === 2
    && str_contains($sql, 't.priority = :priority')
    && str_contains($sql, 't.due_date >= :due_from')
    && str_contains($sql, 't.due_date <= :due_to')
    && count($params) === 3,
    'exact date range and index comparison'
);

// Перевірка некоректних параметрів
foreach ([
             ['q' => []],
             ['priority' => 'invalid'],
             ['limit' => '1 OR 1=1'],
             ['limit' => '0'],
             ['due_from' => '2026-02-30'],
             ['due_from' => '2026-12-07', 'due_to' => '2026-12-01']
         ] as $invalid) {
    try {
        listOptions($invalid);
        throw new RuntimeException('Invalid input accepted');
    } catch (InvalidArgumentException $e) {
    }
}
verify(true, 'invalid filters rejected');