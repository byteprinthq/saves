<?php
// What run.php and ask.php share: the panel, the test server and a way to ask a route as somebody.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, User};

require '/app/vendor/autoload.php';
require __DIR__.'/own.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if ($code !== null) { $app['translator']->addNamespace('ext-saves', "$code/resources/lang"); }
// A queue or console worker has a request to look at; a script like this one has to be given it.
$app->instance('request', Request::create('/'));
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
config(['cache.limiter' => 'array']);
$server = Server::query()->where('name', 'savex-bench')->firstOrFail();
$admin = User::query()->where('username', 'admin')->firstOrFail();
$request = function (?User $user, string $how, string $path, array $body = []) use ($app, $kernel, $server): array {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/saves$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
        content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    if ($user) { $app['auth']->guard('web')->setUser($user->fresh()); }
    $a = $kernel->handle($r);

    return [$a->getStatusCode(), json_decode($a->getContent(), true)];
};
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
// A "no" to a person is no failure: nothing of ours may stand in the log as one (RULES-FOR-AGENTS.md).
$since = '['.now()->format('Y-m-d H:i:s');
$quiet = function () use ($since, $is): void {
    $found = [];
    $log = fopen(storage_path('logs/laravel-'.now()->format('Y-m-d').'.log'), 'r');
    while ($log !== false && ($line = fgets($log)) !== false) {
        if (substr($line, 0, 20) >= $since && preg_match('/Failed to load .{0,3}saves/', $line)) { $found[] = substr($line, 0, 200); }
    }
    $is('no failure of ours in the log', [], array_slice($found, 0, 3));
};
