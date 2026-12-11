-- MariaDB / XAMPP. Окрема міграція індексів, повторний запуск дозволений.
USE practicum7;
CREATE INDEX IF NOT EXISTS idx_tasks_priority ON tasks (priority);
CREATE INDEX IF NOT EXISTS idx_tasks_priority_due ON tasks (priority, due_date, id);
ANALYZE TABLE tasks;
SHOW INDEX FROM tasks;
