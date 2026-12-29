<?php
// The parts that need no server: profiles, settings files, names, what is found in an archive, save headers.
// And Plans, with a stand-in for it. Writes nothing. Run in a panel with the extension: php units.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
$code = getenv('SAVEX') ?: '/app/extensions/saves';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Saves\\') && is_file($f = "$code/php/".substr($c, 6).'.php') ? require $f : null, true, true);
eval('namespace Plans; class Plans { public static function open($e, $s): bool { return $GLOBALS["open"]; } public static function limit($e, $s, $k): mixed { return $GLOBALS["wire"][$k] ?? null; } }');
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['enabled'] = [];
$app->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, new class extends Pterodactyl\Services\Extensions\ExtensionRepository
{
    public function __construct() {}
    public function enabled(): Illuminate\Support\Collection { return collect($GLOBALS['enabled']); }
});

use Saves\{Allowed, Found, Names, Profiles, Refused, Setting, Versions};

$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$refusal = function (callable $do): string { try { $do(); return 'let through'; } catch (Refused $no) { return $no->getMessage(); } };

// Every "no" and every note the code can give has its sentence, in every language.
$said = ['stuck', 'left', 'half', 'no_answer'];
foreach (glob("$code/php/*.php") as $file) {
    preg_match_all("/(?:Refused::class, |new Refused\(|this->(?:give|over)\(\$job, (?:'failed', )?|\$note = )'([a-z_]+)'/", file_get_contents($file), $found);
    $said = [...$said, ...$found[1]];
}
$said = array_values(array_diff(array_unique($said), ['failed', 'ok', 'cancelled', 'late', 'rights', 'closed']));
foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh', 'zh-Hans'] as $language) {
    $stops = (require "$code/resources/lang/$language/ui.php")['stops'];
    $is("$language: every answer has its words", [], array_values(array_filter($said, fn (string $word): bool => ! isset($stops[$word]))));
}

$all = Profiles::all();
$is('thirteen games', 13, count($all));
foreach ($all as $id => $one) {
    $is("$id: the start pattern is a pattern", true, @preg_match('~'.$one['invocation'].'~i', '') !== false);
    $is("$id: says where it was read", true, ($one['sources'] ?? []) !== []);
}
foreach (['./PalServer.sh -port=8211' => 'palworld', './valheim_server.x86_64 -world x' => 'valheim', 'mono TerrariaServer.exe' => 'terraria', './7DaysToDieServer.x86_64' => '7dtd',
    './factorio --start-server' => 'factorio', 'wine enshrouded_server.exe' => 'enshrouded', './dontstarve_dedicated_server_nullrenderer -cluster x' => 'dst',
    'java -Xmx4G -jar server.jar' => null, 'node index.js' => null] as $line => $want) {
    $is("recognised: $line", $want, Profiles::detect($line));
}
$is('rust is elsewhere', 'rust', Profiles::elsewhere('./RustDedicated -batchmode'));
$is('factorio has a page of its own', 'factorio', Profiles::elsewhere('./bin/x64/factorio --port 34197 --start-server saves/world.zip'));
$is('nothing is kept in the folder of Factorio', false, \Saves\Names::path('.factorio/job.sh'));

$ini = "[x]\r\n; DedicatedServerName=old\r\nDedicatedServerName=AAA\r\nOther = 1\r\n";
$is('ini read', 'AAA', Setting::read('ini', $ini, 'DedicatedServerName'));
$is('ini keeps every other byte', str_replace('=AAA', '=BBB', $ini), Setting::write('ini', $ini, 'DedicatedServerName', 'BBB'));
$is('ini cannot smuggle a line', 0, substr_count((string) Setting::write('ini', $ini, 'DedicatedServerName', "B\r\nEvil=1"), "\nEvil="));
$xml = "<a>\n<!-- <property name=\"GameName\" value=\"no\"/> -->\n<property name=\"GameName\"  value=\"My &amp; Co\" />\n</a>";
$is('xml read skips the comment', 'My & Co', Setting::read('xml', $xml, 'GameName'));
$new = (string) Setting::write('xml', $xml, 'GameName', 'A"<b>');
$is('xml escapes', 'A"<b>', Setting::read('xml', $new, 'GameName'));
$is('xml comment untouched', true, str_contains($new, 'value="no"'));
$is('not there, not guessed', null, Setting::write('xml', $xml, 'GameWorld', 'x'));
$json = '{ "save": "a\\"b", "n": 1 }';
$is('json read', 'a"b', Setting::read('json', $json, 'save'));
$is('json write', '{ "save": "c/d", "n": 1 }', Setting::write('json', $json, 'save', 'c/d'));

