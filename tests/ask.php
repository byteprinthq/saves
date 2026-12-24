<?php
// Asks every route as administrator, as the owner, as somebody with and without the rights, as a stranger, as nobody, and with wrong input.
// Nothing is moved: every request that is let through names a save that does not exist, and the database is rolled back.
// Usage, inside a test panel, after bench.php up and run.php: php ask.php
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Pterodactyl\Models\{Server, Subuser, User};

require __DIR__.'/start.php';

DB::beginTransaction();
Queue::fake();
Cache::setDefaultDriver('array');
$friend = User::query()->where('username', 'friend')->firstOrFail();
Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();

$plan = ['degree' => 'nope', 'start' => true, 'on' => true, 'minutes' => [], 'rule' => ['type' => 'weekly', 'weekday' => 1, 'time' => '10:00', 'zone' => 'UTC']];
$none = ['save' => 'no such save'];
// method, path, body, our right, what of the panel it needs as well
$routes = [
    ['GET', '/', [], 'view', ['file.read']],
    ['GET', '/now', [], 'view', ['file.read']],
    ['GET', '/preview?save=no&degree=all', [], 'view', ['file.read']],
    ['POST', '/copy', $none + ['name' => 'x'], 'change', ['file.read', 'file.create', 'file.update']],
    ['POST', '/rename', $none + ['name' => 'x'], 'change', ['file.read', 'file.create', 'file.update']],
    ['POST', '/switch', $none, 'switch', ['file.read', 'file.update']],
    ['POST', '/create', ['name' => '..'], 'switch', ['file.read', 'file.update']],
    ['POST', '/delete', $none, 'delete', ['file.read', 'file.delete']],
    ['POST', '/wipe', $none + ['degree' => 'all', 'seen' => ['x']], 'delete', ['file.read', 'file.delete']],
    ['POST', '/pack', $none, 'download', ['file.read', 'file.read-content', 'file.archive']],
    ['GET', '/packs/999999', [], 'download', ['file.read', 'file.read-content', 'file.archive']],
    ['POST', '/import', ['folder' => '.saves/in-0000000000000000', 'file' => 'a.zip', 'name' => 'x'], 'change', ['file.read', 'file.create', 'file.update']],
    ['POST', '/kept/999999', [], 'change', ['file.read', 'file.create', 'file.update']],
    ['DELETE', '/kept/999999', [], 'delete', ['file.read', 'file.delete']],
    ['POST', '/cancel', [], 'change', ['file.read', 'file.create', 'file.update']],
    ['POST', '/plans', $plan, 'plan', ['file.read', 'file.delete', 'control.start', 'control.stop']],
    ['DELETE', '/plans/999999', [], 'plan', ['file.read', 'file.delete', 'control.start', 'control.stop']],
];
$code = fn (?User $user, array $route): int => $request($user, $route[0], $route[1], $route[2])[0];
$through = fn (int $status): bool => in_array($status, [200, 422], true);
$subuser = function (array $permissions) use ($friend, $server): void {
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();
    Subuser::query()->forceCreate(['user_id' => $friend->id, 'server_id' => $server->id, 'permissions' => $permissions]);
};

foreach ($routes as $route) {
    [$how, $path, , $right, $needs] = $route;
    $name = "$how $path";
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();
    $is("$name: nobody", 401, $code(null, $route));
    $is("$name: a stranger", 404, $code($friend, $route));
    $is("$name: administrator", true, $through($code($admin, $route)));
    // The rights the right of ours stands for, plus delete where a plan asks for both.
    $all = array_values(array_unique([...$needs, "ext.saves.$right", ...($path === '/plans' ? ['ext.saves.delete'] : [])]));
    // A new save also changes what picks the save: here a startup variable.
    $subuser($path === '/create' ? [...$all, 'ext.saves.change', 'file.create', 'startup.read', 'startup.update'] : $all);
    $is("$name: subuser with the rights", true, $through($code($friend, $route)));
    $subuser(array_values(array_diff($all, ["ext.saves.$right"])));
    $is("$name: without our right", 403, $code($friend, $route));
    $subuser(["ext.saves.$right", 'ext.saves.delete']);
    $is("$name: without the rights of the panel", 403, $code($friend, $route));
}
Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();

// Uploading and choosing the game change things when let through, so only the refusals are asked here; run.php does the rest.
foreach (['/upload', '/profile'] as $path) {
    $route = ['POST', $path, []];
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();
    $is("$path: nobody", 401, $code(null, $route));
    $is("$path: a stranger", 404, $code($friend, $route));
    $subuser(['ext.saves.view', 'file.read']);
    $is("$path: without the right", 403, $code($friend, $route));
}
$subuser(['ext.saves.view', 'ext.saves.change', 'file.read', 'file.create', 'file.update', 'startup.read']);
$is('choosing the game is the owner\'s: subuser', 403, $request($friend, 'POST', '/profile', ['game' => 'factorio'])[0]);
Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();
Server::query()->whereKey($server->id)->update(['owner_id' => $friend->id]);
$is('the owner sees', 200, $request($friend, 'GET', '/')[0]);
$is('the owner chooses a game', 200, $request($friend, 'POST', '/profile', ['game' => 'factorio'])[0]);
$is('and it is taken', 'factorio', $request($friend, 'GET', '/')[1]['profile']['id'] ?? null);
foreach (['unknown game' => ['game' => 'tetris'], 'folder that leaves' => ['own' => ['name' => 'x', 'shape' => 'folders', 'folder' => '../..']], 'our own folder' => ['own' => ['name' => 'x', 'shape' => 'folders', 'folder' => '.saves']],
    'files without an ending' => ['own' => ['name' => 'x', 'shape' => 'files', 'folder' => 'saves']], 'warn without its place' => ['own' => ['name' => 'x', 'shape' => 'folders', 'folder' => 'saves', 'warn' => 'say hi']],
    'two console lines' => ['own' => ['name' => 'x', 'shape' => 'folders', 'folder' => 'saves', 'save' => "a\nstop"]]] as $what => $body) {
    $is("profile: $what", 422, $request($friend, 'POST', '/profile', $body)[0]);
}
foreach (['nothing sent' => ['/copy', []], 'a save that is a list' => ['/delete', ['save' => ['a']]], 'a file with a path' => ['/import', ['folder' => '.saves/in-0000000000000000', 'file' => '../a.zip', 'name' => 'x']],
    'a folder that is not ours' => ['/import', ['folder' => 'saves', 'file' => 'a.zip', 'name' => 'x']], 'a plan without a rule' => ['/plans', ['degree' => 'all']],
    'a plan with a time that is none' => ['/plans', ['rule' => ['type' => 'weekly', 'weekday' => 1, 'time' => '25:00', 'zone' => 'UTC']] + $plan]] as $what => [$path, $body]) {
    $is("wrong input: $what", 422, $request($admin, 'POST', $path, $body)[0]);
}

$quiet();
DB::rollBack();
echo "$asked looked at, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
