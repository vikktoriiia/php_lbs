<?php
// CLI: відтворювані HTTP-тести Apache Bench. PHP >= 8.2.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
set_time_limit(0);
$base = rtrim($argv[1] ?? 'http://localhost/practicum7', '/');
$ab = $argv[2] ?? 'D:\\xampp\\apache\\bin\\ab.exe';
$fullBaseline = in_array('--full-nplus1', $argv, true);
$dir = __DIR__ . '/results';
if (!is_dir($dir)) { mkdir($dir, 0775, true); }
$runDir = $dir . '/ab_' . date('Ymd_His') . '_' . getmypid();
if (!mkdir($runDir)) { throw new RuntimeException('Cannot create result directory'); }
function profile(string $url): array {
    $body = file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 900, 'ignore_errors' => true]]));
    if ($body === false || !preg_match('/\s200\s/', $http_response_header[0] ?? '')) { throw new RuntimeException('HTTP failed: ' . $url); }
    $j = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (($j['success'] ?? false) !== true || !is_array($j['data'] ?? null)) { throw new RuntimeException('Invalid JSON: ' . $url); }
    $h = [];
    foreach ($http_response_header as $line) {
        if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $h[strtolower($k)] = trim($v); }
    }
    return ['data' => $j['data'], 'rows' => count($j['data']), 'bytes' => strlen($body), 'sha256' => hash('sha256', $body), 'sql' => $h['x-sql-queries'] ?? '?', 'php_ms' => $h['x-execution-time-ms'] ?? '?', 'memory_mb' => $h['x-peak-memory-mb'] ?? '?', 'cache' => $h['x-cache'] ?? '?'];
}
function logProfile($file, string $label, array $p): void {
    unset($p['data']);
    $line = $label . ': ' . json_encode($p, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    echo $line; file_put_contents($file, $line, FILE_APPEND);
}
function field(string $s, string $label, bool $optional = false): float {
    if (preg_match('/^' . preg_quote($label, '/') . ':\s*([0-9.]+)/m', $s, $m)) { return (float)$m[1]; }
    if ($optional) { return 0; }
    throw new RuntimeException('ab output missing: ' . $label);
}
$prof = $runDir . '/profiles.txt';
$legacy = $base . '/api_nplus1.php?resource=tasks';
$new = $base . '/api.php?resource=tasks';
// Контроль повного списку: однаковий результат, N+1 проти одного SQL.
$before = profile($legacy); $after = profile($new . '&cache=off');
logProfile($prof, 'Full N+1', $before); logProfile($prof, 'Full optimized (no cache)', $after);
if ($before['data'] !== $after['data'] || $before['sql'] !== (string)($before['rows'] + 1) || $after['sql'] !== '1') { throw new RuntimeException('Full-list comparison failed'); }
unset($before, $after);
// Основне зіставлення N+1: 200 запитів, c=20, однакові 50 останніх рядків.
// Повний список додатково тестується з кешем/без кешу, без limit.
$cases = [
    ['nplus1_limit50', $legacy . '&limit=50', 200, 20, 'NONE', 51],
    ['optimized_limit50', $new . '&limit=50&cache=off', 200, 20, 'NONE', 1],
    ['cached_limit50', $new . '&limit=50', 200, 20, 'HIT', 0],
    ['main_full_uncached', $new . '&cache=off', 200, 20, 'NONE', 1],
    ['main_full_cached', $new, 200, 20, 'HIT', 0],
    ['stress_uncached_limit50', $new . '&limit=50&cache=off', 1000, 20, 'NONE', 1],
    ['stress_cached_limit50', $new . '&limit=50', 1000, 20, 'HIT', 0],
    ['search_uncached', $new . '&q=' . rawurlencode('Вис') . '&cache=off', 200, 20, 'NONE', 1],
    ['search_cached', $new . '&q=' . rawurlencode('Вис'), 200, 20, 'HIT', 0],
    ['pending_uncached', $new . '&action=pending&cache=off', 200, 20, 'NONE', 1],
    ['pending_cached', $new . '&action=pending', 200, 20, 'HIT', 0],
];
if ($fullBaseline) { array_unshift($cases, ['nplus1_full', $legacy, 200, 20, 'NONE', null]); }
$expected = profile($legacy . '&limit=50'); $actual = profile($new . '&limit=50&cache=off');
if ($expected['data'] !== $actual['data'] || $expected['rows'] !== 50) { throw new RuntimeException('Use seed.php first; limit50 comparison failed'); }
logProfile($prof, 'Limited N+1', $expected); logProfile($prof, 'Limited optimized', $actual);
unset($expected, $actual);
$f = fopen($runDir . '/ab_summary.csv', 'w');
fputcsv($f, ['scenario','trial','n','c','complete','failed','non2xx','seconds','rps','mean_ms','p95_ms','max_ms','bytes','cache_before','cache_after','notes']);
for ($trial = 1; $trial <= 3; $trial++) {
    // Чергуємо порядок сценаріїв, щоб частково зменшити систематичний вплив прогріву.
    foreach ($trial % 2 === 0 ? array_reverse($cases) : $cases as [$name,$url,$n,$c,$cache,$sql]) {
        echo PHP_EOL, "=== $name | trial $trial | n=$n c=$c ===", PHP_EOL;
        $p = profile($url); if ($cache === 'HIT') { $p = profile($url); }
        if ($p['cache'] !== $cache || ($sql !== null && $p['sql'] !== (string)$sql)) { throw new RuntimeException('Unexpected cache/SQL count before ' . $name); }
        logProfile($prof, "$name trial $trial before", $p);
        $path = $runDir . '/' . $name . '_' . $trial . '.txt';
        $args = [$ab, '-n', (string)$n, '-c', (string)$c, '-s', '900', '-q', $url];
        echo 'Command: ', implode(' ', array_map(static fn($a) => '"' . $a . '"', $args)), PHP_EOL;
        $proc = proc_open($args, [0 => ['pipe','r'], 1 => ['file',$path,'w'], 2 => ['file',$path . '.err','w']], $pipes);
        if (!is_resource($proc)) { throw new RuntimeException('Unable to start Apache Bench'); }
        fclose($pipes[0]); $exit = proc_close($proc);
        $out = file_get_contents($path); echo $out;
        if ($exit !== 0) { throw new RuntimeException('Apache Bench failed: ' . $path . '.err'); }
        $complete = field($out,'Complete requests'); $failed = field($out,'Failed requests'); $non2xx = field($out,'Non-2xx responses',true);
        $seconds = field($out,'Time taken for tests'); $rps = field($out,'Requests per second'); $mean = field($out,'Time per request'); $bytes = field($out,'Document Length');
        if (!preg_match('/^\s*95%\s+(\d+)/m',$out,$m)) { throw new RuntimeException('ab p95 missing'); } $p95 = (int)$m[1];
        if (!preg_match('/^\s*100%\s+(\d+)/m',$out,$m)) { throw new RuntimeException('ab max missing'); } $max = (int)$m[1];
        $post = profile($url); logProfile($prof, "$name trial $trial after", $post);
        $notes = $cache === 'HIT' ? 'Warm at start; TTL may expire during run' : 'Cache bypassed';
        fputcsv($f, [$name,$trial,$n,$c,$complete,$failed,$non2xx,$seconds,$rps,$mean,$p95,$max,$bytes,$p['cache'],$post['cache'],$notes]); fflush($f);
        if ($complete !== (float)$n || $failed !== 0.0 || $non2xx !== 0.0 || $p['sha256'] !== $post['sha256'] || $bytes !== (float)$p['bytes']) { throw new RuntimeException('Invalid comparison; see ' . $path); }
        unset($p,$post);
    }
}
fclose($f);
echo PHP_EOL, 'Saved results: ', $runDir, PHP_EOL;
