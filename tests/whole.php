<?php
// The whole server in one archive while another extension keeps a closed folder there too and says no when it is named, as Trash and Switch Game do.
// Usage, inside a test panel, after bench.php up: php whole.php
use Pterodactyl\Contracts\Files\{CompressesFiles, ListsDirectories};
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;
use Saves\{Closed, Names};

require __DIR__.'/start.php';

$end = new class implements CompressesFiles
{
    public array $got = [];

    public function compress(Server $server, ?string $root, array $files): array
    {
        abort_if(in_array('.other', $files, true), 403);
        $this->got = $files;

        return [];
    }
};
$others = new class
{
    public bool $on = true;

    public function decorate(string $what, object $inner): object
    {
        $inner = Closed::around($what, $inner);

        return ! $this->on ? $inner : new readonly class($inner) implements ListsDirectories
        {
            public function __construct(private ListsDirectories $inner) {}

            public function list(Server $server, string $directory = '/'): array
            {
                return array_values(array_filter($this->inner->list($server, $directory), fn (array $file): bool => $file['name'] !== '.other'));
            }
        };
    }
};
$app->instance(ExtensionActionDecorators::class, $others);
$node = Daemon::server($server)->files();
$made = [];
foreach ([Names::FOLDER, '.other', '2026'] as $folder) {
    if (! in_array($folder, array_column($node->getDirectory('/'), 'name'), true)) {
        $node->createDirectory($folder, '/');
        $made[] = $folder;
    }
}
$ask = function (array $files) use ($end, $server): mixed {
    $end->got = [];
    try {
        Closed::around(CompressesFiles::class, $end)->compress($server, '/', $files);
    } catch (Throwable $no) {
        return method_exists($no, 'getStatusCode') ? $no->getStatusCode() : $no->getMessage();
    }
    sort($end->got, SORT_STRING);

    return $end->got;
};
try {
    $all = array_column($node->getDirectory('/'), 'name');
    $open = array_values(array_diff($all, [Names::FOLDER, '.other']));
    sort($open, SORT_STRING);
    foreach ([['.'], ['/'], ['2026', '.']] as $files) {
        $is('the whole server beside another closed folder: '.json_encode($files), $open, $ask($files));
    }
    $is('one folder is asked as it is', ['2026'], $ask(['2026']));
    $is('our folder by name', 403, $ask([Names::FOLDER]));
    $is('the folder of the other one by name', 403, $ask(['.other']));
    // Nobody else is there: its folder is a folder like any other. Ours still stays out.
    $others->on = false;
    $is('a folder nobody closes is not left out', 403, $ask(['.']));
} finally {
    $made === [] || $node->deleteFiles('/', $made);
}
echo "$asked asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
