<?php

declare(strict_types=1);

/**
 * One API route: HTTP method ('*' for any), a path pattern, an access requirement and a handler.
 *
 * Path parameters are written {name} or {name:type}. Types: int (digits, cast to int), slug (a plugin id),
 * file (a file name made of letters, digits, dots and dashes), any (one segment, the default), rest (the
 * remainder of the path, slashes included).
 *
 * Access is one or more tokens joined with "+", applied left to right before the handler runs:
 *   public       no sign-in, any time (login, password reset)
 *   setup        only while setup is incomplete, otherwise 403 "Setup already complete"
 *   setup:skip   like setup, but once setup is complete the route does not exist (falls through)
 *   open         no sign-in, but only after setup (public form submits, signed links)
 *   auth         a signed-in user (the default for everything else; the handler may add finer checks)
 *   csrf         the CSRF token must be valid (bearer tokens are exempt, see Auth::verifyCsrf)
 *   admin        the admin role
 *   perm:NAME    the named user permission
 */
final class Route
{
    private const TYPES = [
        'int' => '\d+',
        'slug' => '[a-z][a-z0-9-]{0,40}',
        'file' => '[A-Za-z0-9.-]+',
        'any' => '[^/]+',
        'rest' => '[\s\S]*',
    ];

    public readonly string $regex;
    /** @var array<string, string> parameter name => type */
    public readonly array $params;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $access,
        public readonly Closure $handler,
        public readonly string $owner = '',
    ) {
        $regex = '';
        $params = [];
        foreach (preg_split('/(\{\w+(?::\w+)?\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^\{(\w+)(?::(\w+))?\}$/', $part, $m) !== 1) {
                $regex .= preg_quote($part, '#');
                continue;
            }
            $type = ($m[2] ?? '') !== '' ? $m[2] : 'any';
            if (!isset(self::TYPES[$type])) {
                throw new LogicException("Unknown route parameter type '{$type}' in {$path}");
            }
            $regex .= '(?P<' . $m[1] . '>' . self::TYPES[$type] . ')';
            $params[$m[1]] = $type;
        }
        $this->regex = '#^' . $regex . '\z#';
        $this->params = $params;
    }

    /** The parameters for a matching path (ints cast), or null when the path does not match. */
    public function match(string $uri): ?array
    {
        if (preg_match($this->regex, $uri, $m) !== 1) {
            return null;
        }
        $out = [];
        foreach ($this->params as $name => $type) {
            $out[$name] = $type === 'int' ? (int) $m[$name] : $m[$name];
        }
        return $out;
    }

    public function allowsMethod(string $method): bool
    {
        return $this->method === '*' || $this->method === $method;
    }

    /** Which stage of Api::handle() serves this route: pre (before the setup check), open (after it, no sign-in) or auth. */
    public function phase(): string
    {
        $first = explode('+', $this->access)[0];
        return match (true) {
            $first === 'public' || str_starts_with($first, 'setup') => 'pre',
            $first === 'open' => 'open',
            default => 'auth',
        };
    }

    /** Run the access checks in order. Each one answers the request itself when it fails. */
    public function enforce(): void
    {
        foreach (explode('+', $this->access) as $token) {
            if ($token === 'csrf') {
                Auth::verifyCsrf();
            } elseif ($token === 'admin') {
                Auth::requireAdmin();
            } elseif (str_starts_with($token, 'perm:')) {
                Auth::requirePermission(substr($token, 5));
            } elseif ($token === 'setup') {
                if (Config::isSetupComplete()) {
                    Response::error('Setup already complete', 403);
                }
            }
        }
    }
}
