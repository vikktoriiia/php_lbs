<?php
// Час життя кешу в секундах
const CACHE_TTL = 60;
// Окремий файл кешу для кожного користувача
function pendingCacheFile(int $userId): string
{
    if ($userId <= 0) {
        throw new InvalidArgumentException(
            'Некоректний ID користувача'
        );
    }

    return sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'practicum8_pending_'
        . md5(__DIR__)
        . '_user_' . $userId
        . '.json';
}

// Окремий файл блокування для користувача
function pendingCacheLockFile(int $userId): string
{
    return pendingCacheFile($userId) . '.lock';
}

// Блокування кешу до завершення HTTP-запиту
function lockPendingCache(int $userId): void
{
    static $handles = [];

    if (isset($handles[$userId]) &&
        is_resource($handles[$userId])) {
        return;
    }

    $handle = fopen(
        pendingCacheLockFile($userId),
        'c'
    );

    if ($handle === false) {
        throw new RuntimeException(
            'Не вдалося відкрити файл блокування кешу'
        );
    }

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);

        throw new RuntimeException(
            'Не вдалося заблокувати кеш'
        );
    }

    $handles[$userId] = $handle;

    register_shutdown_function(
        static function () use ($handle): void {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    );
}

// Читання актуального кешу користувача
function readPendingCache(int $userId): ?array
{
    lockPendingCache($userId);

    $file = pendingCacheFile($userId);

    clearstatcache(true, $file);

    if (!is_file($file)) {
        return null;
    }

    $modifiedTime = filemtime($file);

    if ($modifiedTime === false ||
        time() - $modifiedTime >= CACHE_TTL) {
        return null;
    }

    $content = file_get_contents($file);

    if ($content === false) {
        return null;
    }

    $data = json_decode($content, true);

    return is_array($data) ? $data : null;
}

// Збереження кешу конкретного користувача
function writePendingCache(
    int $userId,
    array $data
): void {
    lockPendingCache($userId);

    $file = pendingCacheFile($userId);

    $temporary = tempnam(
        sys_get_temp_dir(),
        'practicum8_tasks_'
    );

    if ($temporary === false) {
        throw new RuntimeException(
            'Не вдалося створити тимчасовий файл'
        );
    }

    try {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE |
            JSON_INVALID_UTF8_SUBSTITUTE |
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents(
                $temporary,
                $json,
                LOCK_EX
            ) === false) {
            throw new RuntimeException(
                'Не вдалося записати кеш'
            );
        }

        if (!rename($temporary, $file)) {
            throw new RuntimeException(
                'Не вдалося оновити кеш'
            );
        }

        clearstatcache(true, $file);

    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

// Інвалідація кешу конкретного користувача
function invalidatePendingCache(int $userId): void
{
    lockPendingCache($userId);

    $file = pendingCacheFile($userId);

    clearstatcache(true, $file);

    if (is_file($file)) {
        if (!unlink($file)) {
            throw new RuntimeException(
                'Не вдалося очистити кеш'
            );
        }
    }

    clearstatcache(true, $file);
}
