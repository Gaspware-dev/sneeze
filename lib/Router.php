<?php

declare(strict_types=1);

/**
 * The studio API's route table. Each Api* class registers its routes in routes(Router $r); Api::handle()
 * asks the router to serve them in three stages (see Route::phase()).
 *
 * A handler that returns without answering (every Response call exits) lets matching carry on with the next
 * route, as the old if-chains did. When nothing answered, a path that exists for other methods gives 405
 * with an Allow header, anything else 404.
 */
final class Router
{
    /** Route groups in matching order: the first matching route wins. */
    public const GROUPS = [
        'Api', 'ApiAccount', 'ApiForms', 'ApiPlugins', 'ApiPages', 'ApiDesign', 'ApiMedia', 'ApiUsers',
        'ApiServer', 'ApiDeploy', 'ApiSettings',
    ];

    private static ?self $shared = null;

    /** @var list<Route> */
    private array $routes = [];
    private string $owner = '';

    public static function shared(): self
    {
        if (self::$shared === null) {
            $router = new self();
            foreach (self::GROUPS as $class) {
                $router->owner = $class;
                $class::routes($router);
            }
            $router->owner = '';
            self::$shared = $router;
        }
        return self::$shared;
    }

    /**
     * @param string|list<string> $methods one method, '*' for any, or several
     * @param callable(array<string, int|string>, array<string, mixed>): void $handler
     */
    public function add(string|array $methods, string $path, string $access, callable $handler): void
    {
        foreach ((array) $methods as $method) {
            $this->routes[] = new Route($method, $path, $access, Closure::fromCallable($handler), $this->owner);
        }
    }

    /** Serve the first answering route of a stage. Returns when none answered. */
    public function dispatch(string $method, string $uri, string $phase, array $user = []): void
    {
        foreach ($this->routes as $route) {
            if ($route->phase() !== $phase || !$route->allowsMethod($method)) {
                continue;
            }
            $params = $route->match($uri);
            if ($params === null) {
                continue;
            }
            if ($route->access === 'setup:skip' && Config::isSetupComplete()) {
                continue;
            }
            $route->enforce();
            ($route->handler)($params, $user, $method, $uri);
        }
    }

    /** Methods that exist for a path, for the Allow header. @return list<string> */
    public function allowed(string $uri): array
    {
        $methods = [];
        foreach ($this->routes as $route) {
            if ($route->method !== '*' && $route->match($uri) !== null) {
                $methods[$route->method] = true;
            }
        }
        return array_keys($methods);
    }

    /** Nothing answered: 405 when the path exists for another method, else 404. */
    public function fail(string $uri): void
    {
        $allow = $this->allowed($uri);
        if ($allow !== []) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $allow));
            }
            Response::error('Method not allowed', 405);
        }
        Response::error('Not found', 404);
    }

    /**
     * Every route, for docs and tooling.
     *
     * @return list<array{method: string, path: string, access: string, owner: string}>
     */
    public static function all(): array
    {
        return array_map(
            static fn (Route $r): array => ['method' => $r->method, 'path' => $r->path, 'access' => $r->access, 'owner' => $r->owner],
            self::shared()->routes
        );
    }
}
