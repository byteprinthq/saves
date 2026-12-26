<?php

declare(strict_types=1);

namespace Saves;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;
use Throwable;

/** The files of one server, through its node. Paths start at the folder of the server, without a slash in front. */
final class Files
{
    /** Names per request to the node. */
    private const int SOME = 200;

    /** A folder with more entries, or with a longer answer about them, is not listed: the panel would run out of memory. */
    private const int ENTRIES = 50_000;

    private const int ANSWER = 24_000_000;

    /** More files than this below one place are not handled. */
    private const int BELOW = 100_000;

    private readonly FilesClient $files;

    /** @var array<string, true> folders that were seen */
    private array $known = [];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @return array<string, array{size: int, changed: int, folder: bool}> name => facts, without links; empty when the folder is not there */
    public function in(string $folder): array
    {
        return $this->each($folder, fn (array $file): array => ['size' => (int) ($file['size'] ?? 0), 'changed' => (int) strtotime((string) ($file['modified'] ?? '')), 'folder' => (bool) ($file['directory'] ?? false)]);
    }

    /** Only the names, for a sixth of the memory: a folder of 20,000 files is listed several times in one turn. @return array<string, true> */
    public function names(string $folder): array
    {
        return $this->each($folder, fn (): bool => true);
    }

    /**
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $what
     * @return array<string, T> by name, without links; empty when the folder is not there
     */
    private function each(string $folder, callable $what): array
    {
        if ($folder !== '' && ! $this->there($folder)) {
            return [];
        }
        try {
            $answer = $this->listing($folder);
        } catch (DaemonConnectionException $problem) {
            if (self::away($problem)) {
                throw $problem;
            }
            if (in_array($problem->getStatusCode(), [400, 404], true)) {
                return [];
            }
            // Wings answers a folder that is not there with a plain 500. Whether it is there, the folder above says.
            if ($folder !== '' && ! ($this->in(self::parent($folder))[basename($folder)]['folder'] ?? false)) {
                return [];
            }
            throw $problem;
        }
        $all = [];
        $seen = 0;
        // One entry after the other: all of them at once need many times the memory of the answer. Inside a name a quote is always
        // written as \", so `},{"` only stands between two entries.
        $end = strrpos($answer, '}');
        for ($start = strpos($answer, '{'); $start !== false && $end !== false; $start = $next === false ? false : $next + 2) {
            $next = strpos($answer, '},{"', $start);
            $file = json_decode(substr($answer, $start, ($next === false ? $end : $next) - $start + 1), true, 8);
            if (! is_array($file) || ! is_string($file['name'] ?? null)) {
                throw new Refused('node');
            }
            throw_if(++$seen > self::ENTRIES, Refused::class, 'crowded');
            if (! ($file['symlink'] ?? false)) {
                $all[$file['name']] = $what($file);
            }
            if ($file['directory'] ?? false) {
                $this->known[ltrim("$folder/$file[name]", '/')] = true;
            }
        }

        return $all;
    }

    /**
     * The names at the top of the server as its file manager shows them: without our folder, and without those other extensions close, which
     * would refuse an archive with their folder in it. Listed our own way: the panel's runs out of memory in a folder with very many entries.
     *
     * @return list<string>
     */
    public function top(): array
    {
        $light = new class($this) implements ListsDirectories
        {
            public function __construct(private Files $files) {}

            public function list(Server $server, string $directory = '/'): array
            {
                $all = [];
                foreach ($this->files->in(trim($directory, '/')) as $name => $file) {
                    $all[] = ['name' => (string) $name, 'size' => $file['size'], 'directory' => $file['folder'], 'file' => ! $file['folder'], 'symlink' => false];
                }

                return $all;
            }
        };

        return array_column(app(ExtensionActionDecorators::class)->decorate(ListsDirectories::class, $light)->list($this->server), 'name');
    }

