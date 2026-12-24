<?php
// Does everything for real on the server of bench.php and looks at the files afterwards. The queue of the panel has to run.
// The pretended server holds made-up save files: that the names and places are the ones of the real games is not shown by this. Usage: php run.php
use Pterodactyl\Models\Server;
use Saves\{Clock, Files, Job, Kept, Plan};

require __DIR__.'/start.php';

$files = new Files($server);
// With SAVEX the queue of the panel would run the installed code, so this process moves the jobs on itself.
$here = getenv('SAVEX') !== false;
if ($here) { config(['queue.default' => 'saves-none', 'queue.connections.saves-none' => ['driver' => 'null']]); }
$ask = fn (string $how, string $path, array $body = []): array => $request($admin, $how, $path, $body);
$wait = function (int $id, string $what) use ($is, $here): string {
    $began = microtime(true);
    do {
        usleep(400_000);
        $job = Job::query()->find($id);
        if ($here && $job->status === 'running') { (new Saves\Work($job->id, $job->tick))->handle(app(Saves\Steps::class)); $job->refresh(); }
    } while ($job->status === 'running' && microtime(true) - $began < 200);
    printf("%-28s %-28s %5.1f s\n", $what, trim("$job->status $job->note $job->detail"), microtime(true) - $began);

    return trim("$job->status $job->note");
};
$do = function (string $path, array $body = []) use ($ask, $wait): string {
    [$code, $said] = $ask('POST', $path, $body);
    if ($code !== 200) { return trim("$code ".($said['stop'] ?? '')); }

    return isset($said['job']) ? $wait($said['job']['id'], "$path ".($body['save'] ?? $body['name'] ?? '')) : 'done';
};
$saves = function () use ($ask): array {
    [, $page] = $ask('GET', '/');
    $all = [];
    foreach ($page['saves'] as $save) { $all[$save['name']] = $save['active']; }
    ksort($all);

    return $all;
};
$there = fn (string $path): bool => $files->facts($path) !== null;
$put = function (string $path, string $content) use ($files): void {
    $parts = explode('/', $path);
    array_pop($parts);
    for ($n = 1; $n <= count($parts); $n++) { if ($files->facts($folder = implode('/', array_slice($parts, 0, $n))) === null) { $files->folder($folder); } }
    $files->write($path, $content);
};
$variable = fn (string $name): string => (string) (($v = $server->fresh()->variables()->where('env_variable', $name)->first())->server_value ?? $v->default_value);
$game = function (string $startup) use (&$server): void { Server::query()->whereKey($server->id)->update(['startup' => "python /game.py $startup"]); $server = $server->fresh(); };
// The wipe takes what the preview showed, as the page does it.
$wipe = function (string $save, array $more = []) use ($ask, $do): string {
    [, $said] = $ask('GET', '/preview?degree=all&save='.rawurlencode($save));

    return $do('/wipe', ['save' => $save, 'degree' => 'all', 'seen' => array_column($said['taken'] ?? [], 'path')] + $more);
};
$kept = fn (): ?Kept => Kept::query()->where('server_id', $server->id)->latest('id')->first();
$power = function (string $signal) use (&$server): void {
    app(Pterodactyl\Contracts\Servers\SendsServerPower::class)->send($server, $signal);
    $want = $signal === 'start' ? 'running' : 'offline';
    for ($n = 0; $n < 60; $n++) { if (json_decode(json_encode(Pterodactyl\Facades\Daemon::server($server)->details()), true)['state'] === $want) { return; } sleep(1); }
    echo "the server did not become $want\n";
};
/** Puts an upload where the browser would have put it, then asks for the import. */
$upload = function (string $file, string $name, string $content) use ($ask, $do, $files): string {
    [$code, $said] = $ask('POST', '/upload');
    if ($code !== 200) { return "$code ".($said['stop'] ?? ''); }
    $files->write("{$said['folder']}/$file", $content);

    return $do('/import', ['folder' => $said['folder'], 'file' => $file, 'name' => $name]);
};
$zip = function (array $entries): string {
    $path = tempnam('/tmp', 'savex');
    $z = new ZipArchive;
    $z->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) { $z->addFromString($name, $content); }
    $z->close();
    $all = file_get_contents($path);
    unlink($path);

    return $all;
};

