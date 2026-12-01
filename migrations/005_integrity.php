<?php

declare(strict_types=1);

use App\Installer\Migrator;

return [
    'version' => 5,
    'description' => 'Account throttling and database integrity',
    'up' => static function (PDO $pdo, Migrator $m): void {
        $pdo->exec("ALTER TABLE auth_attempts MODIFY kind ENUM('login', 'reset', 'verify', 'register', 'settings') NOT NULL");
        if (!$m->indexExists('settings', 'uq_settings_name')) {
            $pdo->exec('DELETE older FROM settings older INNER JOIN settings newer
                ON older.name = newer.name AND older.id < newer.id');
            $pdo->exec('ALTER TABLE settings MODIFY name VARCHAR(190) NOT NULL, ADD UNIQUE KEY uq_settings_name (name)');
        }
        foreach (['verification_token', 'reset_token', 'new_email_token'] as $column) {
            if (!$m->indexExists('users', 'idx_' . $column)) {
                $pdo->exec("CREATE INDEX idx_{$column} ON users ({$column})");
            }
        }
        if (!$m->indexExists('tasks', 'idx_due_reminders')) {
            $pdo->exec('CREATE INDEX idx_due_reminders ON tasks (completed, reminder_sent, due_date)');
        }
    },
];
