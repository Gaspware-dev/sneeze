<?php

declare(strict_types=1);

// Db helpers against an in-memory SQLite, and a repository running over an injected Db.

$dbPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbPdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT UNIQUE, n INTEGER DEFAULT 0)');
$dbh = new Db($dbPdo);

expect('Db::pdo returns the wrapped PDO', $dbh->pdo(), $dbPdo);
expect('insert returns the new id', $dbh->insert('INSERT INTO t (name, n) VALUES (?, ?)', ['a', 1]), 1);
expect('insert ids increase', $dbh->insert('INSERT INTO t (name, n) VALUES (?, ?)', ['b', 2]), 2);
expect('one returns a row', $dbh->one('SELECT * FROM t WHERE id = ?', [2]), ['id' => 2, 'name' => 'b', 'n' => 2]);
expect('one returns null when missing', $dbh->one('SELECT * FROM t WHERE id = ?', [99]), null);
expect('all returns rows in order', array_column($dbh->all('SELECT name FROM t ORDER BY id'), 'name'), ['a', 'b']);
expect('all returns [] when empty', $dbh->all('SELECT * FROM t WHERE id > 100'), []);
expect('value returns the first column', (int) $dbh->value('SELECT COUNT(*) FROM t'), 2);
expect('value returns null when no row', $dbh->value('SELECT n FROM t WHERE id = 99'), null);
expect('run returns the affected rows', $dbh->run('UPDATE t SET n = n + 10'), 2);
expect('run with params', $dbh->run('DELETE FROM t WHERE name = ?', ['a']), 1);

expect('transaction returns the callback result', $dbh->transaction(static fn (Db $d) => $d->insert('INSERT INTO t (name) VALUES (?)', ['c'])), 3);
$dbThrown = false;
try {
    $dbh->transaction(static function (Db $d): void {
        $d->run('INSERT INTO t (name) VALUES (?)', ['d']);
        throw new RuntimeException('boom');
    });
} catch (RuntimeException) {
    $dbThrown = true;
}
expect('transaction rethrows', $dbThrown, true);
expect('transaction rolls back on exception', $dbh->value('SELECT COUNT(*) FROM t WHERE name = ?', ['d']) === 0 || (int) $dbh->value('SELECT COUNT(*) FROM t WHERE name = ?', ['d']) === 0, true);
expect('no transaction left open', $dbPdo->inTransaction(), false);
$dbh->transaction(static function (Db $d): void {
    $d->transaction(static fn (Db $x) => $x->run('INSERT INTO t (name) VALUES (?)', ['e']));
});
expect('nested transaction joins the outer one', (int) $dbh->value('SELECT COUNT(*) FROM t WHERE name = ?', ['e']), 1);

// TemplateRepository over an injected in-memory Db.
$dbPdo->exec('CREATE TABLE templates (id INTEGER PRIMARY KEY, name TEXT, slug TEXT UNIQUE, html TEXT, css TEXT, js TEXT, updated_at TEXT)');
$dbPdo->exec('CREATE TABLE pages (id INTEGER PRIMARY KEY, slug TEXT, template_id INTEGER)');
TemplateRepository::useDb($dbh);
try {
    $dbTpl = TemplateRepository::save(['name' => 'Alpha', 'html' => '<p>x</p>']);
    expect('injected Db: save and get', [$dbTpl['name'], $dbTpl['slug'], $dbTpl['html']], ['Alpha', 'alpha', '<p>x</p>']);
    expect('injected Db: all', count(TemplateRepository::all()), 1);
    $dbDup = TemplateRepository::duplicate((int) $dbTpl['id']);
    expect('injected Db: duplicate gets a free slug', $dbDup['slug'], 'alpha-copy');
    expect('injected Db: uniqueSlug counts up', TemplateRepository::uniqueSlug('templates', 'alpha'), 'alpha-2');
    TemplateRepository::delete((int) $dbDup['id']);
    expect('injected Db: delete', count(TemplateRepository::all()), 1);
} finally {
    TemplateRepository::useDb(null);
}
