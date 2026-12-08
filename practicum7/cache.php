<?php
// Час життя кешу в секундах
const CACHE_TTL = 60;
// Шлях до файлу кешу поза вебкаталогом
function pendingCacheFile(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'practicum7_pending_'
        . md5(__DIR__) . '.json';
}
// Читання актуального кешу
function readPendingCache(): ?array
{
    $file = pendingCacheFile();
    clearstatcache(true, $file);
    if (!is_file($file)) {
        return null;
    }
    if (time() - filemtime($file) >= CACHE_TTL) {
        return null;
    }
    $content = file_get_contents($file);

    if ($content === false) {
        return null;
    }

    $data = json_decode($content, true);

    return is_array($data) ? $data : null;
}

// Збереження результату в кеш
function writePendingCache(array $data): void
{
    $file = pendingCacheFile();
    $temporary = tempnam(sys_get_temp_dir(), 'tasks_');

    if ($temporary === false) {
        return;
    }

    try {
        file_put_contents(
            $temporary,
            json_encode(
                $data,
                JSON_UNESCAPED_UNICODE |
                JSON_INVALID_UTF8_SUBSTITUTE |
                JSON_THROW_ON_ERROR
            ),
            LOCK_EX
        );

        rename($temporary, $file);
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}