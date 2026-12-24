<?php
// One test for every fault an audit found, on the server of bench.php. The jobs are moved on by this script itself (no queue), so that the
// node can be made to go away, or to answer with an error, at a chosen call. Nothing but this process sees that. Usage: php audit.php
ini_set('memory_limit', '768M');
// A stand-in for Plans, for the one question that needs a limit. It has to be there before the panel starts.
if (($argv[1] ?? '') === 'limit') {
    eval('namespace Plans; class Plans { public static function open($e, $s): bool { return true; } public static function limit($e, $s, $k): mixed { return $k === "saves" ? 2 : null; } }');
}
require __DIR__.'/start.php';
if (($argv[1] ?? '') === 'limit') {
    [$status, $said] = $request($admin, 'POST', "/kept/$argv[2]");
    echo $status, ' ', $said['stop'] ?? '';
    exit;
}

use Illuminate\Support\Facades\{Artisan, Http, Schema};
use Pterodactyl\Models\{Server, Subuser, User};
use Saves\{Clock, Entries, Files, Job, Kept, Own, Plan, Refused, Work};

// Asked in a process of its own with the memory the panel has.
if (($argv[1] ?? '') === 'page') {
    ini_set('memory_limit', '128M');
    [$status, $page] = $request($admin, 'GET', '/');
    echo $status, ' ', json_encode(array_column($page['saves'] ?? [], 'files', 'name')), ' ', $page['stop'] ?? '';
    exit;
}

$queue = config('queue.default');
config(['queue.default' => 'saves-none', 'queue.connections.saves-none' => ['driver' => 'null']]);
$GLOBALS['net'] = $net0 = ['away' => false, 'fail' => [], 'seen' => [], 'after' => null];
Http::globalRequestMiddleware(function ($asked) {
    $what = basename($asked->getUri()->getPath());
    $net = &$GLOBALS['net'];
    $net['seen'][$what] = ($net['seen'][$what] ?? 0) + 1;
    if ($net['away'] || ($net['fail'][$what] ?? 0) > 0) {
        if (! $net['away']) { $net['fail'][$what]--; }
        throw new GuzzleHttp\Exception\ConnectException('the test took the node away', $asked);
    }
    // The node goes away right after this call went through.
    if ($net['after'] === $what) { $net['after'] = null; $net['away'] = true; }

    return $asked;
});
$net = &$GLOBALS['net'];
$files = fn (): Files => new Files(Server::query()->findOrFail($server->id));
$there = fn (string $path): bool => $files()->facts($path) !== null;
$put = function (string $path, string $content) use ($files): void {
    $f = $files();
    $parts = explode('/', $path);
    array_pop($parts);
    for ($n = 1; $n <= count($parts); $n++) { if ($f->facts($folder = implode('/', array_slice($parts, 0, $n))) === null) { $f->folder($folder); } }
    $f->write($path, $content);
};
$zip = function (array $entries, array $modes = []): string {
    $path = tempnam('/tmp', 'savex');
    $z = new ZipArchive;
    $z->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) { $z->addFromString((string) $name, $content); }
    foreach ($modes as $name => [$system, $mode]) { $z->setExternalAttributesName($name, $system, $mode << 16); }
    $z->close();
    $all = file_get_contents($path);
    unlink($path);

    return $all;
};
$refused = function (string $archive): string {
    try {
        Entries::read('zip', strlen($archive), fn (callable $take) => $take($archive), 1_000_000_000)->check();

        return 'let through';
    } catch (Refused $no) {
        return $no->getMessage();
    }
};
$sid = $GLOBALS['sid'] = $server->id;
$latest = fn (): ?Job => Job::query()->where('server_id', $sid)->latest('id')->first();
/** Moves the job of the server on, step by step, until it is over or the steps are used up. */
$drive = function (int $steps = 60, ?Closure $each = null) use ($latest): ?Job {
    $job = $latest();
    for ($n = 0; $n < $steps && $job?->status === 'running'; $n++) {
        if ($each !== null) { $each(); }
        (new Work($job->id, $job->tick))->handle(app(Saves\Steps::class));
        $job->refresh();
    }

    return $job;
};
$ask = fn (string $how, string $path, array $body = []): array => $request($admin, $how, $path, $body);
$clear = function () use ($sid, $net0): void {
    $GLOBALS['net'] = $net0;
    Job::query()->where('server_id', $sid)->delete();
    Kept::query()->where('server_id', $sid)->delete();
    Plan::query()->where('server_id', $sid)->delete();
};
$details = fn (): array => json_decode(json_encode(Pterodactyl\Facades\Daemon::server(Server::query()->findOrFail($sid))->details()), true);
$power = function (string $signal) use ($sid, $details): void {
    app(Pterodactyl\Contracts\Servers\SendsServerPower::class)->send(Server::query()->findOrFail($sid), $signal);
    $want = $signal === 'start' ? 'running' : 'offline';
    for ($n = 0; $n < 60; $n++) { if ($details()['state'] === $want) { return; } sleep(1); }
};
$own = fn (array $more): array => $ask('POST', '/profile', ['game' => null, 'own' => $more + ['name' => 'Audit', 'shape' => 'folders', 'folder' => 'bigsaves']]);
/** Many empty files at once: packed here, unpacked by the node. */
$many = function (string $folder, int $count) use ($files, $zip): void {
    $all = [];
    for ($n = 0; $n < $count; $n++) { $all["$folder/p$n.sav"] = ''; }
    $files()->write('many.zip', $zip($all));
    $files()->unpack('many.zip', '', 280);
    for ($n = 0; $n < 90 && count($files()->in($folder)) < $count; $n++) { sleep(2); }
    $files()->remove('many.zip');
};
$only = $argv[1] ?? '';
$part = function (string $name, Closure $do) use ($is, $clear, $only): void {
    if ($only !== '' && ! str_starts_with($name, "$only:")) { return; }
    echo "-- $name\n";
    $clear();
    try { $do(); } catch (Throwable $broke) { $is("$name ran to its end", 'yes', get_class($broke).': '.mb_substr($broke->getMessage(), 0, 200).' at '.basename($broke->getFile()).':'.$broke->getLine()); }
};
$wipeAll = function () use ($there, $files): void {
    foreach (['.saves', 'bigsaves', 'saves-shelf', 'savegame', '.config'] as $path) { if ($there($path)) { $files()->remove($path); } }
};