$power('kill');
foreach (['.saves', '.config', 'saves', 'savegame', 'saves-shelf'] as $path) { if ($there($path)) { $files->remove($path); } }
foreach ([Job::class, Kept::class, Plan::class, Saves\Own::class] as $model) { $model::query()->where('server_id', $server->id)->delete(); }
$server->variables()->get()->each(fn ($v) => Pterodactyl\Models\ServerVariable::query()->updateOrCreate(['server_id' => $server->id, 'variable_id' => $v->id], ['variable_value' => $v->default_value]));
$game('valheim_server');

echo "-- valheim: files picked by a variable, server off\n";
$w = '.config/unity3d/IronGate/Valheim/worlds_local';
foreach (['Dedicated' => 3, 'Other' => 2] as $name => $kb) { $put("$w/$name.fwl", str_repeat('f', 64)); $put("$w/$name.db", str_repeat('d', $kb * 1024)); }
$is('two saves, one in use', ['Dedicated' => true, 'Other' => false], $saves());
$is('copy', 'done', $do('/copy', ['save' => 'Dedicated', 'name' => 'Backup']));
$is('both files copied', [true, true], [$there("$w/Backup.fwl"), $there("$w/Backup.db")]);
$is('name taken', '422 taken', $do('/copy', ['save' => 'Other', 'name' => 'Backup']));
$is('bad name', '422 name', $do('/copy', ['save' => 'Other', 'name' => '../up']));
$is('rename', 'done', $do('/rename', ['save' => 'Other', 'name' => 'Island']));
$is('renamed', [false, true, true], [$there("$w/Other.db"), $there("$w/Island.db"), $there("$w/Island.fwl")]);
$is('switch', 'done', $do('/switch', ['save' => 'Island']));
$is('variable follows', 'Island', $variable('WORLD'));
$is('in use follows', true, $saves()['Island']);
$is('switch to the same', '422 active', $do('/switch', ['save' => 'Island']));
$is('delete the one in use', '422 delete_active', $do('/delete', ['save' => 'Island']));
$is('delete', 'done', $do('/delete', ['save' => 'Backup']));
$is('gone', false, $there("$w/Backup.db"));
$is('bring back', 'done', $do("/kept/{$kept()->id}"));
$is('is back', [true, true], [$there("$w/Backup.fwl"), $there("$w/Backup.db")]);
[, $seen] = $ask('GET', '/preview?save=Island&degree=all');
$is('preview names the files', ["$w/Island.db", "$w/Island.fwl"], (function (array $taken): array { sort($taken); return $taken; })(array_map(fn ($t) => is_array($t) ? $t['path'] : $t, $seen['taken'] ?? [])));
$is('a list that is not the current one', '422 changed', $do('/wipe', ['save' => 'Island', 'degree' => 'all', 'seen' => ['x']]));
$is('wipe', 'done', $wipe('Island'));
$is('wiped, the others stay', [false, true, true], [$there("$w/Island.db"), $there("$w/Dedicated.db"), $there("$w/Backup.db")]);
$is('wipe back', 'done', $do("/kept/{$kept()->id}"));
$is('island again', 2048, $files->facts("$w/Island.db")['size'] ?? 0);
$is('new save', 'done', $do('/create', ['name' => 'Fresh']));
$is('variable says fresh', 'Fresh', $variable('WORLD'));
$is('pack', 'done', $do('/pack', ['save' => 'Dedicated']));
$pack = Job::query()->where('server_id', $server->id)->where('kind', 'pack')->latest('id')->first();
$is('archive is there', true, $there($pack->data['archive'] ?? 'none'));
[$code, $said] = $ask('GET', "/packs/$pack->id");
$is('download address', [200, true], [$code, str_contains($said['url'] ?? '', '/download/file?token=')]);

echo "-- upload and unpack\n";
$is('archive with a save', 'done', $upload('Sent.zip', 'Sent', $zip(['some/folder/Mine.fwl' => 'f', 'some/folder/Mine.db' => 'dd', 'readme.txt' => 'x'])));
$is('placed under the chosen name', [true, true, false], [$there("$w/Sent.fwl"), $there("$w/Sent.db"), $there("$w/readme.txt")]);
$is('nothing to unpack in it', 'failed no_save', $upload('No.zip', 'Nothing', $zip(['readme.txt' => 'x'])));
$is('a program in it', 'failed program', $upload('Bad.zip', 'Bad', $zip(['W.fwl' => 'f', 'W.db' => 'd', 'run.sh' => '#!/bin/sh'])));
$is('a path that leaves', true, str_starts_with($upload('Up.zip', 'Up', $zip(['../../up.fwl' => 'f', 'W.db' => 'd'])), 'failed '));
$is('not an archive', 'failed archive', $upload('Torn.zip', 'Torn', 'this is not a zip'));
$is('wrong kind of file', '422 kind', $upload('a.exe', 'Exe', 'MZ'));
$is('nothing left over', [false, false, false], [$there('up.fwl'), $there("$w/Bad.db"), $there("$w/Torn.db")]);

