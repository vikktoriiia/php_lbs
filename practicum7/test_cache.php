<?php
// Інтеграційний тест. Потрібні Apache + MariaDB, заповнена таблиця та PHP CLI.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$base = rtrim($argv[1] ?? 'http://localhost/practicum7', '/');
$api = '/api.php?resource=tasks';
function request(string $path, string $method = 'GET', ?array $data = null, bool $form = false): array {
    global $base;
    $http = ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120];
    if ($data !== null) {
        $http['header'] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
        $http['content'] = $form ? http_build_query($data) : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    $body = file_get_contents($base . $path, false, stream_context_create(['http' => $http]));
    if ($body === false) { throw new RuntimeException('HTTP failed: ' . $path); }
    $headers = [];
    foreach ($http_response_header as $line) {
        if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $headers[strtolower($k)] = trim($v); }
    }
    preg_match('/\s(\d{3})\s/', $http_response_header[0], $m);
    return ['status' => (int)($m[1] ?? 0), 'headers' => $headers, 'json' => json_decode($body, true), 'body' => $body];
}
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException('FAIL: ' . $message); }
}
function getList(string $path, ?string $expectedCache = null): array {
    $r = request($path);
    $h = $r['headers']; $j = $r['json'];
    check($r['status'] === 200 && ($j['success'] ?? false) === true && is_array($j['data'] ?? null), 'GET ' . $path);
    $cache = $h['x-cache'] ?? '?'; $sql = $h['x-sql-queries'] ?? '?';
    if ($expectedCache !== null) { check($cache === $expectedCache, "$path expected $expectedCache, got $cache"); }
    check(($cache === 'HIT' && $sql === '0') || (in_array($cache, ['MISS', 'NONE'], true) && $sql === '1'), 'SQL count on ' . $path);
    printf("%s | %s | SQL=%s | rows=%d | PHP=%s ms | peak=%s MB\n", $path, $cache, $sql, count($j['data']), $h['x-execution-time-ms'] ?? '?', $h['x-peak-memory-mb'] ?? '?');
    return $j['data'];
}
function rowById(array $rows, int $id): ?array {
    foreach ($rows as $row) { if ((int)$row['id'] === $id) { return $row; } }
    return null;
}
$paths = [
    'all' => $api,
    'search' => $api . '&q=' . rawurlencode('Вис'),
    'exact' => $api . '&priority=' . rawurlencode('Високий') . '&due_from=2026-12-01&due_to=2026-12-07',
    'pending' => $api . '&action=pending',
    'limited' => $api . '&limit=50',
];
function warm(array $paths): void {
    foreach ($paths as $path) { getList($path); getList($path, 'HIT'); }
}
function afterChange(array $paths, int $id, string $operation, string $title = ''): void {
    echo PHP_EOL, 'After ', $operation, ':', PHP_EOL;
    foreach ($paths as $key => $path) {
        $rows = getList($path, 'MISS');
        $row = rowById($rows, $id);
        if ($operation === 'delete' || ($operation === 'complete' && $key === 'pending') || ($operation === 'edit' && in_array($key, ['search', 'exact'], true))) {
            check($row === null, "$operation: absent from $key");
        } else {
            check($row !== null, "$operation: present in $key");
            check((int)$row['done'] === ($operation === 'complete' ? 1 : 0), "$operation: correct done in $key");
            check($row['title'] === $title, "$operation: correct title in $key");
        }
        check($rows === getList($path, 'HIT'), "$key: MISS and HIT body differ");
        check($rows === getList($path . '&cache=off', 'NONE'), "$key: cached data differs from database");
    }
    echo "PASS: $operation invalidated all cached list variants and data is current.\n";
}
$id = null; $title = 'PR7 cache verification ' . bin2hex(random_bytes(6));
try {
    echo "Before create:\n"; warm($paths);
    $r = request($api, 'POST', ['title' => $title, 'priority' => 'Високий', 'due_date' => '2026-12-03']);
    check($r['status'] === 201 && ($r['json']['success'] ?? false), 'create');
    $id = (int)$r['json']['data']['id']; check($id > 0, 'created id');
    afterChange($paths, $id, 'create', $title);
    $r = request($api . '&action=complete', 'POST', ['id' => $id]);
    check($r['status'] === 200 && (int)($r['json']['data']['done'] ?? 0) === 1, 'complete');
    afterChange($paths, $id, 'complete', $title);
    $title .= ' edited';
    $r = request('/edit.php?id=' . $id, 'POST', ['title' => $title, 'priority' => 'Низький', 'due_date' => '2026-12-03'], true);
    check($r['status'] === 302, 'edit redirect');
    afterChange($paths, $id, 'edit', $title);
    $r = request('/delete.php', 'POST', ['id' => $id], true);
    check($r['status'] === 302, 'delete redirect');
    afterChange($paths, $id, 'delete');
    $id = null;
    foreach ($paths as $path) { check(getList($path, 'HIT') === getList($path . '&cache=off', 'NONE'), 'cache bypass equality'); }
    echo "\nALL CACHE INTEGRATION TESTS PASSED\n";
} finally {
    if ($id !== null) { request('/delete.php', 'POST', ['id' => $id], true); }
}
