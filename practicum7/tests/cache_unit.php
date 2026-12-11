<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__) . '/cache.php';
function verify(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException($what); } echo "PASS: $what\n"; }
// Unique test keys; invalidate only in this project's cache namespace.
lockTaskCache();
try {
    invalidateTaskCache();
    verify(readTaskCache('list:a') === null, 'cold cache');
    writeTaskCache('list:a', [['id' => 1]]);
    writeTaskCache('list:b', [['id' => 2]]);
    writeTaskCache('pending', []);
    verify(readTaskCache('list:a') === [['id' => 1]], 'first list cache');
    verify(readTaskCache('list:b') === [['id' => 2]], 'separate query keys');
    verify(readTaskCache('pending') === [], 'empty array is a valid HIT');
    touch(taskCacheFile('list:a'), time() - CACHE_TTL - 1);
    verify(readTaskCache('list:a') === null, 'TTL expiry');
    invalidateTaskCache();
    verify(readTaskCache('list:b') === null && readTaskCache('pending') === null, 'all keys invalidated');
    for ($i=0; $i<70; $i++) { writeTaskCache('test:' . $i, []); }
    verify(count(glob(taskCachePrefix() . '*.json')) === CACHE_MAX_ENTRIES, 'cache size bound');
} finally { invalidateTaskCache(); unlockTaskCache(); }