$power('kill');
$wipeAll();

$part('3: links in archives', function () use ($is, $refused, $zip) {
    $is('a link from a Mac', 'link', $refused($zip(['w/a.db' => 'x', 'w/out' => '/etc/passwd'], ['w/out' => [19, 0120777]])));
    $is('a link from Unix', 'link', $refused($zip(['w/out' => '/etc/passwd'], ['w/out' => [3, 0120777]])));
    $is('a link that says it is from DOS', 'link', $refused($zip(['w/out' => '/etc/passwd'], ['w/out' => [0, 0120777]])));
    $is('a pipe', 'link', $refused($zip(['w/p' => ''], ['w/p' => [19, 0010644]])));
    $is('plain files from a Mac', 'let through', $refused($zip(['w/a.db' => 'x'], ['w/a.db' => [19, 0100644]])));
});

$part('4: clashes and a failed unpack', function () use ($is, $refused, $zip, $own, $ask, $drive, $there, $files) {
    $is('a file that is also a folder', 'path', $refused($zip(['w/a' => 'x', 'w/a/b' => 'y'])));
    $is('a folder that is also a file', 'path', $refused($zip(['w/a/b' => 'y', 'w/a' => 'x'])));
    $own([]);
    [, $said] = $ask('POST', '/upload');
    $files()->write("{$said['folder']}/u.zip", $zip(['in/a.txt' => 'hello']));
    $ask('POST', '/import', ['folder' => $said['folder'], 'file' => 'u.zip', 'name' => 'Unpacked']);
    $GLOBALS['net']['fail'] = ['decompress' => 1];
    $job = $drive(12);
    $is('a failed unpack is asked again and finishes', 'done', trim("$job->status $job->note"));
    $is('the save is there', true, $there('bigsaves/Unpacked/a.txt'));
    $is('and what was made is noted down', Saves\Half::mark($files()->tree(['bigsaves/Unpacked'])[0]), $job->data['made']['bigsaves/Unpacked'] ?? null);
});

