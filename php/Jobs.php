<?php

declare(strict_types=1);

namespace Saves;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * What the things somebody can do are made of: which files are moved or copied, which setting changes. Used by the page and by the plans.
 * Call it inside Alone, so that two cannot plan on the same files.
 */
final class Jobs
{
    public readonly Files $files;

    public readonly Own $own;

    /** @var array<string, mixed>|null */
    public readonly ?array $profile;

    private ?array $saves = null;

    /** @var array<string, int>|null */
    private ?array $halves = null;

    public function __construct(public readonly Server $server)
    {
        $this->files = new Files($server);
        $this->own = Own::for($server);
        $this->profile = Profiles::of($server, $this->own);
    }

    /** @return array<string, array{name: string, base: string, paths: list<string>, shelved: bool}> */
    public function saves(): array
    {
        // What is only half there is not shown: a copy or an import that runs, or one that could not be taken back.
        return $this->saves ??= $this->profile === null ? [] : array_diff_key(Shelf::all($this->profile, $this->files), $this->halves());
    }

    /** @return array<string, int> */
    private function halves(): array
    {
        return $this->halves ??= Job::halves($this->server, $this->files);
    }

    public function save(string $name): array
    {
        return $this->saves()[$name] ?? throw new Refused('gone');
    }

    public function root(): string
    {
        return Shelf::root($this->profile, $this->files);
    }

    /**
     * The setting that picks the save, as this server has it. Null when the game has none, or it is not where it is known to be.
     *
     * @return array{spec: array<string, mixed>, raw: list<string>, value: string}|null
     */
    public function setting(): ?array
    {
        foreach ($this->profile['active'] ?? [] as $way) {
            if (isset($way['var'])) {
                $variable = $this->server->variables()->where('env_variable', $way['var'])->first();
                if ($variable === null) {
                    continue;
                }
                $raw = [(string) ($variable->server_value ?? $variable->default_value)];

                return ['spec' => ['var' => $way['var']], 'raw' => $raw, 'value' => self::plain($this->profile, $raw, $way)];
            }
            if ($this->files->facts($way['file']) === null) {
                continue;
            }
            $content = $this->files->text($way['file']);
            $keys = (array) $way['key'];
            $raw = array_map(fn (string $key): ?string => Setting::read($way['format'], $content, $key), $keys);
            if (in_array(null, $raw, true)) {
                continue;
            }

            return ['spec' => ['file' => $way['file'], 'format' => $way['format'], 'keys' => $keys, 'path' => $way['path'] ?? false], 'raw' => $raw, 'value' => self::plain($this->profile, $raw, $way)];
        }

        return null;
    }

    /** @param list<string> $raw */
    private static function plain(array $profile, array $raw, array $way): string
    {
        $value = implode('/', $raw);
        if ($way['path'] ?? false) {
            $value = basename(str_replace('\\', '/', $value));
        }
        foreach ($profile['main'] as $ending) {
            if (str_ends_with($value, ".$ending")) {
                return substr($value, 0, -strlen($ending) - 1);
            }
        }

        return $value;
    }

    /** What to write so that the server takes $name, in the way the old value was written. */
    public function picking(string $name): array
    {
        $setting = $this->setting() ?? throw new Refused('setting');
        $old = $setting['raw'];
        if (count($old) > 1) {
            $new = explode('/', $name);
            throw_if(count($new) !== count($old), Refused::class, 'name');
        } else {
            $new = [$name];
            foreach ($this->profile['main'] as $ending) {
                if (str_ends_with($old[0], ".$ending") || ($setting['spec']['path'] ?? false)) {
                    $new = ["$name.$ending"];
                }
            }
            if ($setting['spec']['path'] ?? false) {
                $folder = str_contains($old[0], '/') ? dirname($old[0]) : rtrim('/home/container/'.$this->root(), '/');
                $new = ["$folder/$new[0]"];
            }
        }

        return $setting['spec'] + ['old' => $old, 'new' => $new];
    }