echo "-- running server\n";
// The one that is wiped has to be the one in use: one not in use may go while the server runs.
$is('Island is the one in use', 'done', $do('/switch', ['save' => 'Island']));
$power('start');
$is('refused while running', '422 running', $wipe('Island'));
$is('nothing moved', true, $there("$w/Island.db"));
$is('copy of the one in use is refused while running', '422 running', $do('/copy', ['save' => 'Island', 'name' => 'Island2']));
$is('copy of one not in use goes while running', 'done', $do('/copy', ['save' => 'Dedicated', 'name' => 'Island2']));
$is('stop, wipe, start', 'done', $wipe('Island', ['stop' => true]));
$is('running again', 'running', json_decode(json_encode(Pterodactyl\Facades\Daemon::server($server)->details()), true)['state']);
$is('wiped', false, $there("$w/Island.db"));

echo "-- planned wipe\n";
$is('switch for the plan', 'done', $do('/switch', ['save' => 'Island2', 'stop' => true]));
[$code, $said] = $ask('POST', '/plans', ['degree' => 'all', 'start' => true, 'on' => true, 'minutes' => [1], 'rule' => ['type' => 'weekly', 'weekday' => 4, 'time' => '18:00', 'zone' => 'Europe/Vienna']]);
$is('plan made', 200, $code);
Plan::query()->where('server_id', $server->id)->update(['next_at' => now()->addSeconds(70)]);
$before = Job::query()->max('id');
Clock::tick();
$job = Job::query()->where('server_id', $server->id)->where('id', '>', $before)->first();
$is('the clock began it', ['wipe', 'warn'], [$job?->kind, $job?->steps[0] ?? null]);
$is('warned and wiped', 'done', $job ? $wait($job->id, 'planned wipe') : 'none');
$is('planned wipe took the save in use', false, $there("$w/Island2.db"));
$is('next one is later', true, Plan::query()->where('server_id', $server->id)->first()->next_at->isFuture());
$power('kill');

echo "-- cancel in the middle of warnings\n";
$put("$w/Island2.fwl", 'f'); $put("$w/Island2.db", 'd');
$power('start');
Plan::query()->where('server_id', $server->id)->update(['next_at' => now()->addMinutes(5), 'minutes' => json_encode([5])]);
$before = Job::query()->max('id');
Clock::tick();
$job = Job::query()->where('server_id', $server->id)->where('id', '>', $before)->first();
$is('cancel', 200, $ask('POST', '/cancel')[0]);
$is('cancelled, nothing moved', ['cancelled', true], [$job ? strtok($wait($job->id, 'cancelled wipe'), ' ') : null, $there("$w/Island2.db")]);
$power('kill');
Plan::query()->where('server_id', $server->id)->delete();

echo "-- enshrouded: one fixed place, others on the shelf\n";
$game('enshrouded_server');
$put('savegame/3ad85aea', str_repeat('e', 5000));
$is('one save', 1, count($saves()));
$is('new', 'done', $do('/create', ['name' => 'Second']));
$is('place is free, first one on the shelf', [false, true], [$there('savegame'), $there('saves-shelf')]);
$put('savegame/3ad85aea', 'new world');
[, $page] = $ask('GET', '/');
$shelved = array_values(array_filter($page['saves'], fn (array $s): bool => $s['shelved']))[0]['name'] ?? '';
$is('switch back', 'done', $do('/switch', ['save' => $shelved]));
$is('first world in place', 5000, $files->facts('savegame/3ad85aea')['size'] ?? 0);

echo "-- factorio: a save is one zip\n";
$game('factorio');
$put('saves/alpha.zip', $zip(['alpha/level.dat' => 'x']));
$is('alpha', ['alpha' => true], $saves());
$is('a zip goes in as it is', 'done', $upload('from-home.zip', 'beta', $zip(['beta/level.dat' => 'y'])));
$is('two', ['alpha' => true, 'beta' => false], $saves());
$is('switch', 'done', $do('/switch', ['save' => 'beta']));
$is('variable', 'beta', $variable('SAVE_NAME'));
$game('valheim_server');

$quiet();
echo "\n$asked looked at, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
