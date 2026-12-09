<?php

declare(strict_types=1);

/**
 * Sneeze on the command line, for cron jobs, deploy scripts and servers without a browser.
 *
 *   php cli.php help
 *
 * Exit codes: 0 done, 1 the command failed, 2 the command line is wrong.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$installDir = getenv('SNEEZE_INSTALL_DIR') ?: __DIR__;
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

const CLI_HELP = <<<'TXT'
Sneeze command line

  php cli.php <command> [options]

Commands
  status                          Version, pages, users, last cron run and the health summary
  health                          Every system check; exits 1 when one fails
  publish --all                   Publish every page (and run automatic deploys)
  publish <slug> [<slug>...]      Publish those pages
  backup [file]                   Write a site backup zip (default: data/site-backups/)
  deploy [target-id] [--full]     Push the published site to the deploy targets
  cron                            Run scheduled publishing, backups and plugin jobs (same as cron.php)
  users                           List users
  user:add <name> [--role=editor|admin] [--email=address]
                                  Add a user. The password comes from the SNEEZE_PASSWORD
                                  environment variable, --password-stdin, or a hidden prompt
  user:password <name>            Set a user's password (same ways to give it). Signs them out everywhere
  user:reset-link <name>          Print a one-hour link to choose a new password
  trash:empty                     Delete everything in the trash for good
  routes                          List every studio API route with its method, access rule and owner
  help                            This text

TXT;

/** @return array{0: list<string>, 1: array<string, string|true>} */
function cliArgs(array $argv): array
{
    $words = [];
    $flags = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $parts = explode('=', substr($arg, 2), 2);
            $flags[$parts[0]] = $parts[1] ?? true;
        } else {
            $words[] = $arg;
        }
    }
    return [$words, $flags];
}

function cliOut(string $line = ''): void
{
    fwrite(STDOUT, $line . "\n");
}

function cliFail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

function cliPassword(array $flags): string
{
    $env = getenv('SNEEZE_PASSWORD');
    if ($env !== false && $env !== '') {
        return $env;
    }
    if (isset($flags['password-stdin'])) {
        return rtrim((string) fgets(STDIN), "\r\n");
    }
    if (!function_exists('posix_isatty') || !posix_isatty(STDIN)) {
        cliFail('Give the password in SNEEZE_PASSWORD or with --password-stdin (it is not accepted as an argument, so it stays out of shell history and process lists).', 2);
    }
    fwrite(STDERR, 'Password: ');
    shell_exec('stty -echo');
    $first = rtrim((string) fgets(STDIN), "\r\n");
    fwrite(STDERR, "\nRepeat: ");
    $second = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDERR, "\n");
    if ($first !== $second) {
        cliFail('The passwords do not match.');
    }
    return $first;
}

[$words, $flags] = cliArgs($argv);
$command = $words[0] ?? 'help';
if (in_array($command, ['help', '--help', '-h'], true) || isset($flags['help'])) {
    echo CLI_HELP;
    exit(0);
}
$known = ['status', 'health', 'publish', 'backup', 'deploy', 'cron', 'users', 'user:add', 'user:password', 'user:reset-link', 'trash:empty', 'routes'];
if (!in_array($command, $known, true)) {
    cliFail("Unknown command \"{$command}\". Try: php cli.php help", 2);
}

if ($command === 'routes') {
    foreach (Router::all() as $route) {
        cliOut(sprintf('%-7s %-52s %-24s %s', $route['method'], $route['path'], $route['access'], $route['owner']));
    }
    exit(0);
}

Config::init($installDir);
if (!Config::isSetupComplete()) {
    cliFail('Sneeze is not set up yet. Open the studio in a browser first.');
}
Response::$throw = true;
Database::connect(Config::dataDir());
Plugins::boot();