    /** Whether this save is the one the server takes. Null: nobody can tell from outside. */
    public function inUse(array $save): ?bool
    {
        if ($this->profile['shape'] === 'fixed') {
            return ! $save['shelved'];
        }
        $setting = $this->setting();

        return $setting === null ? null : $setting['value'] === $save['name'];
    }

    public function state(): string
    {
        return (string) (json_decode((string) json_encode(\Pterodactyl\Facades\Daemon::server($this->server)->details()), true)['state'] ?? 'unknown');
    }

    /** The name a save in the fixed place goes by when it is put aside. */
    public function label(): string
    {
        $label = $this->own->label ?? 'save '.now()->format('Y-m-d');
        $taken = $this->saves();
        for ($n = 1, $name = $label; isset($taken[$name]) || $name === Shelf::CURRENT || $this->files->facts(Names::SHELF."/$name") !== null; $n++) {
            $name = "$label $n";
        }

        return $name;
    }

    /** A new name: well formed, not used, and nothing lies where its files would go. */
    public function free(string $name): void
    {
        $nested = $this->profile['shape'] === 'nested';
        throw_unless(Names::good($name, $nested) && $name !== Shelf::CURRENT, Refused::class, $nested ? 'name_two' : 'name');
        throw_if(isset($this->halves()[$name]), Refused::class, 'half_made', $name);
        throw_if(isset($this->saves()[$name]) || ($this->own->label === $name && $this->profile['shape'] === 'fixed'), Refused::class, 'taken', $name);
        $goal = match ($this->profile['shape']) {
            'fixed' => Names::SHELF."/$name",
            'files' => Shelf::below($this->root(), "$name.".$this->profile['main'][0]),
            default => Shelf::below($this->root(), $name),
        };
        throw_if($this->files->facts($goal) !== null, Refused::class, 'taken', $name);
    }

    /** One more save than now: does the plan of the server allow it? */
    public function room(): void
    {
        $most = (int) Allowed::limit($this->server, 'saves', 0);
        throw_if($most > 0 && count($this->saves()) >= $most, Refused::class, 'most', (string) $most);
    }

    /**
     * What a wipe of this degree takes, with sizes: exactly what will be moved.
     *
     * @return list<array{path: string, size: int, files: int, folder: bool}>
     */
    public function wiped(array $save, string $degree): array
    {
        $wipe = array_column($this->profile['wipes'], null, 'id')[$degree] ?? throw new Refused('degree');
        $paths = $save['paths'];
        if (isset($wipe['only'])) {
            $paths = array_values(array_filter($paths, fn (string $path): bool => array_any($wipe['only'], fn (string $only): bool => str_ends_with($path, $only) || str_ends_with($only, $path))));
        } elseif (isset($wipe['paths'])) {
            $paths = [];
            foreach ($save['paths'] as $path) {
                foreach ($wipe['paths'] as $inner) {
                    if ($this->files->facts("$path/$inner") !== null) {
                        $paths[] = "$path/$inner";
                    }
                }
            }
        }
        $all = [];
        foreach ($paths as $path) {
            $facts = $this->files->facts($path);
            if ($facts === null) {
                continue;
            }
            $found = Shelf::content(['paths' => [$path]], $this->files);
            $all[] = ['path' => $path, 'size' => array_sum(array_column($found, 0)), 'files' => count($found), 'folder' => $facts['folder']];
        }

        return $all;
    }

    /** @param list<string> $steps @param array<string, mixed> $data */
    public function begin(?User $user, string $name, string $kind, string $save, array $steps, array $data): Job
    {
        $job = Job::query()->create(['server_id' => $this->server->id, 'owner_id' => $this->server->owner_id, 'user_id' => $user?->id, 'user_name' => $name, 'kind' => $kind, 'save' => $save, 'status' => 'running',
            'step' => $steps[0], 'steps' => $steps, 'data' => $data + ['profile' => $this->profile]]);
        Work::next($job, 0);

        return $job;
    }
}
