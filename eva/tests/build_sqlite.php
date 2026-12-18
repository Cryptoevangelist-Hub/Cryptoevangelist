<?php
/**
 * Builds a SQLite copy of the knowledge database from database/seed.sql, for tests only.
 * (SQLite has no FULLTEXT, so this exercises the LIKE-scoring retrieval path.)
 * Usage: php tests/build_sqlite.php /path/to/test.db
 */
declare(strict_types=1);

$target = $argv[1] ?? (sys_get_temp_dir() . '/eva-test.db');
@unlink($target);
$pdo = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pdo->exec(<<<SQL
CREATE TABLE knowledge_base (id INTEGER PRIMARY KEY AUTOINCREMENT, category TEXT NOT NULL, title TEXT NOT NULL UNIQUE,
  content TEXT NOT NULL, keywords TEXT NOT NULL DEFAULT '', is_pinned INTEGER NOT NULL DEFAULT 0,
  status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE courses (id INTEGER PRIMARY KEY AUTOINCREMENT, course_name TEXT NOT NULL, url TEXT NOT NULL, description TEXT NOT NULL,
  keywords TEXT NOT NULL DEFAULT '', sort_order INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE faqs (id INTEGER PRIMARY KEY AUTOINCREMENT, question TEXT NOT NULL UNIQUE, answer TEXT NOT NULL,
  keywords TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
SQL);

$seed = file_get_contents(__DIR__ . '/../database/seed.sql');
$seed = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $seed);
$seed = preg_replace('/^SET NAMES.*$/m', '', $seed);
$pdo->exec($seed);

foreach (['knowledge_base', 'courses', 'faqs'] as $t) {
    echo $t, ': ', $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(), " rows\n";
}
echo "built $target\n";
