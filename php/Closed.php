<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Routing\Events\RouteMatched;
use Pterodactyl\Contracts\Files;
use Pterodactyl\Http\Controllers\Api\Client\Servers\FileController;
use Pterodactyl\Models\Server;

/**
 * What waits to come back has rights and a page of its own, so the file manager neither shows the folder nor takes its path: not to look, not to take
 * something out, not to put something in. Around each thing the file manager can do stands one of the small classes below.
 */
final class Closed
{
    public const array ACTIONS = [
        Files\ChangesFilePermissions::class, Files\CompressesFiles::class, Files\CopiesFiles::class, Files\CreatesDirectories::class, Files\DecompressesFiles::class, Files\DeletesFiles::class,
        Files\ListsDirectories::class, Files\PullsFiles::class, Files\ReadsFileContents::class, Files\RenamesFiles::class, Files\WritesFileContents::class,
    ];

    public static function check(mixed ...$parts): void
    {
        $path = self::clean(...$parts);
        abort_if($path === Names::FOLDER || str_starts_with($path, Names::FOLDER.'/'), 403, (string) trans('ext-saves::settings.closed', [], request()->user()?->language));
    }

    /** A download is a signed address, which the panel makes without asking any of the actions. */
    public static function download(RouteMatched $event): void
    {
        $file = $event->request->input('file');
        if (is_string($file) && $event->route->getActionName() === FileController::class.'@download') {
            // The panel decodes the path once more before it signs it.
            self::check(rawurldecode($file));
        }
    }

    public static function clean(mixed ...$parts): string
    {
        $path = [];
        foreach (explode('/', implode('/', array_map(fn (mixed $part): string => is_scalar($part) ? (string) $part : '', $parts))) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return implode('/', $path);
    }

    public static function around(string $action, object $inner): object
    {
        return match ($action) {
            Files\ChangesFilePermissions::class => new readonly class($inner) implements Files\ChangesFilePermissions
            {
                public function __construct(private Files\ChangesFilePermissions $inner) {}

                public function change(Server $server, ?string $root, array $files): void
                {
                    array_walk($files, fn (mixed $file) => Closed::check($root, $file['file'] ?? ''));
                    $this->inner->change($server, $root, $files);
                }
            },
            Files\CompressesFiles::class => new readonly class($inner) implements Files\CompressesFiles
            {
                public function __construct(private Files\CompressesFiles $inner) {}

                public function compress(Server $server, ?string $root, array $files): array
                {
                    array_walk($files, fn (mixed $file) => Closed::check($root, $file));
                    // The whole server in one archive has the folder in it, so its files are named one by one.
                    if (array_any($files, fn (mixed $file): bool => Closed::clean($root, $file) === '')) {
                        // Listed our own way: the panel's runs out of memory in a folder with very many entries.
                        [$root, $files] = ['/', array_map(strval(...), array_keys((new \Saves\Files($server))->in('')))];
                    }

                    return $this->inner->compress($server, $root, $files);
                }
            },
            Files\CopiesFiles::class => new readonly class($inner) implements Files\CopiesFiles
            {
                public function __construct(private Files\CopiesFiles $inner) {}

                public function copy(Server $server, string $location): void
                {
                    Closed::check($location);
                    $this->inner->copy($server, $location);
                }
            },
            Files\CreatesDirectories::class => new readonly class($inner) implements Files\CreatesDirectories
            {
                public function __construct(private Files\CreatesDirectories $inner) {}

                public function create(Server $server, string $name, string $root): void
                {
                    Closed::check($root, $name);
                    $this->inner->create($server, $name, $root);
                }
            },
            Files\DecompressesFiles::class => new readonly class($inner) implements Files\DecompressesFiles
            {
                public function __construct(private Files\DecompressesFiles $inner) {}

                public function decompress(Server $server, ?string $root, string $file): void
                {
                    Closed::check($root);
                    Closed::check($root, $file);
                    $this->inner->decompress($server, $root, $file);
                }
            },
            Files\DeletesFiles::class => new readonly class($inner) implements Files\DeletesFiles
            {
                public function __construct(private Files\DeletesFiles $inner) {}

                public function delete(Server $server, ?string $root, array $files): void
                {
                    array_walk($files, fn (mixed $file) => Closed::check($root, $file));
                    $this->inner->delete($server, $root, $files);
                }
            },
            Files\ListsDirectories::class => new readonly class($inner) implements Files\ListsDirectories
            {
                public function __construct(private Files\ListsDirectories $inner) {}

                public function list(Server $server, string $directory = '/'): array
                {
                    Closed::check($directory);
                    $files = $this->inner->list($server, $directory);

                    return Closed::clean($directory) !== '' ? $files : array_values(array_filter($files, fn (array $file): bool => $file['name'] !== Names::FOLDER));
                }
            },
            Files\PullsFiles::class => new readonly class($inner) implements Files\PullsFiles
            {
                public function __construct(private Files\PullsFiles $inner) {}

                public function pull(Server $server, string $url, ?string $directory, array $options): void
                {
                    Closed::check($directory);
                    Closed::check($directory, $options['filename'] ?? '');
                    $this->inner->pull($server, $url, $directory, $options);
                }
            },
            Files\ReadsFileContents::class => new readonly class($inner) implements Files\ReadsFileContents
            {
                public function __construct(private Files\ReadsFileContents $inner) {}

                public function read(Server $server, string $path, ?int $maxBytes = null): string
                {
                    Closed::check($path);

                    return $this->inner->read($server, $path, $maxBytes);
                }
            },
            Files\RenamesFiles::class => new readonly class($inner) implements Files\RenamesFiles
            {
                public function __construct(private Files\RenamesFiles $inner) {}

                public function rename(Server $server, ?string $root, array $files): void
                {
                    array_walk($files, function (mixed $file) use ($root): void {
                        Closed::check($root, $file['from'] ?? '');
                        Closed::check($root, $file['to'] ?? '');
                    });
                    $this->inner->rename($server, $root, $files);
                }
            },
            Files\WritesFileContents::class => new readonly class($inner) implements Files\WritesFileContents
            {
                public function __construct(private Files\WritesFileContents $inner) {}

                public function write(Server $server, string $path, string $contents): void
                {
                    Closed::check($path);
                    $this->inner->write($server, $path, $contents);
                }
            },
        };
    }
}
