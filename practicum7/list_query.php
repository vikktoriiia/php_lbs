<?php
// Нормалізація параметрів списку
function listOptions(array $input): array {
    $out = [];
    foreach (['q', 'priority', 'due_from', 'due_to', 'limit'] as $key) {
        $v = $input[$key] ?? '';
        if (!is_string($v)) {
            throw new InvalidArgumentException("Некоректний параметр $key");
        }
        $out[$key] = trim($v);
    }
    if ($out['priority'] !== '' && !in_array($out['priority'], ['Низький', 'Середній', 'Високий'], true)) {
        throw new InvalidArgumentException('Некоректний priority');
    }
    if (strlen($out['q']) > 200) {
        throw new InvalidArgumentException('Задовгий q');
    }
    foreach (['due_from', 'due_to'] as $key) {
        $v = $out[$key];
        if ($v !== '' && (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $v, $m) || (int)$m[1] < 1000 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
            throw new InvalidArgumentException("Некоректна дата $key");
        }
    }
    if ($out['due_from'] !== '' && $out['due_to'] !== '' && $out['due_from'] > $out['due_to']) {
        throw new InvalidArgumentException('due_from > due_to');
    }
    if ($out['limit'] !== '' && (!ctype_digit($out['limit']) || (int)$out['limit'] < 1 || (int)$out['limit'] > 1000)) {
        throw new InvalidArgumentException('limit: від 1 до 1000');
    }
    $out['limit'] = $out['limit'] === '' ? null : (int)$out['limit'];
    return $out;
}

// Формування SQL-запиту списку
function listQuery(array $o, bool $optimized = true, bool $ignoreIndexes = false, bool $legacyQ = false, bool $ignoreAggregateIndexes = false): array {
    $hint = $ignoreIndexes ? ' IGNORE INDEX (idx_tasks_priority, idx_tasks_priority_due)' : '';
    $aggregateHint = $ignoreAggregateIndexes ? ' IGNORE INDEX (idx_tasks_priority, idx_tasks_priority_due)' : '';
    $sql = 'SELECT t.id, t.title, t.due_date, t.priority, t.done';
    if ($optimized) {
        $sql .= ', p.same_priority_count';
    }
    $sql .= ' FROM tasks AS t' . $hint;
    if ($optimized) {
        $sql .= ' JOIN (
            SELECT priority, COUNT(*) AS same_priority_count
            FROM tasks' . $aggregateHint . '
            GROUP BY priority
        ) AS p ON t.priority = p.priority';
    }
    $where = [];
    $params = [];
    // Оптимізація пошуку q
    if ($o['q'] !== '') {
        $pattern = '%' . $o['q'] . '%';
        if ($legacyQ) {
            $where[] = 't.priority LIKE :q';
            $params['q'] = $pattern;
        } else {
            // Перевірка LIKE для трьох допустимих пріоритетів
            $branches = [];
            foreach (['Низький', 'Середній', 'Високий'] as $i => $priority) {
                $literal = "_utf8mb4'" . $priority . "' COLLATE utf8mb4_unicode_ci";
                $key = 'q' . $i;
                $branches[] = "(t.priority = $literal AND $literal LIKE :$key)";
                $params[$key] = $pattern;
            }
            $where[] = '(' . implode(' OR ', $branches) . ')';
        }
    }
    if ($o['priority'] !== '') {
        $where[] = 't.priority = :priority';
        $params['priority'] = $o['priority'];
    }
    if ($o['due_from'] !== '') {
        $where[] = 't.due_date >= :due_from';
        $params['due_from'] = $o['due_from'];
    }
    if ($o['due_to'] !== '') {
        $where[] = 't.due_date <= :due_to';
        $params['due_to'] = $o['due_to'];
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY t.id DESC';
    if ($o['limit'] !== null) {
        $sql .= ' LIMIT ' . $o['limit'];
    }
    return [$sql, $params];
}