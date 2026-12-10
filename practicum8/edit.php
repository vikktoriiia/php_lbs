<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Cache-Control: no-store');
try {
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/cache.php';
    $userId = requireAuth();
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Метод не підтримується');
    }
    if ($method === 'POST') {
        requireCsrfToken();
    }

    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$id || $id < 1 || $id > 2147483647) {
        http_response_code(400);
        exit('Некоректний ID завдання');
    }

    require_once __DIR__ . '/db.php';

    if ($method === 'POST') {
        lockPendingCache($userId);
    }

    // Отримання лише власного завдання
    $stmt = $pdo->prepare(
            'SELECT id, title, due_date, priority, done
         FROM tasks
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute(['id' => $id, 'user_id' => $userId]);
    $task = $stmt->fetch();

    if (!$task) {
        http_response_code(404);
        exit('Завдання не знайдено');
    }

    if ($method === 'POST') {
        $title = $_POST['title'] ?? null;
        $dueDate = $_POST['due_date'] ?? '';
        $priority = $_POST['priority'] ?? null;
        $done = $_POST['done'] ?? '0';

        if (!is_string($title) || trim($title) === '' ||
                mb_strlen(trim($title)) > 255) {
            http_response_code(400);
            exit('Некоректна назва завдання');
        }

        if (!is_string($priority) ||
                !in_array($priority, ['Низький', 'Середній', 'Високий'], true)) {
            http_response_code(400);
            exit('Некоректний пріоритет');
        }

        if (!is_string($dueDate)) {
            http_response_code(400);
            exit('Некоректна дата');
        }

        if ($dueDate !== '') {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $dueDate)) {
                http_response_code(400);
                exit('Некоректний формат дати');
            }
            [$year, $month, $day] = explode('-', $dueDate);
            if ((int)$year < 1000 ||
                    !checkdate((int)$month, (int)$day, (int)$year)) {
                http_response_code(400);
                exit('Некоректна дата виконання');
            }
        }

        if (!in_array($done, ['0', '1'], true)) {
            http_response_code(400);
            exit('Некоректний статус завдання');
        }

        // Інвалідація кешу під файловим блокуванням
        invalidatePendingCache($userId);

        // Оновлення лише власного завдання
        $stmt = $pdo->prepare(
                'UPDATE tasks
             SET title = :title,
                 due_date = :due_date,
                 priority = :priority,
                 done = :done
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
                'title' => trim($title),
                'due_date' => $dueDate !== '' ? $dueDate : null,
                'priority' => $priority,
                'done' => (int)$done,
                'id' => $id,
                'user_id' => $userId
        ]);

        header('Location: index.php');
        exit;
    }
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    exit('Внутрішня помилка сервера');
}
?>
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Редагування завдання</title>
</head>
<body>
<h1>Редагування завдання</h1>
<form method="POST">
    <input type="hidden" name="csrf_token"
           value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">

    <label>Назва завдання:</label>
    <input type="text" name="title" maxlength="255"
           value="<?= htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8') ?>"
           required>
    <br><br>

    <label>Термін виконання:</label>
    <input type="date" name="due_date"
           value="<?= htmlspecialchars($task['due_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
    <br><br>

    <label>Пріоритет:</label>
    <select name="priority">
        <?php foreach (['Низький', 'Середній', 'Високий'] as $priority): ?>
            <option value="<?= htmlspecialchars($priority, ENT_QUOTES, 'UTF-8') ?>"
                    <?= $task['priority'] === $priority ? 'selected' : '' ?>>
                <?= htmlspecialchars($priority, ENT_QUOTES, 'UTF-8') ?>
            </option>
        <?php endforeach; ?>
    </select>
    <br><br>

    <label>
        <input type="checkbox" name="done" value="1"
                <?= $task['done'] ? 'checked' : '' ?>>
        Виконано
    </label>
    <br><br>
    <button type="submit">Зберегти зміни</button>
</form>
<br>
<a href="index.php">Повернутися до списку</a>
</body>
</html>