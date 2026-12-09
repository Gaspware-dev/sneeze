<?php

declare(strict_types=1);

// Suite file (lines 6455-6675 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Plugin data store
$dPlug = PluginApi::forPlugin(['id' => 'store-p', 'name' => 'S', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$dCols = $dPlug->schema('subscribers', ['email' => 'text unique', 'status' => 'text index default pending', 'plan' => 'int default 0', 'score' => 'real', 'verified' => 'bool', 'seen_at' => 'datetime index', 'prefs' => 'json'], ['indexes' => [['status', 'seen_at']]]);
expect('schema returns the columns with the kept ones', array_keys($dCols), ['id', 'created_at', 'updated_at', 'email', 'status', 'plan', 'score', 'verified', 'seen_at', 'prefs']);
expect('schema keeps logical column types', [$dCols['verified']['type'], $dCols['seen_at']['type'], $dCols['prefs']['type'], $dCols['score']['type']], ['bool', 'datetime', 'json', 'real']);
expect('table is named after the plugin', $dPlug->tables(), ['subscribers']);
expect('schema is idempotent', array_keys($dPlug->schema('subscribers', ['email' => 'text unique', 'status' => 'text index default pending'])), array_keys($dCols));
$dCols2 = $dPlug->schema('subscribers', ['source' => 'text']);
expect('schema adds a column later', isset($dCols2['source']), true);
$subs = $dPlug->table('subscribers');
$dId = $subs->insert(['email' => 'a@example.com', 'verified' => true, 'prefs' => ['weekly' => true, 'tags' => ['x', 'y']], 'seen_at' => '2026-01-02 03:04:05', 'score' => 1.5]);
$dRow = $subs->find($dId);
expect('rows come back typed', [$dRow['id'], $dRow['email'], $dRow['verified'], $dRow['prefs'], $dRow['seen_at'], $dRow['score'], $dRow['plan'], $dRow['status']], [$dId, 'a@example.com', true, ['weekly' => true, 'tags' => ['x', 'y']], '2026-01-02 03:04:05', 1.5, 0, 'pending']);
expect('created_at is kept by Sneeze', preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $dRow['created_at']), 1);
$ids = $subs->insertMany([['email' => 'b@example.com', 'status' => 'confirmed', 'plan' => 2], ['email' => 'c@example.com', 'status' => 'confirmed', 'plan' => 1], ['email' => 'd@example.com', 'status' => 'bounced']]);
expect('insertMany returns ids', count($ids), 3);
expect('where equality', array_column($subs->where(['status' => 'confirmed'])->orderBy('email')->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where operators', array_column($subs->where(['plan >=' => 1])->orderBy('plan', 'desc')->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where in list', array_column($subs->where(['status' => ['bounced', 'pending']])->orderBy('email')->get(), 'email'), ['a@example.com', 'd@example.com']);
expect('where not in list', array_column($subs->where(['status !=' => ['bounced', 'pending']])->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where like', array_column($subs->where(['email like' => 'b@%'])->get(), 'email'), ['b@example.com']);
expect('where null', array_column($subs->where(['seen_at' => null])->orderBy('email')->get(), 'email'), ['b@example.com', 'c@example.com', 'd@example.com']);
expect('where not null', array_column($subs->where(['seen_at !=' => null])->get(), 'email'), ['a@example.com']);
expect('where datetime accepts other formats', array_column($subs->where(['seen_at' => '2026-01-02T03:04:05Z'])->get(), 'email'), ['a@example.com']);
expect('empty list matches nothing', $subs->where(['status' => []])->count(), 0);
expect('where calls combine', array_column($subs->where(['status' => 'confirmed'])->where(['plan' => 2])->get(), 'email'), ['b@example.com']);
expect('count', [$subs->count(), $subs->where(['status' => 'confirmed'])->count()], [4, 2]);
expect('limit and offset page through rows', [array_column($subs->orderBy('email')->limit(2)->get(), 'email'), array_column($subs->orderBy('email')->limit(2)->offset(2)->get(), 'email')], [['a@example.com', 'b@example.com'], ['c@example.com', 'd@example.com']]);
expect('first on no match is null', $subs->where(['email' => 'zzz'])->first(), null);
expect('query objects are not changed by where()', $subs->count(), 4);
expect('update by where', $subs->where(['email' => 'a@example.com'])->update(['status' => 'confirmed', 'prefs' => ['weekly' => false]]), 1);
expect('update stores the change', [$subs->find($dId)['status'], $subs->find($dId)['prefs']], ['confirmed', ['weekly' => false]]);
expect('increment is atomic arithmetic', [$subs->where(['id' => $dId])->increment('plan', 5), $subs->where(['id' => $dId])->increment('plan'), $subs->find($dId)['plan']], [1, 1, 6]);
expect('upsert inserts then updates', [$subs->upsert(['email' => 'e@example.com', 'plan' => 1], 'email') > 0, $subs->upsert(['email' => 'e@example.com', 'plan' => 9], 'email') === $subs->where(['email' => 'e@example.com'])->first()['id'], $subs->where(['email' => 'e@example.com'])->first()['plan'], $subs->count()], [true, true, 9, 5]);
expect('delete by where', $subs->where(['email' => 'e@example.com'])->delete(), 1);
foreach ([
    'unique index is enforced' => [fn () => $subs->insert(['email' => 'a@example.com']), null],
    'unknown column on insert' => [fn () => $subs->insert(['nope' => 1]), 'Unknown column'],
    'unknown column in where' => [fn () => $subs->where(['nope' => 1]), 'Unknown column'],
    'unknown column in orderBy' => [fn () => $subs->orderBy('nope'), 'Unknown column'],
    'kept column on insert' => [fn () => $subs->insert(['id' => 99]), 'kept by Sneeze'],
    'update without where' => [fn () => $subs->update(['plan' => 1]), 'needs where'],
    'delete without where' => [fn () => $subs->delete(), 'needs where'],
    'increment without where' => [fn () => $subs->increment('plan'), 'needs where'],
    'increment on text' => [fn () => $subs->where(['id' => $dId])->increment('email'), 'not a number'],
    'text column takes no array' => [fn () => $subs->insert(['email' => ['x']]), 'text column'],
    'number column takes numbers' => [fn () => $subs->insert(['email' => 'n@example.com', 'plan' => 'many']), 'Expected a number'],
    'bad date' => [fn () => $subs->insert(['email' => 'o@example.com', 'seen_at' => 'someday']), 'Not a date'],
    'list with an operator' => [fn () => $subs->where(['plan >' => [1, 2]]), 'list can only'],
    'table must exist' => [fn () => $dPlug->table('missing'), 'does not exist'],
    'type cannot change' => [fn () => $dPlug->schema('subscribers', ['plan' => 'text']), 'already int'],
    'bad column type' => [fn () => $dPlug->schema('other', ['x' => 'blob']), 'type must be'],
    'reserved column' => [fn () => $dPlug->schema('other', ['created_at' => 'text']), 'kept by Sneeze'],
    'bad table name' => [fn () => $dPlug->schema('Bad Name', ['x' => 'text']), 'lowercase'],
    'sql in a name' => [fn () => $dPlug->schema('x', ['a"; DROP TABLE users; --' => 'text']), 'lowercase'],
    'unknown word' => [fn () => $dPlug->schema('other', ['x' => 'text primary']), 'unknown word'],
] as $label => [$call, $needle]) {
    try {
        $call();
        expect('store ' . $label, false, true);
    } catch (PluginException $e) {
        expect('store ' . $label, $needle === null || str_contains($e->getMessage(), $needle), true);
    } catch (PDOException $e) {
        expect('store ' . $label, $needle === null && str_contains($e->getMessage(), 'UNIQUE'), true);
    }
}
expect('a rejected insert left nothing behind', $subs->count(), 4);
expect('core tables are untouched', (int) Database::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0, true);
// transactions
try {
    $dPlug->transaction(function () use ($subs): void {
        $subs->insert(['email' => 'tx@example.com']);
        throw new RuntimeException('boom');
    });
} catch (RuntimeException) {
}
expect('transaction rolls back when the function throws', $subs->where(['email' => 'tx@example.com'])->count(), 0);
expect('transaction returns the result', $dPlug->transaction(fn () => $subs->insert(['email' => 'tx2@example.com']) > 0), true);
expect('nested transactions join the outer one', $dPlug->transaction(fn () => $dPlug->transaction(fn () => 7)), 7);
try {
    $dPlug->transaction(function () use ($dPlug, $subs): void {
        $dPlug->transaction(fn () => $subs->insert(['email' => 'tx3@example.com']));
        throw new RuntimeException('late');
    });
} catch (RuntimeException) {
}
expect('an inner commit is undone when the outer fails', $subs->where(['email' => 'tx3@example.com'])->count(), 0);
// isolation and capabilities
$dOther = PluginApi::forPlugin(['id' => 'store-q', 'name' => 'Q', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
expect('another plugin has no such table', $dOther->tables(), []);
try {
    $dOther->table('subscribers');
    expect('tables are private to their plugin', false, true);
} catch (PluginException) {
    expect('tables are private to their plugin', true, true);
}
$dOther->schema('subscribers', ['email' => 'text']);
$dOther->table('subscribers')->insert(['email' => 'q@example.com']);
expect('same table name in two plugins stays apart', [$subs->count(), $dOther->table('subscribers')->count()], [5, 1]);
$dReader = PluginApi::forPlugin(['id' => 'store-p', 'name' => 'S', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
expect('a reader can query', $dReader->table('subscribers')->count(), 5);
foreach ([
    'insert' => fn () => $dReader->table('subscribers')->insert(['email' => 'r@example.com']),
    'update' => fn () => $dReader->table('subscribers')->where(['id' => 1])->update(['plan' => 1]),
    'delete' => fn () => $dReader->table('subscribers')->where(['id' => 1])->delete(),
    'schema' => fn () => $dReader->schema('x', ['a' => 'text']),
    'drop' => fn () => $dReader->dropTable('subscribers'),
] as $label => $call) {
    try {
        $call();
        expect('read-only plugin cannot ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('read-only plugin cannot ' . $label, $e->getMessage(), 'capability site.write');
    }
}
// limits and drop
for ($i = 0; $i < PluginStore::MAX_TABLES; $i++) {
    try {
        $dOther->schema('t' . $i, ['a' => 'text']);
    } catch (PluginException $e) {
        expectContains('table limit', $e->getMessage(), 'at most');
        break;
    }
}
expect('table count is capped', count($dOther->tables()), PluginStore::MAX_TABLES);
$dPlug->dropTable('subscribers');
expect('dropTable removes the table', $dPlug->tables(), []);
expect('dropTable removes the type notes', (int) Database::pdo()->query("SELECT COUNT(*) FROM plugin_store_columns WHERE table_name = 'plug_store_p_subscribers'")->fetchColumn(), 0);
PluginStore::dropAll('store-q');
expect('dropAll removes every table of a plugin', [$dOther->tables(), PluginStore::existingTables('store-q')], [[], []]);
expect('a prefix match is not a substring match', PluginStore::existingTables('store'), []);

// Background jobs
$jobApi = PluginApi::forPlugin(['id' => 'jobber', 'version' => '1', 'capabilities' => []], $installDir);
$jobLog = [];
$jobApi->job('echo', static function (array $payload) use (&$jobLog): void { $jobLog[] = $payload['n']; });
$flakyCalls = 0;
$jobApi->job('flaky', static function () use (&$flakyCalls): void {
    $flakyCalls++;
    throw new RuntimeException('boom');
});
$jobOk = $jobApi->queue('echo', ['n' => 1]);
$jobApi->queue('echo', ['n' => 2]);
$jobLater = $jobApi->queue('echo', ['n' => 3], ['delay' => 3600]);
$jobFlaky = $jobApi->queue('flaky', [], ['max_attempts' => 2]);
$jobGone = $jobApi->queue('echo', ['n' => 4]);
expect('cancelJob cancels pending', $jobApi->cancelJob($jobGone), true);
$ranJobs = $jobApi->runJobs(5);
expect('jobs ran in order', $jobLog, [1, 2]);
expect('jobs report', $ranJobs, ['ran' => 2, 'failed' => 0, 'retried' => 1]);
expect('delayed job waits', $jobApi->jobs('pending', 10)[0]['id'] ?? null, $jobFlaky);
$byId = array_column($jobApi->jobs(null, 20), null, 'id');
expect('done job status', $byId[$jobOk]['status'], 'done');
expect('delayed job still pending', $byId[$jobLater]['status'], 'pending');
expect('flaky job rescheduled with error', [$byId[$jobFlaky]['status'], $byId[$jobFlaky]['attempts'], $byId[$jobFlaky]['last_error']], ['pending', 1, 'boom']);
Database::pdo()->prepare('UPDATE plugin_jobs SET run_at = 0 WHERE id = ?')->execute([$jobFlaky]);
expect('flaky job fails after max attempts', $jobApi->runJobs(5)['failed'], 1);
expect('flaky handler called twice', $flakyCalls, 2);
expect('failed job status', array_column($jobApi->jobs(null, 20), 'status', 'id')[$jobFlaky], 'failed');
expect('failed job raises an admin notification', array_column(array_filter(Notifications::forUser(['id' => $adminId, 'role' => 'admin'], 100)['notifications'], static fn (array $n): bool => $n['kind'] === 'job.failed'), 'source'), ['jobber']);
expect('cancelled job status', array_column($jobApi->jobs(null, 20), 'status', 'id')[$jobGone], 'cancelled');
expect('cancelJob refuses finished job', $jobApi->cancelJob($jobOk), false);
try {
    $jobApi->queue('Bad Name');
    expect('job name validated', false, true);
} catch (PluginException $e) {
    expect('job name validated', true, true);
}
$schedulerBefore = count($jobLog);
$jobApi->queue('echo', ['n' => 9]);
Scheduler::run('test');
expect('scheduler run executes jobs', array_slice($jobLog, $schedulerBefore), [9]);
PluginJobs::reset();
$orphan = $jobApi->queue('echo', ['n' => 10]);
expect('job without handler stays pending', [PluginJobs::runDue(2)['ran'], array_column($jobApi->jobs(null, 20), 'status', 'id')[$orphan]], [0, 'pending']);

// Usage metering
$jobApi->recordUsage('tokens', 120);
$jobApi->recordUsage('tokens', 30.5);
$jobApi->recordUsage('requests');
expect('usage totals', $jobApi->usage('month'), ['requests' => 1, 'tokens' => 150.5]);
expect('usage day', $jobApi->usage('day')['requests'], 1);
Database::pdo()->prepare("INSERT INTO plugin_usage (plugin_id, day, metric, amount) VALUES ('jobber', '2001-01-01', 'tokens', 1000)")->execute();
expect('usage month ignores old days', $jobApi->usage('month')['tokens'], 150.5);
expect('usage all includes old days', $jobApi->usage('all')['tokens'], 1150.5);
expect('usage is per plugin', $tApi->usage('all'), []);
try {
    $jobApi->recordUsage('tokens', -1);
    expect('usage rejects negative', false, true);
} catch (PluginException $e) {
    expect('usage rejects negative', true, true);
}

// License
$freeApi = PluginApi::forPlugin(['id' => 'freebie', 'version' => '1', 'capabilities' => []], $installDir);
expect('free plugin license', $freeApi->license(), ['valid' => true, 'plan' => 'free', 'expires' => null]);
$premApi = PluginApi::forPlugin(['id' => 'prem', 'version' => '1', 'premium' => true, 'capabilities' => []], $installDir);
expect('premium without verifier invalid', $premApi->license()['valid'], false);
$premApi->licenseVerifier(static fn (): array => ['valid' => true, 'plan' => 'pro', 'expires' => '2999-01-01']);
expect('premium verifier valid', $premApi->license(), ['valid' => true, 'plan' => 'pro', 'expires' => '2999-01-01']);
$premApi->licenseVerifier(static fn (): array => ['valid' => true, 'plan' => 'pro', 'expires' => '2000-01-01']);
expect('premium past expiry invalid', $premApi->license()['valid'], false);
$premApi->licenseVerifier(static function (): array { throw new RuntimeException('offline'); });
expect('premium verifier error invalid', $premApi->license()['valid'], false);
Plugins::$licenseVerifiers = [];
$premFixture = $installDir . '/manifest-fixtures/prem-plugin';
mkdir($premFixture, 0755, true);
file_put_contents($premFixture . '/Plugin.php', "<?php\nclass PremPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
file_put_contents($premFixture . '/plugin.json', json_encode(['id' => 'prem-plugin', 'name' => 'P', 'version' => '1', 'description' => '', 'api' => 5, 'entry' => 'Plugin.php', 'class' => 'PremPlugin', 'capabilities' => [], 'premium' => true]));
expect('manifest parses premium', PluginManifest::parse($premFixture)['premium'], true);
file_put_contents($premFixture . '/plugin.json', json_encode(['id' => 'prem-plugin', 'name' => 'P', 'version' => '1', 'description' => '', 'api' => 5, 'entry' => 'Plugin.php', 'class' => 'PremPlugin', 'capabilities' => [], 'premium' => 'yes']));
try {
    PluginManifest::parse($premFixture);
    expect('manifest premium must be boolean', false, true);
} catch (PluginException $e) {
    expect('manifest premium must be boolean', true, true);
}
$tApi->pageSettingsPanel(['id' => 'seo', 'label' => 'SEO helper', 'html' => '<p>x</p>']);
expect('pageSettingsPanel contributes', array_column($tApi->contributions()['page_settings_panels'], 'id'), ['seo']);