$part('1: 20,000 files in one folder', function () use ($is, $zip, $own, $ask, $refused, $many, $latest, $queue) {
    $many('bigsaves/Huge/Players', 20000);
    $own([]);
    $said = (string) shell_exec('timeout 300 php -d memory_limit=128M '.escapeshellarg(__FILE__).' page 2>&1');
    $is('the page reads it with the memory the panel has', true, str_starts_with($said, '200 ') && str_contains($said, '"Huge":20000'));
    $all = [];
    for ($n = 0; $n <= 30000; $n++) { $all["w/p$n"] = ''; }
    $all['w/level'] = 'x';
    $is('an archive with too many in one folder is refused', 'crowded', $refused($zip($all)));
    // Through the real queue and its worker, with the memory they have. A copy lists the big folder there, in every turn.
    // With SAVEX the worker would run the installed code: then this process moves the job on itself.
    $here = getenv('SAVEX') !== false;
    if (! $here) { config(['queue.default' => $queue]); }
    [$status] = $ask('POST', '/copy', ['save' => 'Huge', 'name' => 'Huge again']);
    for ($n = 0; $n < 900 && ($job = $latest())?->status === 'running'; $n++) {
        if ($here) { (new Work($job->id, $job->tick))->handle(app(Saves\Steps::class)); } else { sleep(1); }
    }
    config(['queue.default' => 'saves-none']);
    $is('copied through the queue', [200, 'done'], [$status, trim($latest()?->status.' '.$latest()?->note)]);
    $is('every file is there', 20000, count((new Files(Server::query()->findOrFail($GLOBALS['sid'])))->in('bigsaves/Huge again/Players')));
});

$part('1: a worker that died does not repeat for ever', function () use ($is, $own, $ask, $put, $drive, $there, $latest) {
    $own([]);
    $put('bigsaves/Small/a.txt', 'x');
    $ask('POST', '/copy', ['save' => 'Small', 'name' => 'Again']);
    $job = $latest();
    $job->data = $job->data + ['tries' => 5];
    $job->save();
    $job = $drive(1);
    $is('given up before the work', ['failed', false], [$job->status, $there('bigsaves/Again/a.txt')]);
});

$part('2: copying 2,000 files', function () use ($is, $own, $ask, $drive, $files, $many) {
    $many('bigsaves/Two/Players', 2000);
    $own([]);
    $ask('POST', '/copy', ['save' => 'Two', 'name' => 'Two again']);
    $began = microtime(true);
    $GLOBALS['net']['seen'] = [];
    $job = $drive(60, function () use ($began) { if (microtime(true) - $began > 120) { throw new RuntimeException('more than 120 s'); } });
    $seen = $GLOBALS['net']['seen'];
    printf("copied in %.0f s with %d listings and %d renames\n", microtime(true) - $began, $seen['list-directory'] ?? 0, $seen['rename'] ?? 0);
    $is('done', 'done', $job->status);
    $is('every file is there', 2000, count($files()->in('bigsaves/Two again/Players')));
    $is('few listings', true, ($seen['list-directory'] ?? 0) < 200);
});

$part('5: the node is away for a while during a switch in a fixed place', function () use ($is, $put, $there, $files, $ask, $drive, $sid) {
    foreach (['.saves', 'savegame', 'saves-shelf', 'bigsaves'] as $path) { if ($there($path)) { $files()->remove($path); } }
    Own::query()->where('server_id', $sid)->delete();
    Server::query()->whereKey($sid)->update(['startup' => 'python /game.py enshrouded_server']);
    $put('savegame/3ad85aea', 'first');
    $put('saves-shelf/Other/savegame/3ad85aea', 'second world');
    $ask('POST', '/switch', ['save' => 'Other']);
    $GLOBALS['net']['after'] = 'rename';
    $drive(12);
    $GLOBALS['net']['away'] = false;
    $job = $drive(20);
    $is('a world is in place afterwards', true, $there('savegame/3ad85aea'));
    $is('the job came to an end', false, $job->status === 'running');
});

