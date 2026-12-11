<?php
// CLI: вимірювання тих самих SELECT, які виконує API; без файлового кешу.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/db.php';
require_once __DIR__ . '/list_query.php';
// MariaDB: виключаємо серверний кеш результатів SELECT, але не буфер InnoDB.
$pdo->exec('SET SESSION query_cache_type = OFF');
function runSelect(PDOStatement $s, array $params): array {
    $start = hrtime(true);
    $s->execute($params);
    $rows = $s->fetchAll();
    return [(hrtime(true) - $start) / 1e6, $rows];
}
function median(array $a): float {
    sort($a); $n = count($a);
    return ($a[intdiv($n - 1, 2)] + $a[intdiv($n, 2)]) / 2;
}
function p95(array $a): float { sort($a); return $a[(int)ceil(count($a) * .95) - 1]; }
$cases = [
    'LIKE only' => ['q' => 'Вис'],
    'LIKE + date range' => ['q' => 'Вис', 'due_from' => '2026-12-01', 'due_to' => '2026-12-07'],
    'Exact priority + date range' => ['priority' => 'Високий', 'due_from' => '2026-12-01', 'due_to' => '2026-12-07'],
];
$metadata = $pdo->query('SELECT COUNT(*) AS total, SUM(done = 0) AS pending FROM tasks')->fetch();
echo 'MariaDB: ', $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
echo json_encode($metadata, JSON_UNESCAPED_UNICODE), PHP_EOL;
print_r($pdo->query('SHOW INDEX FROM tasks')->fetchAll());
$summary = []; $reference = [];
foreach ($cases as $name => $input) {
    echo PHP_EOL, '=== ', $name, ' ===', PHP_EOL;
    $o = listOptions($input); $statements = []; $times = []; $params = [];
    foreach ([true, false] as $ignore) {
        $mode = $ignore ? 'without' : 'with';
        [$sql, $params[$mode]] = listQuery($o, true, $ignore);
        echo $mode, ': ', $sql, PHP_EOL, 'parameters: ', json_encode($params[$mode], JSON_UNESCAPED_UNICODE), PHP_EOL;
        $explain = $pdo->prepare('EXPLAIN ' . $sql);
        $explain->execute($params[$mode]);
        foreach ($explain->fetchAll() as $row) { echo json_encode($row, JSON_UNESCAPED_UNICODE), PHP_EOL; }
        $statements[$mode] = $pdo->prepare($sql);
        $times[$mode] = [];
    }
    for ($i = 0; $i < 35; $i++) {
        $results = [];
        // 5 прогрівальних пар + 30 вимірюваних; чергуємо порядок.
        foreach ($i % 2 === 0 ? ['without', 'with'] : ['with', 'without'] as $mode) {
            [$ms, $results[$mode]] = runSelect($statements[$mode], $params[$mode]);
            if ($i >= 5) { $times[$mode][] = $ms; }
        }
        if ($results['without'] !== $results['with']) { throw new RuntimeException('Different query results'); }
    }
    $reference[$name] = $results['with'];
    $a = median($times['without']); $b = median($times['with']);
    foreach (['without', 'with'] as $mode) {
        printf("%s: rows=%d, median=%.4f ms, p95=%.4f ms, mean=%.4f ms\n", $mode, count($results[$mode]), median($times[$mode]), p95($times[$mode]), array_sum($times[$mode]) / count($times[$mode]));
        echo 'samples_ms: ', implode(', ', array_map(static fn($v) => sprintf('%.4f', $v), $times[$mode])), PHP_EOL;
    }
    printf("Median change (positive = faster): %.2f%%\n", $a > 0 ? ($a - $b) / $a * 100 : 0);
    $summary[] = [$name, count($results['with']), $a, $b, p95($times['without']), p95($times['with'])];
}
if ($reference['LIKE + date range'] !== $reference['Exact priority + date range']) {
    throw new RuntimeException('LIKE and exact filters returned different rows; check priority domain');
}
echo PHP_EOL, 'LIKE + date range equals exact priority + date range: PASS', PHP_EOL;
$path = __DIR__ . '/results'; if (!is_dir($path)) { mkdir($path, 0775, true); }
$f = fopen($path . '/index_summary.csv', 'w');
fputcsv($f, ['scenario', 'rows', 'median_without_ms', 'median_with_ms', 'p95_without_ms', 'p95_with_ms']);
foreach ($summary as $r) { fputcsv($f, $r); } fclose($f);
echo 'Saved results/index_summary.csv', PHP_EOL;
