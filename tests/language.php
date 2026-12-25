<?php

// The sentences the server answers with are in the language of who asks: the panel sets no language for its API by itself.
// Inside a test panel with the extension installed: php language.php (needs one installed server; the database is rolled back).
declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
Illuminate\Support\Facades\DB::beginTransaction();
$admin = Pterodactyl\Models\User::query()->where('root_admin', true)->firstOrFail();
$server = Pterodactyl\Models\Server::query()->whereNull('status')->first() ?? exit("no installed server on this panel\n");
$say = function (string $language, string $method, string $path, array $body = []) use ($app, $kernel, $admin, $server): string {
    $admin->forceFill(['language' => $language])->save();
    $app->forgetScopedInstances();
    app()->setLocale('en');
    $request = Illuminate\Http\Request::create("/api/client/servers/$server->uuid$path", $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $answer = $kernel->handle($request);
    $said = json_decode((string) $answer->getContent(), true);

    return $answer->getStatusCode().' '.($said['errors'][0]['detail'] ?? $said['message'] ?? '');
};
$cases = [
    'the closed folder, through the file manager' => ['GET', '/files/contents?file=%2F.saves%2Fx', []],
];
$wrong = 0;
foreach ($cases as $what => [$method, $path, $body]) {
    [$en, $ar, $de] = [$say('en', $method, $path, $body), $say('ar', $method, $path, $body), $say('de', $method, $path, $body)];
    $right = preg_match('/\p{Arabic}/u', $ar) === 1 && $de !== $en && ! str_contains($en, 'ext-');
    $wrong += $right ? 0 : 1;
    echo $right ? 'right' : 'WRONG', " $what: en \"$en\" | ar \"$ar\" | de \"$de\"\n";
}
// The one name of a game with a word in it.
foreach (['en' => ' and ', 'ar' => ' و ', 'de' => ' und ', 'fr' => ' et ', 'es' => ' y ', 'ru' => ' и ', 'zh-Hans' => ' 和 '] as $language => $word) {
    $request = Illuminate\Http\Request::create('/');
    $app->instance('request', $request);
    // Set after the request is bound: binding it puts the guard's user back.
    $request->setUserResolver(fn () => (clone $admin)->forceFill(['language' => $language]));
    $name = method_exists(Saves\Profiles::class, 'name') ? Saves\Profiles::name(Saves\Profiles::all()['terraria']) : Saves\Profiles::all()['terraria']['game'];
    $right = $name === "Terraria{$word}tModLoader";
    $wrong += $right ? 0 : 1;
    echo $right ? 'right' : 'WRONG', " the name of Terraria in $language: \"$name\"\n";
}
Illuminate\Support\Facades\DB::rollBack();
echo count($cases) + 7, " asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