foreach (['My World' => true, 'عالمي' => true, '世界' => true, '../x' => false, 'a/b' => false, '.hidden' => false, 'x"; rm' => false, '' => false, str_repeat('a', 49) => false] as $name => $want) {
    $is("name $name", $want, Names::good((string) $name));
}
$is('two parts', true, Names::good('Navezgane/MyGame', true));
foreach (['saves' => true, '.config/unity3d/x' => true, '../x' => false, '/etc' => false, 'a//b' => false, '.saves/x' => false, 'a/*' => false] as $path => $want) {
    $is("path $path", $want, Names::path((string) $path));
}

$is('one file set, wherever it lies', [['x/y/Mine.fwl', 'w/N.fwl'], ['x/y/Mine.db', 'w/N.db']], Found::match($all['valheim'], ['x/y/Mine.fwl', 'x/y/Mine.db', 'readme.txt'], ['x', 'x/y'], 'N', 'w'));
$is('two sets refused', 'many', $refusal(fn () => Found::match($all['valheim'], ['a.fwl', 'b.fwl'], [], 'N', 'w')));
$is('folder with its marker', [['backup2/ABC', 'r/N']], Found::match($all['palworld'], ['backup2/ABC/Level.sav', 'backup2/ABC/Players/1.sav'], ['backup2', 'backup2/ABC'], 'N', 'r'));
$is('no marker', 'no_save', $refusal(fn () => Found::match($all['palworld'], ['ABC/x.sav'], ['ABC'], 'N', 'r')));
$is('world and save', [['Navezgane/G', 'r/N/M']], Found::match($all['7dtd'], ['Navezgane/G/main.ttw'], ['Navezgane', 'Navezgane/G'], 'N/M', 'r'));
$is('fixed place from its last folder', [['savegame', 'saves-shelf/N/savegame']], Found::match($all['enshrouded'], ['savegame/3ad'], ['savegame'], 'N', ''));

$head = pack('V3', 13, 46, 273254).pack('l', 8)."mapname\0".pack('l', 1)."\0".pack('l', 5)."Home\0".pack('V', 7200);
$is('satisfactory header', ['version' => 'build 273254', 'name' => 'Home', 'hours' => 2.0], Versions::read('satisfactory', $head));
$is('satisfactory rubbish', null, Versions::read('satisfactory', str_repeat("\xff", 64)));
$is('satisfactory too short', null, Versions::read('satisfactory', 'abc'));
$is('mindustry header', ['version' => 'format 7'], Versions::read('mindustry', gzcompress('MSAV'.pack('N', 7).str_repeat('x', 100))));
$is('mindustry rubbish', null, Versions::read('mindustry', 'not zlib at all'));

// Plans
$server = new Pterodactyl\Models\Server;
$server->forceFill(['id' => 987654321, 'uuid' => '00000000-0000-4000-8000-00000000wire', 'egg_id' => 1]);
$limits = json_decode((string) file_get_contents("$code/plans.json"), true)['limits'];
$is('without Plans: open', true, Allowed::open($server));
foreach ($limits as $key => $one) { $is("without Plans the default of $key", $one['default'], Allowed::limit($server, $key, $one['default'])); }
$GLOBALS['enabled'] = ['plans' => true];
$GLOBALS['wire'] = ['saves' => 2, 'upload' => 50, 'download' => false, 'planned' => 0];
$GLOBALS['open'] = true;
$is('the plan decides', [2, 50, false, 0], array_map(fn (string $key) => Allowed::limit($server, $key, $limits[$key]['default']), ['saves', 'upload', 'download', 'planned']));
$GLOBALS['open'] = false;
$is('closed', false, Allowed::open($server));

// The link to another extension's page stands only where that extension is there and switched on.
$real = Pterodactyl\Facades\Extensions::getFacadeRoot();
Pterodactyl\Facades\Extensions::swap(new class
{
    public function enabled(): Illuminate\Support\Collection
    {
        return collect(['arktools' => true]);
    }

    public function isAvailable(string $id): bool
    {
        return $id === 'arktools';
    }
});
$page = new ReflectionMethod(Saves\SavesController::class, 'page_of');
$controller = (new ReflectionClass(Saves\SavesController::class))->newInstanceWithoutConstructor();
foreach (['rusttools' => null, 'factorio' => null, 'arktools' => 'ark'] as $extension => $want) {
    $is("the page of $extension", $want, $page->invoke($controller, $extension));
}
Pterodactyl\Facades\Extensions::swap($real);

// The queue of a panel may take 128 MB, and with many extensions it holds 80 before it begins.
exec(PHP_BINARY.' -d memory_limit=128M '.__DIR__.'/memory.php '.escapeshellarg(dirname((string) (new ReflectionClass(\Saves\Entries::class))->getFileName())).' 2>&1', $memory, $ended);
$is('a large zip in a queue that is nearly full: '.implode(' ', $memory), 0, $ended);

echo "$asked looked at, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
