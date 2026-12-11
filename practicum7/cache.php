<?php
const CACHE_TTL = 60;
const CACHE_MAX_ENTRIES = 64;
function taskCachePrefix(): string {
    // Для D:\xampp\htdocs\practicum7 це D:\xampp\tmp\practicum7_cache_... .
    // Один абсолютний шлях для Apache та CLI, незалежно від їхніх TEMP.
    $project = realpath(__DIR__) ?: __DIR__;
    if (DIRECTORY_SEPARATOR === '\\') { $project = strtolower($project); }
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'practicum7_cache_' . md5($project);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Не вдалося створити каталог кешу');
    }
    return $dir . DIRECTORY_SEPARATOR . 'entry_';
}
function lockTaskCache(): void {
    if (isset($GLOBALS['taskCacheLock'])) { return; }
    $lock = fopen(taskCachePrefix() . 'lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) { throw new RuntimeException('Не вдалося заблокувати кеш'); }
    $GLOBALS['taskCacheLock'] = $lock;
}
function unlockTaskCache(): void {
    if (isset($GLOBALS['taskCacheLock'])) {
        $lock = $GLOBALS['taskCacheLock'];
        unset($GLOBALS['taskCacheLock']);
        flock($lock, LOCK_UN); fclose($lock);
    }
}
function taskCacheFile(string $key): string { return taskCachePrefix() . hash('sha256', $key) . '.json'; }
function readTaskCache(string $key): ?array {
    $file = taskCacheFile($key);
    clearstatcache(true, $file);
    if (!is_file($file) || time() - filemtime($file) >= CACHE_TTL) { return null; }
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : null;
}
function writeTaskCache(string $key, array $data): void {
    $files = glob(taskCachePrefix() . '*.json');
    if ($files === false) { throw new RuntimeException('Не вдалося прочитати каталог кешу'); }
    foreach ($files as $i => $file) {
        clearstatcache(true, $file);
        if (time() - filemtime($file) >= CACHE_TTL) { unlink($file); unset($files[$i]); }
    }
    $target = taskCacheFile($key);
    if (!is_file($target) && count($files) >= CACHE_MAX_ENTRIES) {
        usort($files, static fn($a, $b) => filemtime($a) <=> filemtime($b));
        unlink($files[0]);
    }
    $tmp = tempnam(dirname($target), 'tasks_');
    if ($tmp === false) { throw new RuntimeException('Не вдалося створити кеш'); }
    try {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $target)) {
            throw new RuntimeException('Не вдалося записати кеш');
        }
    } finally { if (is_file($tmp)) { unlink($tmp); } }
}
// Видаляються ВСІ варіанти списку, а не тільки pending.
function invalidateTaskCache(): void {
    lockTaskCache();
    $files = glob(taskCachePrefix() . '*.json');
    if ($files === false) { throw new RuntimeException('Не вдалося прочитати каталог кешу'); }
    foreach ($files as $file) {
        if (!unlink($file)) { throw new RuntimeException('Не вдалося очистити кеш'); }
    }
}
