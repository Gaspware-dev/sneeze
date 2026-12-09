<?php

declare(strict_types=1);

// Route table: parameter extraction, 405 with Allow, 404 fall-through, and the shape of the real table.

// --- Route patterns ---
$rtOk = static fn () => null;
$rtRoute = new Route('GET', '/api/pages/{id:int}/revisions/{rev:int}', 'auth', Closure::fromCallable($rtOk), 'Test');
expect('route extracts typed params', $rtRoute->match('/api/pages/12/revisions/7'), ['id' => 12, 'rev' => 7]);
expect('route int param rejects text', $rtRoute->match('/api/pages/abc/revisions/7'), null);
expect('route needs the whole path', $rtRoute->match('/api/pages/12/revisions/7/x'), null);
expect('route literal dots are literal', (new Route('GET', '/a.b', 'auth', Closure::fromCallable($rtOk)))->match('/aXb'), null);
expect('route slug param', (new Route('POST', '/p/{id:slug}/on', 'auth', Closure::fromCallable($rtOk)))->match('/p/my-plugin/on'), ['id' => 'my-plugin']);
expect('route file param', (new Route('GET', '/f/{file:file}', 'auth', Closure::fromCallable($rtOk)))->match('/f/a-1.zip'), ['file' => 'a-1.zip']);
expect('route rest param keeps slashes', (new Route('*', '/x/{rest:rest}', 'open', Closure::fromCallable($rtOk)))->match('/x/a/b'), ['rest' => 'a/b']);
expect('route phases', [
    (new Route('GET', '/a', 'public', Closure::fromCallable($rtOk)))->phase(),
    (new Route('GET', '/a', 'setup:skip', Closure::fromCallable($rtOk)))->phase(),
    (new Route('GET', '/a', 'open', Closure::fromCallable($rtOk)))->phase(),
    (new Route('GET', '/a', 'admin+csrf', Closure::fromCallable($rtOk)))->phase(),
], ['pre', 'pre', 'open', 'auth']);

// --- Dispatch on a private router ---
$rtSeen = [];
$rt = new Router();
$rt->add('GET', '/t/{id:int}', 'auth', static function (array $p) use (&$rtSeen): void { $rtSeen[] = 'get' . $p['id']; });
$rt->add('PUT', '/t/{id:int}', 'auth', static function (array $p) use (&$rtSeen): void { $rtSeen[] = 'put' . $p['id']; });
$rt->add('GET', '/t/first', 'auth', static function () use (&$rtSeen): void { $rtSeen[] = 'first'; });
$rt->add('*', '/t/{id:int}', 'auth', static function () use (&$rtSeen): void { $rtSeen[] = 'any'; });
$rt->dispatch('GET', '/t/5', 'auth');
expect('dispatch passes params and falls through a handler that returns', $rtSeen, ['get5', 'any']);
$rtSeen = [];
$rt->dispatch('GET', '/t/first', 'auth');
expect('dispatch matches literal routes by order', $rtSeen, ['first']);
$rtSeen = [];
$rt->dispatch('GET', '/t/zzz', 'auth');
expect('dispatch ignores unmatched paths', $rtSeen, []);
$rt->dispatch('GET', '/t/5', 'open');
expect('dispatch only serves its own phase', $rtSeen, []);
expect('allowed lists the methods of a path', $rt->allowed('/t/5'), ['GET', 'PUT']);
expect('allowed is empty for an unknown path', $rt->allowed('/nope'), []);

$rtBefore = Response::$throw;
Response::$throw = true;
$rtFail = static function (Router $router, string $uri): array {
    try {
        $router->fail($uri);
    } catch (RuntimeException $e) {
        return [$e->getCode(), $e->getMessage()];
    }
    return [0, ''];
};
expect('wrong method on a known path is 405', $rtFail($rt, '/t/5'), [405, 'Method not allowed']);
expect('unknown path is 404', $rtFail($rt, '/nope'), [404, 'Not found']);
Response::$throw = $rtBefore;

// --- The real table ---
$rtAll = Router::all();
expect('route table is not empty', count($rtAll) > 150, true);
$rtKeys = [];
$rtMissing = [];
foreach ($rtAll as $rtEntry) {
    $rtKeys[] = $rtEntry['method'] . ' ' . $rtEntry['path'] . ' ' . $rtEntry['access'];
    if ($rtEntry['access'] === '' || $rtEntry['owner'] === '') {
        $rtMissing[] = $rtEntry['method'] . ' ' . $rtEntry['path'];
    }
}
expect('no duplicate method/path/access routes', count($rtKeys) - count(array_unique($rtKeys)), 0);
expect('every route has an access level and an owner', $rtMissing, []);
$rtTokens = [];
foreach ($rtAll as $rtEntry) {
    foreach (explode('+', $rtEntry['access']) as $tok) {
        $rtTokens[preg_replace('/^perm:.*/', 'perm', $tok)] = true;
    }
}
expect('access tokens are all known', array_diff(array_keys($rtTokens), ['public', 'setup', 'setup:skip', 'open', 'auth', 'csrf', 'admin', 'perm']), []);
$rtPairs = [];
foreach ($rtAll as $rtEntry) {
    if (in_array($rtEntry['access'], ['public', 'setup', 'setup:skip', 'open'], true) || $rtEntry['method'] === '*') {
        continue;
    }
    $rtPairs[] = $rtEntry['method'] . ' ' . $rtEntry['path'];
}
expect('authenticated routes have unique method/path pairs', count($rtPairs) - count(array_unique($rtPairs)), 0);
expect('every group registers routes', array_values(array_diff(Router::GROUPS, array_unique(array_column($rtAll, 'owner')))), []);

// --- Through Api::handle ---
$_SESSION = [];
expect('unauthenticated api call is 401 before routing', apiError('GET', '/api/pages')[0], 401);
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::createUser('rt-admin', 'rt-admin-pass', 'admin');
Auth::login('rt-admin', 'rt-admin-pass');
expect('known path with the wrong method is 405', apiError('DELETE', '/api/tokens'), [405, 'Method not allowed']);
expect('unknown api path is 404', apiError('GET', '/api/no-such-route'), [404, 'Not found']);
expect('a param route rejects a non-numeric id with 404', apiError('GET', '/api/pages/abc')[0], 404);
expect('csrf is enforced by the route access', apiError('POST', '/api/pages'), [403, 'Invalid CSRF token']);
$_SESSION = [];
