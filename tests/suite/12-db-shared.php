<?php

declare(strict_types=1);

// Database::db() over the shared connection (runs after setup has connected it).

expect('Database::db wraps the shared connection', Database::db()->pdo(), Database::pdo());
expect('Database::db is shared', Database::db(), Database::db());
expect('shared database untouched by the injected-Db test', (int) Database::db()->value("SELECT COUNT(*) FROM templates WHERE slug = 'alpha'"), 0);
expect('repository falls back to the shared Db after reset', is_array(TemplateRepository::all()), true);