// More files than are moved in one go: a break then really leaves a part of them.
$part('5: the node goes away in the middle of a copy', function () use ($is, $many, $there, $own, $ask, $drive) {
    if (! $there('bigsaves/Half/Players')) { $many('bigsaves/Half/Players', 150); }
    $own([]);
    $ask('POST', '/copy', ['save' => 'Half', 'name' => 'Partly']);
    $GLOBALS['net']['after'] = 'rename';
    $drive(12);
    $GLOBALS['net']['away'] = false;
    [, $page] = $ask('GET', '/');
    $is('while it is half made it is not listed', false, in_array('Partly', array_column($page['saves'], 'name'), true));
    $job = $drive(20);
    [, $page] = $ask('GET', '/');
    $listed = in_array('Partly', array_column($page['saves'], 'name'), true);
    $is('afterwards it is whole or not listed', true, ! $listed || count((new Files(Server::query()->findOrFail($GLOBALS['sid'])))->in('bigsaves/Partly/Players')) === 150);
    $is('the job came to an end', false, $job->status === 'running');
});

$part('6: a refused bring back', function () use ($is, $put, $request, $server, $sid, $power) {
    $friend = User::query()->where('username', 'friend')->firstOrFail();
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $sid])->delete();
    Subuser::query()->forceCreate(['user_id' => $friend->id, 'server_id' => $sid, 'permissions' => ['websocket.connect', 'file.read', 'file.create', 'file.update', 'ext.saves.view', 'ext.saves.change']]);
    $put('.saves/900/x', 'old');
    $kept = Kept::query()->forceCreate(['server_id' => $sid, 'kind' => 'delete', 'save' => 'x', 'user_name' => 'a', 'folder' => '.saves/900', 'pairs' => [['bigsaves/x', '.saves/900/x']], 'size' => 3]
        + (Schema::hasColumn('savex_kept', 'owner_id') ? ['owner_id' => $server->owner_id] : []));
    $power('start');
    [$status] = $request($friend, 'POST', "/kept/$kept->id", ['stop' => true]);
    $is('refused', 403, $status);
    $is('nothing is left running', 0, Job::query()->where('server_id', $sid)->where('status', 'running')->count());
    $power('kill');
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $sid])->delete();
});

$part('7: a cancelled copy', function () use ($is, $many, $there, $own, $ask, $drive) {
    if (! $there('bigsaves/Stop/Players')) { $many('bigsaves/Stop/Players', 150); }
    $own([]);
    $ask('POST', '/copy', ['save' => 'Stop', 'name' => 'Stopped']);
    $GLOBALS['net']['after'] = 'rename';
    $drive(1);
    $GLOBALS['net']['away'] = false;
    $is('a part was made', true, $there('bigsaves/Stopped/Players/p0.sav'));
    $is('cancel', 200, $ask('POST', '/cancel')[0]);
    $job = $drive(6);
    $is('cancelled', 'cancelled', $job->status);
    $is('no folder and no name are left', false, $there('bigsaves/Stopped'));
});

$part('8: an early warning', function () use ($is, $put, $own, $sid, $power, $server) {
    $own(['warn' => 'say {text}', 'variable' => 'WORLD']);
    $server->variables()->get()->each(fn ($v) => Pterodactyl\Models\ServerVariable::query()->updateOrCreate(['server_id' => $sid, 'variable_id' => $v->id], ['variable_value' => $v->default_value]));
    $put('bigsaves/Dedicated/a.txt', 'x');
    $power('start');
    Plan::query()->forceCreate(['server_id' => $sid, 'user_id' => User::query()->where('username', 'admin')->value('id'), 'user_name' => 'admin', 'degree' => 'all',
        'rule' => ['type' => 'weekly', 'weekday' => 4, 'time' => '18:00', 'zone' => 'UTC'], 'minutes' => [30, 5], 'start' => true, 'on' => true, 'next_at' => now()->addMinutes(30)]);
    $GLOBALS['net']['seen'] = [];
    Clock::tick();
    $is('the page is not locked half an hour before', 0, Job::query()->where('server_id', $sid)->count());
    $is('the players are told', 1, $GLOBALS['net']['seen']['commands'] ?? 0);
    Clock::tick();
    $is('only once', 1, $GLOBALS['net']['seen']['commands'] ?? 0);
    Plan::query()->where('server_id', $sid)->update(['next_at' => now()->addMinutes(5)]);
    Clock::tick();
    $is('five minutes before, the wipe begins', 'warn', Job::query()->where('server_id', $sid)->value('steps') === null ? null : Job::query()->where('server_id', $sid)->first()->steps[0]);
    $power('kill');
});

