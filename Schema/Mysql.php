<?php
namespace Kanboard\Plugin\Sprout\Schema;

const VERSION = 2;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS sprout_gardens (
        project_id INTEGER NOT NULL PRIMARY KEY,
        zone VARCHAR(64) NOT NULL,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sprout_plants (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INTEGER NOT NULL,
        name VARCHAR(100) NOT NULL,
        room VARCHAR(60) NOT NULL,
        water_every INTEGER NOT NULL,
        feed_every INTEGER NULL,
        carer_id INTEGER NULL,
        notes TEXT NOT NULL,
        created_day CHAR(10) NOT NULL,
        created_by INTEGER NULL,
        archived INTEGER NOT NULL DEFAULT 0,
        form_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        created_at BIGINT NOT NULL,
        UNIQUE (project_id, form_key),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY (carer_id) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (!has_index($pdo, 'sprout_plants', 'sprout_plant_list')) {
        $pdo->exec('CREATE INDEX sprout_plant_list ON sprout_plants (project_id, archived)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS sprout_care (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        plant_id INTEGER NOT NULL,
        kind VARCHAR(5) NOT NULL,
        care_day CHAR(10) NOT NULL,
        user_id INTEGER NULL,
        created_at BIGINT NOT NULL,
        UNIQUE (plant_id, kind, care_day),
        FOREIGN KEY (plant_id) REFERENCES sprout_plants(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (!has_index($pdo, 'sprout_care', 'sprout_care_user')) {
        $pdo->exec('CREATE INDEX sprout_care_user ON sprout_care (user_id)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS sprout_handoffs (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INTEGER NOT NULL,
        from_id INTEGER NOT NULL,
        to_id INTEGER NOT NULL,
        starts_day CHAR(10) NOT NULL,
        ends_day CHAR(10) NOT NULL,
        shared INTEGER NOT NULL DEFAULT 0,
        note TEXT NOT NULL,
        status VARCHAR(10) NOT NULL,
        want_task INTEGER NOT NULL DEFAULT 0,
        task_id INTEGER NULL,
        task_ref VARCHAR(64) NULL,
        form_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        created_at BIGINT NOT NULL,
        UNIQUE (project_id, form_key),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY (from_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (to_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (!has_index($pdo, 'sprout_handoffs', 'sprout_handoff_list')) {
        $pdo->exec('CREATE INDEX sprout_handoff_list ON sprout_handoffs (project_id, status, ends_day)');
    }
    if (!has_index($pdo, 'sprout_handoffs', 'sprout_handoff_to')) {
        $pdo->exec('CREATE INDEX sprout_handoff_to ON sprout_handoffs (to_id)');
    }
}

/** The garden day feeding was turned on: the feed schedule counts from it. Existing schedules count from the plant's first day. */
function version_2(\PDO $pdo): void
{
    if (!has_column($pdo, 'sprout_plants', 'feed_from')) {
        $pdo->exec('ALTER TABLE sprout_plants ADD COLUMN feed_from CHAR(10) NULL');
        $pdo->exec('UPDATE sprout_plants SET feed_from=created_day WHERE feed_every IS NOT NULL');
    }
}

function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}

function has_index($pdo, string $table, string $index): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);

    return $st->fetchColumn() !== false;
}
