<?php

use Luany\Database\Migration\Migration;

return new class extends Migration {
    public function up(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
    }

    public function down(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE notes');
    }
};