$part('8: stopped by somebody before the hour', function () use ($is, $own, $sid, $power, $details, $drive) {
    $own(['shape' => 'files', 'ending' => 'sav']);
    $power('kill');
    Job::query()->forceCreate(['server_id' => $sid, 'user_id' => User::query()->where('username', 'admin')->value('id'), 'user_name' => 'admin', 'kind' => 'wipe', 'save' => 'w',
        'status' => 'running', 'step' => 'stop', 'steps' => ['stop', 'start', 'watch'], 'data' => ['due' => time(), 'was_running' => true, 'profile' => ['save' => []]]]);
    $drive(3);
    sleep(3);
    $is('it stays off', 'offline', $details()['state']);
    $power('kill');
});

$part('9: another owner', function () use ($is, $put, $own, $ask, $drive, $request, $server, $sid) {
    $own([]);
    $put('bigsaves/Mine/a.txt', 'x');
    $ask('POST', '/delete', ['save' => 'Mine']);
    $drive(6);
    $kept = Kept::query()->where('server_id', $sid)->latest('id')->first();
    $friend = User::query()->where('username', 'friend')->firstOrFail();
    Server::query()->whereKey($sid)->update(['owner_id' => $friend->id]);
    try {
        [, $page] = $request($friend, 'GET', '/');
        $is('the new owner sees nothing of the old one', [0, 0], [count($page['kept'] ?? [1]), count($page['history'] ?? [1])]);
        $is('nor brings it back', 422, $request($friend, 'POST', "/kept/$kept?->id")[0]);
        $is('nor destroys it', 422, $request($friend, 'DELETE', "/kept/$kept?->id")[0]);
    } finally {
        Server::query()->whereKey($sid)->update(['owner_id' => $server->owner_id]);
    }
});