try {
    switch ($command) {
        case 'status':
            $pdo = Database::pdo();
            $counts = $pdo->query("SELECT COUNT(*) AS pages, SUM(status = 'published') AS published, SUM(archived_at IS NOT NULL) AS archived FROM pages WHERE kind = 'page'")->fetch();
            $sched = Scheduler::status();
            cliOut('Sneeze ' . Version::current() . ' on PHP ' . PHP_VERSION);
            cliOut('Site folder: ' . Config::siteRoot());
            cliOut(sprintf('Pages: %d (%d published, %d archived)', $counts['pages'], $counts['published'], $counts['archived']));
            cliOut('Users: ' . Auth::userCount());
            cliOut('Last cron run: ' . ($sched['last_cron_run'] ?? 'never'));
            cliOut('Health: ' . SystemHealth::report()['status']);
            break;

        case 'health':
            $report = SystemHealth::report();
            foreach ($report['checks'] as $c) {
                cliOut(sprintf('%-5s %-34s %s', strtoupper($c['status']), $c['label'], $c['detail']));
                if ($c['status'] !== 'ok' && $c['fix'] !== '') {
                    cliOut('      ' . $c['fix']);
                }
            }
            exit($report['status'] === 'fail' ? 1 : 0);

        case 'publish':
            $publisher = new Publisher();
            if (isset($flags['all'])) {
                $result = $publisher->publishAll(null);
                cliOut('Published ' . count($result['pages'] ?? []) . ' pages.');
                break;
            }
            $slugs = array_slice($words, 1);
            if ($slugs === []) {
                cliFail('Say which pages: publish --all, or publish <slug>...', 2);
            }
            $ids = [];
            foreach ($slugs as $slug) {
                $stmt = Database::pdo()->prepare("SELECT id FROM pages WHERE slug = ? AND kind = 'page'");
                $stmt->execute([$slug]);
                $id = $stmt->fetchColumn();
                if (!$id) {
                    cliFail("No page with the address \"{$slug}\".");
                }
                $ids[] = (int) $id;
            }
            foreach ($ids as $i => $id) {
                $publisher->publishPage($id, null);
                cliOut('Published ' . $slugs[$i]);
            }
            break;

        case 'backup':
            $zip = SiteBackup::create();
            $dest = $words[1] ?? (Config::dataDir() . '/site-backups/' . SiteBackup::downloadName());
            if (!is_dir(dirname($dest))) {
                @mkdir(dirname($dest), 0750, true);
            }
            if (!@rename($zip, $dest) && !(@copy($zip, $dest) && @unlink($zip))) {
                @unlink($zip);
                cliFail('Could not write ' . $dest);
            }
            cliOut($dest);
            break;

        case 'deploy':
            $target = isset($words[1]) ? (int) $words[1] : null;
            $runs = Deployer::run($target, 'cli', null, isset($flags['full']));
            if ($runs === []) {
                cliOut('No deploy targets are switched on.');
            }
            $bad = false;
            foreach ($runs as $r) {
                cliOut(($r['name'] ?? 'target') . ': ' . ($r['status'] ?? '') . ' ' . ($r['message'] ?? ''));
                $bad = $bad || ($r['status'] ?? '') === 'failed';
            }
            exit($bad ? 1 : 0);

        case 'cron':
            $result = Scheduler::run('cli');
            cliOut(json_encode($result, JSON_UNESCAPED_SLASHES));
            exit($result['errors'] === [] ? 0 : 1);

        case 'users':
            foreach (Database::pdo()->query('SELECT username, role, email, created_at FROM users ORDER BY username')->fetchAll() as $u) {
                cliOut(sprintf('%-24s %-7s %-30s %s', $u['username'], $u['role'], $u['email'], $u['created_at']));
            }
            break;

        case 'user:add':
            $name = $words[1] ?? cliFail('Usage: user:add <name> [--role=editor|admin] [--email=address]', 2);
            $user = Auth::createUser($name, cliPassword($flags), is_string($flags['role'] ?? null) ? $flags['role'] : 'editor');
            if (is_string($flags['email'] ?? null)) {
                Auth::setEmail((int) $user['id'], $flags['email']);
            }
            cliOut("Added {$user['username']} ({$user['role']}).");
            break;

        case 'user:password':
        case 'user:reset-link':
            $name = $words[1] ?? cliFail("Usage: {$command} <name>", 2);
            $stmt = Database::pdo()->prepare('SELECT id, username FROM users WHERE username = ? COLLATE NOCASE');
            $stmt->execute([$name]);
            $row = $stmt->fetch();
            if (!$row) {
                cliFail("No user named \"{$name}\".");
            }
            if ($command === 'user:password') {
                Auth::completeReset((int) $row['id'], cliPassword($flags));
                cliOut("Password changed for {$row['username']}. They are signed out everywhere.");
                break;
            }
            $url = PasswordReset::generate(0, (int) $row['id'])['url'];
            cliOut($url);
            if (!str_starts_with($url, 'http')) {
                fwrite(STDERR, "No studio address is recorded yet (an admin has not signed in), so this is only the path.\n");
            }
            break;

        case 'trash:empty':
            cliOut('Removed ' . Trash::empty() . ' items.');
            break;
    }
} catch (Throwable $e) {
    cliFail('Error: ' . $e->getMessage());
}