    /** The answer of the node as it is. The panel's own way checks every entry and dies at about 11,000 of them. */
    private function listing(string $folder): string
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => '/'.$folder], 'stream' => true])->toPsrResponse()->getBody();
        $all = '';
        try {
            while (! $body->eof()) {
                $all .= $body->read(262_144);
                throw_if(strlen($all) > self::ANSWER, Refused::class, 'crowded');
            }
        } finally {
            $body->close();
        }

        return $all;
    }

    /** The node could not be reached, as opposed to having answered with a no. */
    public static function away(Throwable $problem): bool
    {
        for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
            if ($deep instanceof ConnectionException || $deep instanceof ConnectException) {
                return true;
            }
        }

        return $problem instanceof DaemonConnectionException && in_array($problem->getStatusCode(), [502, 503, 504], true);
    }

    /** Asked before a folder is looked into: Wings writes an error into its log for each one that is not there. */
    private function there(string $folder): bool
    {
        return isset($this->known[$folder]) || ($this->in(self::parent($folder))[basename($folder)]['folder'] ?? false);
    }

    /** @return array{size: int, changed: int, folder: bool}|null */
    public function facts(string $path): ?array
    {
        return $this->in(self::parent($path))[basename($path)] ?? null;
    }

    /** Which of these are there. Each folder is asked once. @param list<string> $paths @return array<string, bool> */
    public function are(array $paths): array
    {
        $known = [];
        $all = [];
        foreach ($paths as $path) {
            $folder = self::parent($path);
            $all[$path] = isset(($known[$folder] ??= $this->names($folder))[basename($path)]);
        }

        return $all;
    }

    /**
     * All files below each of these paths: "" for the path itself when it is a file, "/region/r.0.0.mca" below a folder.
     *
     * @param  list<string>  $paths
     * @return list<array<string, array{0: int, 1: int}>> size and time, in the order of $paths
     */
    public function tree(array $paths): array
    {
        $known = [];
        $all = [];
        $below_all = 0;
        foreach ($paths as $path) {
            $folder = self::parent($path);
            $one = ($known[$folder] ??= $this->in($folder))[basename($path)] ?? null;
            $found = [];
            $open = $one !== null && $one['folder'] ? [''] : [];
            if ($one !== null && ! $one['folder']) {
                $found[''] = [$one['size'], $one['changed']];
            }
            while (($below = array_shift($open)) !== null) {
                foreach ($this->in($path.$below) as $name => $file) {
                    if ($file['folder']) {
                        $open[] = "$below/$name";
                    } else {
                        throw_if(++$below_all > self::BELOW, Refused::class, 'crowded');
                        $found["$below/$name"] = [$file['size'], $file['changed']];
                    }
                }
            }
            $all[] = $found;
        }

        return $all;
    }

    public function text(string $path, int $largest = 4_000_000): string
    {
        return $this->files->getContent('/'.$path, $largest);
    }

    /** The first bytes of a file. The rest is never fetched. */
    public function head(string $path, int $bytes): string
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'stream' => true])->toPsrResponse()->getBody();
        $all = '';
        while (strlen($all) < $bytes && ! $body->eof() && ($more = $body->read($bytes - strlen($all))) !== '') {
            $all .= $more;
        }
        $body->close();

        return $all;
    }

    /** Hands a file over piece by piece, without keeping it. */
    public function pour(string $path, Closure $take, int $seconds = 240): void
    {
        $body = $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'stream' => true, 'timeout' => $seconds])->toPsrResponse()->getBody();
        $until = time() + $seconds;
        try {
            while (! $body->eof()) {
                if (($more = $body->read(262_144)) !== '') {
                    $take($more);
                }
                throw_if(time() > $until, Refused::class, 'slow');
            }
        } finally {
            $body->close();
        }
    }

    /**
     * Brings a file here, gives it to $look and throws it away.
     *
     * @template T
     *
     * @param  callable(string): T  $look
     * @return T
     */
    public function borrow(string $path, callable $look): mixed
    {
        $here = tempnam(sys_get_temp_dir(), 'saves');
        try {
            $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'sink' => $here, 'timeout' => 120]);

            return $look($here);
        } finally {
            @unlink($here);
        }
    }

    public function write(string $path, string $content): void
    {
        $this->files->putContent('/'.$path, $content);
    }

    public function folder(string $path): void
    {
        if ($path !== '') {
            $this->files->createDirectory($path, '/');
            $this->known[$path] = true;
        }
    }

    /**
     * Moves files and folders. What is moved already is left alone, so it can run again after a break. Nothing is ever written over.
     *
     * @param  list<array{0: string, 1: string}>  $pairs  from, to
     */
    public function move(array $pairs): void
    {
        $known = [];
        $list = function (string $folder) use (&$known): array {
            return $known[$folder] ??= $this->in($folder);
        };
        $todo = [];
        foreach ($pairs as [$from, $to]) {
            $here = isset($list(self::parent($from))[basename($from)]);
            $there = isset($list(self::parent($to))[basename($to)]);
            if ($here && $there) {
                throw new Refused('exists', $to);
            }
            if (! $here && ! $there) {
                throw new Refused('lost', $from);
            }
            if ($here) {
                $todo[] = [$from, $to];
            }
        }
        foreach (array_unique(array_map(fn (array $pair): string => self::parent($pair[1]), $todo)) as $folder) {
            $this->folder($folder);
        }
        foreach (array_chunk($todo, self::SOME) as $some) {
            $this->files->renameFiles('/', array_map(fn (array $pair): array => ['from' => $pair[0], 'to' => $pair[1]], $some));
        }
        // The node says nothing about a file it could not move.
        $known = [];
        foreach ($todo as [$from, $to]) {
            if (! isset($list(self::parent($to))[basename($to)])) {
                throw new Refused('lost', $from);
            }
        }
    }

    /**
     * What of a round was really moved, turned around: from where it is now to where it was. What still lies in our own folder did not move, whatever
     * stands at its goal.
     *
     * @param  list<array{0: string, 1: string}>  $pairs  as they were given to move()
     * @return list<array{0: string, 1: string}>
     */
    public function moved(array $pairs): array
    {
        $is = $this->are(array_merge([], ...$pairs));

        return array_values(array_map(fn (array $pair): array => [$pair[1], $pair[0]], array_filter($pairs, fn (array $pair): bool => $is[$pair[1]] && ! (str_starts_with($pair[0], Names::FOLDER.'/') && $is[$pair[0]]))));
    }

    /**
     * Puts new files in the place of old ones by moving only: nothing is written over, so a full disk or a break in the middle never leaves half a file.
     * Can run again after a break.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $files  the place, where the old one goes, where the new one waits
     */
    public function swap(array $files): void
    {
        $is = $this->are(array_merge([], ...$files));
        $this->move(array_values(array_map(fn (array $one): array => [$one[0], $one[1]], array_filter($files, fn (array $one): bool => ! $is[$one[1]]))));
        $this->move(array_values(array_map(fn (array $one): array => [$one[2], $one[0]], array_filter($files, fn (array $one): bool => $is[$one[2]]))));
    }

    /** The way back: the old files stand in their places again. @param list<array{0: string, 1: string}> $files the place, where the old one lies */
    public function unswap(array $files): void
    {
        $is = $this->are(array_merge([], ...$files));
        $files = array_values(array_filter($files, fn (array $one): bool => $is[$one[1]]));
        if (($new = array_values(array_filter(array_column($files, 0), fn (string $place): bool => $is[$place]))) !== []) {
            $this->remove(...$new);
        }
        $this->move(array_map(fn (array $one): array => [$one[1], $one[0]], $files));
    }

    /** The name Wings gives a copy: "a.b.mca" becomes "a.b copy.mca". @param array<string, mixed> $here */
    public static function copyName(string $name, array $here): string
    {
        $dot = strrpos($name, '.');
        $end = $dot === false ? '' : substr($name, $dot);
        $start = $dot === false ? $name : substr($name, 0, $dot);
        if (str_ends_with($start, '.tar')) {
            $end = '.tar'.$end;
            $start = substr($start, 0, -4);
        }
        for ($n = 0; $n < 50; $n++) {
            $copy = $start.' copy'.($n > 0 ? " $n" : '').$end;
            if (! isset($here[$copy])) {
                return $copy;
            }
        }
        throw new Refused('copy', $name);
    }

    /** Renames without looking first or after: for a step that has listed the folders itself. @param list<array{0: string, 1: string}> $pairs from, to */
    public function rename(array $pairs): void
    {
        foreach (array_chunk($pairs, self::SOME) as $some) {
            $this->files->renameFiles('/', array_map(fn (array $pair): array => ['from' => $pair[0], 'to' => $pair[1]], $some));
        }
    }

    /** Copies a file beside itself, under the name copyName() says. */
    public function duplicate(string $path): void
    {
        $this->files->copyFile('/'.$path);
    }

    public function remove(string ...$paths): void
    {
        foreach (array_chunk(array_values($paths), self::SOME) as $some) {
            $this->files->deleteFiles('/', $some);
        }
    }

    /** Packs folders into an archive in $into and says its name, or null when the node still works on it. @param list<string> $names */
    public function pack(string $root, array $names, int $seconds): ?string
    {
        return $this->patient(fn (): ?string => $this->node()->request('POST', "/api/servers/{$this->server->uuid}/files/compress", ['json' => ['root' => '/'.$root, 'files' => $names], 'timeout' => $seconds])->json('name'));
    }

    /** True when it is unpacked, false when the node still works on it. */
    public function unpack(string $archive, string $into, int $seconds): bool
    {
        return $this->patient(function () use ($archive, $into, $seconds): string {
            $this->node()->request('POST', "/api/servers/{$this->server->uuid}/files/decompress", ['json' => ['root' => '/'.$into, 'file' => str_repeat('../', substr_count($into, '/') + 1).$archive], 'timeout' => $seconds]);

            return 'done';
        }) !== null;
    }

    /** The node goes on by itself when nobody waits any longer. A connection that ended early is therefore no failure, an answer is. */
    private function patient(Closure $ask): ?string
    {
        try {
            return $ask();
        } catch (DaemonConnectionException $problem) {
            for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
                if (str_contains($deep->getMessage(), 'cURL error 28')) {
                    return null;
                }
            }
            throw $problem;
        }
    }

    /** The disk of the server or of the node is full. */
    public static function full(\Throwable $problem): bool
    {
        for ($deep = $problem; $deep !== null; $deep = $deep->getPrevious()) {
            if (preg_match('/disk space|not enough space|no space left/i', $deep->getMessage())) {
                return true;
            }
        }

        return false;
    }

    public static function parent(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? '' : substr($path, 0, $cut);
    }

    /** A node that does not answer is no failure of ours: the panel would show the extension as broken. Everything else is reported. */
    public static function note(Throwable $problem): void
    {
        $problem instanceof DaemonConnectionException ? Log::warning('saves: the node did not answer. '.$problem->getMessage()) : report($problem);
    }

    private function node(): DaemonConnection
    {
        return DaemonConnection::forNode($this->server->node);
    }
}
