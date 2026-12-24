<?php
// Makes a pretended game server of its own for the tests, or takes it away again. Usage, inside a test panel: php bench.php up|down
// The egg starts the pretended game of the bench; the startup line decides which game Saves takes it for.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Models\{Allocation, Egg, EggVariable, Server, User};
use Pterodactyl\Contracts\Servers\DeletesServers;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Kernel::class)->bootstrap();

if (($argv[1] ?? '') === 'down') {
    foreach (Server::query()->where('name', 'savex-bench')->get() as $server) { app(DeletesServers::class)->withForce()->delete($server); }
    Egg::query()->where('name', 'Saves test')->each(fn (Egg $egg) => $egg->delete());
    exit("gone\n");
}
$egg = Egg::query()->where('name', 'Saves test')->first();
if (! $egg) {
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    $egg->uuid = (string) Str::uuid();
    $egg->name = 'Saves test';
    $egg->startup = 'python /game.py valheim_server';
    $egg->save();
}
foreach (['WORLD' => 'Dedicated', 'SAVE_NAME' => 'alpha'] as $name => $value) {
    EggVariable::query()->where(['egg_id' => $egg->id, 'env_variable' => $name])->exists() || EggVariable::query()->forceCreate(['egg_id' => $egg->id, 'name' => $name, 'description' => '', 'env_variable' => $name, 'default_value' => $value,
        'user_viewable' => true, 'user_editable' => true, 'rules' => 'required|string|max:40']);
}
if (! Server::query()->where('name', 'savex-bench')->exists()) {
    app(CreatesServers::class)->create(['name' => 'savex-bench', 'description' => '', 'owner_id' => User::query()->where('username', 'admin')->value('id'), 'egg_id' => $egg->id,
        'image' => '~byteprint-game:1', 'startup' => 'python /game.py valheim_server', 'environment' => ['WORLD' => 'Dedicated', 'SAVE_NAME' => 'alpha'],
        'memory' => 256, 'swap' => 0, 'disk' => 1000, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 1,
        'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
}
// Every route says 409 while the node is still installing a new server.
for ($i = 0; $i < 120 && Server::query()->where('name', 'savex-bench')->value('status') !== null; $i++) {
    sleep(2);
}
echo Server::query()->where('name', 'savex-bench')->value('uuidShort'), "\n";
