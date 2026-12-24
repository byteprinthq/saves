<?php
// TShock keeps its worlds in the folder of the server, not in saves/Worlds as the plain Terraria server does. On the server of bench.php,
// with made-up world files. Usage: php tshock.php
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
foreach (['saves', 'world.wld', 'world.wld.bak', 'second.wld', 'copy.wld', 'copy.wld.bak', 'island.wld', 'notes.txt'] as $path) { if ($there($path)) { $files->remove($path); } }
foreach ([Job::class, Kept::class, Plan::class, Saves\Own::class] as $model) { $model::query()->where('server_id', $server->id)->delete(); }
$game('TShock.Server -port 7777 -world world.wld');
$put('world.wld', str_repeat('w', 2048));
$put('world.wld.bak', 'old');
$put('second.wld', str_repeat('s', 1024));
$put('notes.txt', 'mine');
$is('TShock: the worlds in the folder of the server', ['second', 'world'], array_keys($saves()));
$is('copy', 'done', $do('/copy', ['save' => 'world', 'name' => 'copy']));
$is('copied with its safety file', [true, true], [$there('copy.wld'), $there('copy.wld.bak')]);
$is('rename', 'done', $do('/rename', ['save' => 'second', 'name' => 'island']));
$is('renamed', [false, true], [$there('second.wld'), $there('island.wld')]);
$is('delete', 'done', $do('/delete', ['save' => 'copy']));
$is('gone, and nothing else', [false, false, true, true], [$there('copy.wld'), $there('copy.wld.bak'), $there('world.wld'), $there('notes.txt')]);
$is('bring back', 'done', $do("/kept/{$kept()->id}"));
$is('is back', true, $there('copy.wld'));
// Where somebody did keep them in saves/Worlds, they are found there.
$put('saves/Worlds/deep.wld', 'd');
$is('a folder for worlds wins', ['deep'], array_keys($saves()));
foreach (['saves', 'world.wld', 'world.wld.bak', 'island.wld', 'copy.wld', 'copy.wld.bak', 'notes.txt'] as $path) { if ($there($path)) { $files->remove($path); } }
$quiet();
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
