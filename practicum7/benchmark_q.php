<?php
// Порівняльне дослідження пошуку q
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/db.php';
require_once __DIR__ . '/list_query.php';

function runQ(PDOStatement $stmt, array $params): array {
    $start = hrtime(true);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    return [(hrtime(true) - $start) / 1e6, $rows];
}
function medianQ(array $v): float {
    sort($v);
    $n = count($v);
    return ($v[intdiv($n - 1, 2)] + $v[intdiv($n, 2)]) / 2;
}
function p95Q(array $v): float {
    sort($v);
    return $v[(int)ceil(count($v) * 0.95) - 1];
}

try {
    $pdo->exec('SET SESSION query_cache_type = OFF');
    $column = $pdo->query("SELECT COLLATION_NAME, IS_NULLABLE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tasks'
        AND COLUMN_NAME = 'priority'")->fetch();

    $check = $pdo->query("SELECT COUNT(*)
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tasks'
        AND CONSTRAINT_NAME = 'chk_tasks_priority_domain'
        AND CONSTRAINT_TYPE = 'CHECK'")->fetchColumn();

    if (!$column || $column['COLLATION_NAME'] !== 'utf8mb4_unicode_ci' || $column['IS_NULLABLE'] !== 'NO' || !(int)$check) {
        throw new RuntimeException('Run migrate_priority.php first');
    }
    $invalid = $pdo->query("SELECT COUNT(*) FROM tasks
        WHERE BINARY priority NOT IN
        (BINARY 'Низький', BINARY 'Середній', BINARY 'Високий')")->fetchColumn();

    if ((int)$invalid !== 0) {
        throw new RuntimeException('Invalid priority domain');
    }
    echo 'MariaDB: ', $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
    echo 'Rows: ', $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn(), PHP_EOL;
    echo 'No file cache; no N+1; SELECT result cache OFF.', PHP_EOL;
    echo 'Only main-table secondary indexes vary.', PHP_EOL;
    echo 'Aggregate indexes remain available.', PHP_EOL;

    // Перевірка еквівалентності старого та нового пошуку
    $equivalence = [
        ['q' => 'Вис'],
        ['q' => 'вИС'],
        ['q' => 'Сер'],
        ['q' => 'Низ'],
        ['q' => 'ий'],
        ['q' => 'і'],
        ['q' => '%'],
        ['q' => '_'],
        ['q' => '\\'],
        ['q' => 'немає такого'],
        ['q' => ''],
        ['q' => ' Вис '],
        ['q' => 'Вис', 'limit' => '50'],
        ['q' => 'Вис', 'priority' => 'Низький'],
        ['q' => 'Вис', 'due_from' => '2026-12-01', 'due_to' => '2026-12-07']
    ];
    foreach ($equivalence as $input) {
        $o = listOptions($input);
        [$a, $ap] = listQuery($o, true, false, true);
        [$b, $bp] = listQuery($o);
        [, $ar] = runQ($pdo->prepare($a), $ap);
        [, $br] = runQ($pdo->prepare($b), $bp);
        if ($ar !== $br) {
            throw new RuntimeException('Different results: ' . json_encode($input, JSON_UNESCAPED_UNICODE));
        }
        echo 'PASS ', json_encode($input, JSON_UNESCAPED_UNICODE), ' rows=', count($br), PHP_EOL;
    }

    // Чотири режими для відокремлення впливу індексу
    $modes = [
        'old_without_main' => [true, true],
        'old_with_main' => [true, false],
        'new_without_main' => [false, true],
        'new_with_main' => [false, false]
    ];
    $cases = [
        'q_high_full' => ['q' => 'Вис'],
        'q_medium_full' => ['q' => 'Сер'],
        'q_low_full' => ['q' => 'Низ'],
        'q_high_limit50' => ['q' => 'Вис', 'limit' => '50'],
        'q_multiple_full' => ['q' => 'ий']
    ];
    $summary = [];
    $raw = [];

    foreach ($cases as $case => $input) {
        // Основний SELECT API та окремий діагностичний SELECT
        foreach ([true, false] as $aggregate) {
            $kind = $aggregate ? 'api_select' : 'filter_only';
            echo PHP_EOL, '=== ', $case, ' / ', $kind, ' ===', PHP_EOL;
            $o = listOptions($input);
            $stmts = [];
            $params = [];
            $times = [];
            $plans = [];

            foreach ($modes as $mode => [$legacy, $ignore]) {
                [$sql, $params[$mode]] = listQuery($o, $aggregate, $ignore, $legacy);
                echo $mode, ': ', $sql, PHP_EOL;
                echo 'Params: ', json_encode($params[$mode], JSON_UNESCAPED_UNICODE), PHP_EOL;
                $ex = $pdo->prepare('EXPLAIN ' . $sql);
                $ex->execute($params[$mode]);
                $plans[$mode] = ['type' => '', 'key' => '', 'rows' => '', 'extra' => ''];

                foreach ($ex->fetchAll() as $row) {
                    echo json_encode($row, JSON_UNESCAPED_UNICODE), PHP_EOL;
                    if ($row['table'] === 't') {
                        $plans[$mode] = [
                            'type' => $row['type'] ?? '',
                            'key' => $row['key'] ?? '',
                            'rows' => $row['rows'] ?? '',
                            'extra' => $row['Extra'] ?? ''
                        ];
                    }
                }
                $stmts[$mode] = $pdo->prepare($sql);
                $times[$mode] = [];
            }

            // 5 прогрівальних і 30 вимірюваних повторів
            $keys = array_keys($modes);
            for ($i = 0; $i < 35; $i++) {
                $order = array_merge(
                    array_slice($keys, $i % 4),
                    array_slice($keys, 0, $i % 4)
                );
                $reference = null;
                foreach ($order as $mode) {
                    [$ms, $rows] = runQ($stmts[$mode], $params[$mode]);
                    if ($reference === null) {
                        $reference = $rows;
                    } elseif ($reference !== $rows) {
                        throw new RuntimeException("Different rows in $case/$kind/$mode");
                    }
                    if ($i >= 5) {
                        $times[$mode][] = $ms;
                        $raw[] = [$case, $kind, $mode, $i - 4, $ms];
                    }
                }
            }

            // Підсумкові показники часу та плану виконання
            $med = [];
            foreach ($keys as $mode) {
                $med[$mode] = medianQ($times[$mode]);
                $p = $plans[$mode];
                $p95 = p95Q($times[$mode]);
                $mean = array_sum($times[$mode]) / count($times[$mode]);
                printf("%s: rows=%d; median=%.4f ms; p95=%.4f ms; main type=%s; key=%s; estimated rows=%s\n",
                    $mode, count($reference), $med[$mode], $p95,
                    $p['type'], $p['key'], $p['rows']);
                $summary[] = [
                    $case, $kind, $mode, count($reference),
                    $med[$mode], $p95, $mean, $p['type'],
                    $p['key'], $p['rows'], $p['extra']
                ];
            }
            printf("Main index effect on old q: %.2f%%\n",
                100 * (1 - $med['old_with_main'] / $med['old_without_main']));
            printf("Main index effect on new q: %.2f%%\n",
                100 * (1 - $med['new_with_main'] / $med['new_without_main']));
            printf("Rewrite effect with indexes: %.2f%%\n",
                100 * (1 - $med['new_with_main'] / $med['old_with_main']));
            echo 'Result equivalence: PASS', PHP_EOL;
        }
    }

    // Збереження результатів
    $dir = __DIR__ . '/results';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $files = [
        'q_summary.csv' => [
            ['case', 'query_kind', 'mode', 'result_rows', 'median_ms', 'p95_ms', 'mean_ms', 'main_type', 'main_key', 'main_estimated_rows', 'main_extra'],
            $summary
        ],
        'q_samples.csv' => [
            ['case', 'query_kind', 'mode', 'repeat', 'ms'],
            $raw
        ]
    ];
    foreach ($files as $name => [$header, $records]) {
        $f = fopen($dir . '/' . $name, 'w');
        if (!$f) {
            throw new RuntimeException("Cannot write $name");
        }
        fputcsv($f, $header);
        foreach ($records as $r) {
            fputcsv($f, $r);
        }
        fclose($f);
    }
    echo 'ALL Q COMPARISONS PASSED', PHP_EOL;
    echo 'Saved results/q_summary.csv and q_samples.csv', PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}