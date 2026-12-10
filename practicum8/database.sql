-- Практична робота №8
-- Варіант №7: Трекер завдань

CREATE DATABASE IF NOT EXISTS practicum8
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE practicum8;

-- Таблиця користувачів
CREATE TABLE IF NOT EXISTS users (
                                     id INT AUTO_INCREMENT PRIMARY KEY,
                                     username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB;

-- Таблиця завдань
CREATE TABLE IF NOT EXISTS tasks (
                                     id INT AUTO_INCREMENT PRIMARY KEY,
                                     user_id INT NOT NULL,
                                     title VARCHAR(255) NOT NULL,
    due_date DATE DEFAULT NULL,
    priority VARCHAR(20) NOT NULL DEFAULT 'Низький',
    done TINYINT(1) NOT NULL DEFAULT 0,

    INDEX idx_tasks_priority (priority),
    INDEX idx_tasks_user_id (user_id),

    CONSTRAINT fk_tasks_user
    FOREIGN KEY (user_id)
    REFERENCES users(id)
    ON DELETE CASCADE
    ) ENGINE=InnoDB;

-- Оновлення раніше створеної таблиці
ALTER TABLE tasks
    ADD COLUMN IF NOT EXISTS user_id INT NULL AFTER id;

-- Службовий власник для збереження старих завдань.
-- Вхід під цим обліковим записом не дозволяється.
INSERT INTO users (username, password_hash)
SELECT '__legacy__', '!'
    WHERE NOT EXISTS (
    SELECT 1 FROM users
    WHERE username = '__legacy__'
);

-- Прив'язка старих завдань до службового власника
UPDATE tasks
SET user_id = (
    SELECT id FROM users
    WHERE username = '__legacy__'
)
WHERE user_id IS NULL;

-- Кожне завдання повинно мати власника
ALTER TABLE tasks
    MODIFY COLUMN user_id INT NOT NULL;

-- Індекси
CREATE INDEX IF NOT EXISTS idx_tasks_priority
    ON tasks (priority);

CREATE INDEX IF NOT EXISTS idx_tasks_user_id
    ON tasks (user_id);

-- Додавання зовнішнього ключа для старої таблиці
SET @fk_exists = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tasks'
      AND CONSTRAINT_NAME = 'fk_tasks_user'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @sql = IF(
    @fk_exists = 0,
    'ALTER TABLE tasks ADD CONSTRAINT fk_tasks_user
     FOREIGN KEY (user_id) REFERENCES users(id)
     ON DELETE CASCADE',
    'SELECT 1'
);

PREPARE migration_stmt FROM @sql;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;