$part('12: a half copy never takes a save made later', function () use ($is, $put, $there, $own, $ask, $drive, $sid, $server, $files) {
    $own([]);
    $put('bigsaves/Src/a.txt', 'abc');
    $half = function (array $data, int $began = -60, int $ended = 0, string $kind = 'copy') use ($sid, $server): Job {
        Job::query()->where('server_id', $sid)->delete();

        return Job::query()->forceCreate(['server_id' => $sid, 'owner_id' => $server->owner_id, 'user_name' => 'a', 'kind' => $kind, 'save' => 'Src', 'status' => 'failed', 'note' => 'left', 'step' => 'copy',
            'steps' => ['copy'], 'data' => $data + ['to' => 'Twin'], 'created_at' => now()->addSeconds($began), 'finished_at' => now()->addSeconds($ended)]);
    };
    $copy = ['copy' => [['bigsaves/Src/a.txt', 'bigsaves/Twin/a.txt', 3]], 'copied' => 1, 'own' => 'bigsaves/Twin'];
    $listed = fn (): bool => in_array('Twin', array_column($ask('GET', '/')[1]['saves'] ?? [], 'name'), true);
    $clean = fn () => (new ReflectionMethod(Saves\Cleaner::class, 'server'))->invoke(null, Server::query()->findOrFail($sid), []);
    $gone = function () use ($there, $files): void { if ($there('bigsaves/Twin')) { $files()->remove('bigsaves/Twin'); } };

    $gone();
    $half($copy);
    $put('bigsaves/Twin/a.txt', 'abc');
    $is('its half is not listed', false, $listed());
    [$status, $said] = $ask('POST', '/copy', ['save' => 'Src', 'name' => 'Twin']);
    $is('and the name is refused with the reason', [422, 'half_made'], [$status, $said['stop'] ?? '']);
    $clean();
    $is('its half is cleared away', false, $there('bigsaves/Twin'));

    $half($copy, -700, -600);
    $is('nothing of it lies there: the name is free', 200, $ask('POST', '/copy', ['save' => 'Src', 'name' => 'Twin'])[0]);
    $mine = Job::query()->where('server_id', $sid)->latest('id')->first();
    for ($n = 0; $n < 10 && $mine->refresh()->status === 'running'; $n++) { (new Work($mine->id, $mine->tick))->handle(app(Saves\Steps::class)); }
    $is('the new save is listed', true, $listed());
    $clean();
    $is('and the cleaning leaves it', true, $there('bigsaves/Twin/a.txt'));

    foreach (['something newer' => [-700, -600, 'abc'], 'something older than the try' => [600, 660, 'abc'], 'another size' => [-60, 0, 'longer than that']] as $what => [$began, $ended, $content]) {
        $gone();
        $half($copy, $began, $ended);
        $put('bigsaves/Twin/a.txt', $content);
        $is("$what: listed", true, $listed());
        $clean();
        $is("$what: kept", true, $there('bigsaves/Twin/a.txt'));
    }
    $gone();
    $half($copy);
    $put('bigsaves/Twin/a.txt', 'abc');
    $put('bigsaves/Twin/b.txt', 'from somebody');
    $clean();
    $is('a file it never made: all stays', [true, true], [$there('bigsaves/Twin/a.txt'), $there('bigsaves/Twin/b.txt')]);

    $gone();
    $put('bigsaves/Twin/a.txt', 'abc');
    $half(['phases' => [[['.saves/1/x', 'bigsaves/Twin']]], 'made' => ['bigsaves/Twin' => Saves\Half::mark($files()->tree(['bigsaves/Twin'])[0])]], kind: 'import');
    $is('an import knows its own files', false, $listed());
    $clean();
    $is('and they are cleared away', false, $there('bigsaves/Twin'));
    $put('bigsaves/Twin/a.txt', 'abc');
    $half(['phases' => [[['.saves/1/x', 'bigsaves/Twin']]]], kind: 'import');
    $clean();
    $is('an import that cannot tell keeps them', true, $there('bigsaves/Twin/a.txt'));
    $gone();
});

$part('13: cancel while the game shuts down', function () use ($is, $own, $sid, $power, $details, $drive, $server) {
    $own([]);
    $power('start');
    $make = fn (array $more = []): Job => Job::query()->forceCreate(['server_id' => $sid, 'owner_id' => $server->owner_id, 'user_id' => User::query()->where('username', 'admin')->value('id'), 'user_name' => 'admin',
        'kind' => 'copy', 'save' => 'w', 'status' => 'running', 'step' => 'stop', 'steps' => ['stop', 'copy', 'start', 'watch'], 'cancel' => true,
        'data' => $more + ['was_running' => true, 'stopping' => time(), 'told_stop' => time(), 'profile' => ['save' => []]]]);
    $make();
    $job = $drive(1);
    $is('it waits for the server to be off', 'running', $job->status);
    $power('kill');
    $job = $drive(3);
    for ($n = 0; $n < 30 && $details()['state'] !== 'running'; $n++) { sleep(1); }
    $is('then starts it again', ['cancelled', 'cancelled', 'running'], [$job->status, $job->note, $details()['state']]);
    Job::query()->where('server_id', $sid)->delete();
    $make(['restart_by' => time() - 1]);
    $job = $drive(1);
    $is('and says so when it never gets there', ['cancelled', 'no_restart'], [$job->status, $job->note]);
    $power('kill');
});

$part('14: a transfer, reinstall or restore during a job', function () use ($is, $own, $put, $ask, $drive, $there, $sid, $server, $latest) {
    $own([]);
    $moves = fn (): int => ($GLOBALS['net']['seen']['rename'] ?? 0) + ($GLOBALS['net']['seen']['delete'] ?? 0);
    $status = fn (?string $to) => Server::query()->whereKey($sid)->update(['status' => $to]);
    $moving = fn () => Pterodactyl\Models\ServerTransfer::query()->forceCreate(['server_id' => $sid, 'successful' => null, 'old_node' => $server->node_id, 'new_node' => $server->node_id,
        'old_allocation' => $server->allocation_id, 'new_allocation' => $server->allocation_id]);
    try {
        foreach (['a restore' => 'restoring_backup', 'a reinstall' => 'installing', 'a transfer' => null] as $what => $value) {
            $put("bigsaves/Held/a.txt", 'x');
            $ask('POST', '/delete', ['save' => 'Held']);
            $value === null ? $moving() : $status($value);
            $GLOBALS['net']['seen'] = [];
            $job = $drive(3);
            $is("$what: the job waits", ['running', true, 0], [$job->status, $there('bigsaves/Held/a.txt'), $moves()]);
            $is("$what: the status is left alone", $value, Server::query()->findOrFail($sid)->status);
            $value === null ? Pterodactyl\Models\ServerTransfer::query()->where('server_id', $sid)->delete() : $status(null);
            $job = $drive(6);
            $is("$what: and goes on afterwards", ['done', false], [$job->status, $there('bigsaves/Held/a.txt')]);
        }
        $put('bigsaves/Held/a.txt', 'x');
        $ask('POST', '/delete', ['save' => 'Held']);
        $status('restoring_backup');
        $job = $latest();
        $job->data = $job->data + ['held' => time() - 7 * 3600];
        $job->save();
        $GLOBALS['net']['seen'] = [];
        $job = $drive(1);
        $is('it gives up in the end, and touches nothing', ['failed', 'held', 0], [$job->status, $job->note, $moves()]);
        $put('bigsaves/Twin/a.txt', 'abc');
        Job::query()->forceCreate(['server_id' => $sid, 'owner_id' => $server->owner_id, 'user_name' => 'a', 'kind' => 'copy', 'save' => 'Src', 'status' => 'failed', 'note' => 'left', 'step' => 'copy', 'steps' => ['copy'],
            'data' => ['to' => 'Twin', 'copy' => [['bigsaves/Src/a.txt', 'bigsaves/Twin/a.txt', 3]], 'copied' => 1, 'own' => 'bigsaves/Twin'], 'created_at' => now()->subMinute(), 'finished_at' => now()]);
        $GLOBALS['net']['seen'] = [];
        (new ReflectionMethod(Saves\Cleaner::class, 'server'))->invoke(null, Server::query()->findOrFail($sid), []);
        $is('the cleaning waits as well', 0, $moves());
    } finally {
        $status(null);
        Pterodactyl\Models\ServerTransfer::query()->where('server_id', $sid)->delete();
    }
});

$part('15: bringing back keeps to the limit', function () use ($is, $own, $put, $ask, $drive, $there, $sid, $files) {
    $own([]);
    if ($there('bigsaves')) { $files()->remove('bigsaves'); }
    $put('bigsaves/A/a.txt', 'x');
    $put('bigsaves/B/a.txt', 'x');
    [$status, $said] = $ask('POST', '/delete', ['save' => 'A']);
    $job = $drive(12);
    $is('A is deleted', [200, '', 'done'], [$status, $said['stop'] ?? '', trim("$job?->status $job?->note")]);
    $kept = Kept::query()->where('server_id', $sid)->latest('id')->firstOrFail();
    $put('bigsaves/C/a.txt', 'x');
    $said = fn (): string => trim((string) shell_exec('timeout 120 php '.escapeshellarg(__DIR__.'/audit.php')." limit $kept->id 2>&1"));
    $is('with two of two saves it is refused', '422 most', $said());
    $files()->remove('bigsaves/C');
    $is('with room it comes back', '200', $said());
    $drive(6);
});

$part('11: forgetting while installed', function () use ($is) {
    Artisan::call('saves:forget', ['--force' => true]);
    $is('the tables are still there', true, Schema::hasTable('savex_jobs') && Schema::hasTable('savex_plans'));
    Clock::tick();
    if (! Schema::hasTable('savex_jobs')) {
        foreach (glob('/app/extensions/saves/database/migrations/*.php') as $file) { (require $file)->up(); }
    }
});

$clear();
Own::query()->where('server_id', $sid)->delete();
Server::query()->whereKey($sid)->update(['startup' => 'python /game.py valheim_server']);
$wipeAll();
$quiet();
echo "$asked looked at, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
