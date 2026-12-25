<?php

declare(strict_types=1);

namespace Saves;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Nodes\NodeJwt;

final class SavesController
{
    /** What the panel itself asks for the same thing. Our own right alone opens nothing that is closed to the person elsewhere. */
    private const array NEEDS = [
        'view' => ['file.read'],
        'switch' => ['file.read', 'file.update'],
        'change' => ['file.read', 'file.create', 'file.update'],
        'delete' => ['file.read', 'file.delete'],
        'download' => ['file.read', 'file.read-content', 'file.archive'],
        'plan' => ['file.read', 'file.delete', 'control.start', 'control.stop'],
    ];

    public function page(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($request, $server): array {
            $jobs = new Jobs($server);
            $profile = $jobs->profile;
            $elsewhere = $jobs->own->custom === null && $jobs->own->game === null ? Profiles::elsewhere((string) $server->startup) : null;
            if ($elsewhere === 'factorio' && $this->page_of('factorio') === null) {
                $elsewhere = null;
            }
            $days = Rules::number('days');
            $saves = [];
            $setting = $profile === null ? null : $jobs->setting();
            foreach ($jobs->saves() as $save) {
                $content = Shelf::content($save, $jobs->files);
                $current = $profile['shape'] === 'fixed' && ! $save['shelved'];
                $saves[] = [
                    'name' => $save['name'], 'label' => $current ? $jobs->own->label : null, 'current' => $current, 'shelved' => $save['shelved'],
                    'active' => $jobs->inUse($save), 'size' => array_sum(array_column($content, 0)), 'files' => count($content),
                    'played' => $content === [] ? null : max(array_column($content, 1)),
                    'version' => $this->version($jobs, $save, $content),
                ];
            }
            usort($saves, fn (array $a, array $b): int => [$b['active'] === true, $b['played']] <=> [$a['active'] === true, $a['played']]);
            $rights = $this->rights($request, $server);

            return [
                'profile' => $profile === null ? null : [
                    'id' => $profile['id'], 'game' => Profiles::name($profile), 'shape' => $profile['shape'], 'notes' => $profile['notes'], 'keeps' => $profile['keeps'],
                    'wipes' => array_column($profile['wipes'], 'id'), 'create' => $profile['shape'] === 'fixed' || ($profile['create'] && $setting !== null),
                    'switch' => $profile['shape'] === 'fixed' || $setting !== null, 'warns' => $profile['warn'] !== null, 'live' => $profile['live'],
                    'root' => $profile['shape'] === 'fixed' ? implode(', ', $profile['paths']) : ($jobs->root() ?: '/'),
                    'ending' => $profile['main'][0] ?? null,
                ],
                'own' => $jobs->own->custom,
                'games' => array_values(array_map(fn (array $one): array => ['id' => $one['id'], 'game' => Profiles::name($one)], Profiles::all())),
                'elsewhere' => $elsewhere === null ? null : ['game' => Profiles::ELSEWHERE[$elsewhere]['game'], 'page' => $this->page_of(Profiles::ELSEWHERE[$elsewhere]['extension'])],
                'picked' => $setting['value'] ?? null,
                'state' => $jobs->state(),
                'saves' => $saves,
                'can' => ['download' => $rights['download'] && Allowed::limit($server, 'download', true), 'own' => $this->owns($request, $server)] + $rights,
                'keep' => $days,
                'limits' => [
                    'saves' => (int) Allowed::limit($server, 'saves', 0),
                    'planned' => (int) Allowed::limit($server, 'planned', 2),
                    'upload' => min($server->node->upload_size, $this->largest($server)) * 1024 * 1024,
                ],
                'job' => Job::runningOn($server)?->shown(),
                'history' => $this->history($server),
                'kept' => Kept::query()->where('server_id', $server->id)->where('owner_id', $server->owner_id)->latest('id')->limit(100)->get()->map(fn (Kept $kept): array => $kept->shown($days)),
                'plans' => Plan::query()->where('server_id', $server->id)->orderBy('id')->get()->map(fn (Plan $plan): array => $plan->shown()),
            ];
        });
    }

    public function now(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return new JsonResponse(['job' => Job::runningOn($server)?->shown(), 'history' => $this->history($server)]);
    }

    /** Exactly what a wipe would take. */
    public function preview(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'degree' => ['required', 'string', 'max:12']]);

        return $this->answer(function () use ($server, $input): array {
            $jobs = $this->jobs($server);

            return ['taken' => $jobs->wiped($jobs->save($input['save']), $input['degree'])];
        });
    }

    public function copy(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'name' => ['required', 'string', 'max:100'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            $save = $jobs->save($input['save']);
            $jobs->room();
            $jobs->free($input['name']);
            $root = $jobs->profile['shape'] === 'fixed' ? '' : $jobs->root();
            $copy = [];
            foreach (Shelf::content($save, $jobs->files) as $path => [$size]) {
                $path = (string) $path;
                $head = $jobs->profile['shape'] === 'folders' || $jobs->profile['shape'] === 'nested'
                    ? Shelf::below($root, $input['name']).substr($path, strlen($save['paths'][0]))
                    : Shelf::renamed($jobs->profile, $save, $path, $input['name'], $root);
                $copy[] = [$path, $head, $size];
            }
            throw_if($copy === [], Refused::class, 'gone');
            // The first folder on the way to the copy that is not there yet.
            $own = null;
            if ($jobs->profile['shape'] !== 'files') {
                $goal = $jobs->profile['shape'] === 'fixed' ? Names::SHELF."/$input[name]" : Shelf::below($root, $input['name']);
                for ($parts = explode('/', $goal), $n = 1; $n <= count($parts) && $own === null; $n++) {
                    $own = $jobs->files->facts($way = implode('/', array_slice($parts, 0, $n))) === null ? $way : null;
                }
            }

            return $this->begin($request, $jobs, 'copy', $save['name'], ['copy'], ['copy' => $copy, 'to' => $input['name'], 'own' => $own], $jobs->inUse($save) !== false, $input, live: true);
        });
    }

    public function rename(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'name' => ['required', 'string', 'max:100'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            $save = $jobs->save($input['save']);
            $jobs->free($input['name']);
            $profile = $jobs->profile;
            if ($profile['shape'] === 'fixed' && ! $save['shelved']) {
                // The files keep their place; only what we call them changes.
                $jobs->own->label = $input['name'];
                $jobs->own->save();
                Activity::event('server:saves.rename')->subject($server)->property(['save' => $save['name'], 'to' => $input['name']])->log();

                return ['done' => true];
            }
            $active = $jobs->inUse($save);
            $data = ['to' => $input['name'], 'phase' => 0];
            if ($profile['shape'] === 'fixed') {
                $data['phases'] = [[[$save['base'], Names::SHELF."/$input[name]"]]];
            } else {
                $root = $jobs->root();
                $data['phases'] = [array_map(fn (string $path): array => [$path, Shelf::renamed($profile, $save, $path, $input['name'], $root)], $save['paths'])];
            }
            if ($active === true && $profile['shape'] !== 'fixed') {
                $this->need($request, $server, $this->writes($jobs));
                $data['set'] = $jobs->picking($input['name']);
            }

            return $this->begin($request, $jobs, 'rename', $save['name'], ['move', ...(isset($data['set']) ? ['set'] : [])], $data, $active !== false && ! $save['shelved'], $input);
        });
    }

    public function switch(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'switch');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            $save = $jobs->save($input['save']);
            throw_if($jobs->inUse($save) === true, Refused::class, 'active');
            if ($jobs->profile['shape'] === 'fixed') {
                $label = $jobs->label();
                $now = $jobs->saves()[Shelf::CURRENT] ?? null;
                $phases = [];
                if ($now !== null) {
                    $phases[] = array_map(fn (string $path): array => [$path, Shelf::renamed($jobs->profile, $now, $path, $label, '')], $now['paths']);
                }
                $phases[] = array_map(fn (string $path): array => [$path, substr($path, strlen($save['base']) + 1)], $save['paths']);

                return $this->begin($request, $jobs, 'switch', $save['name'], ['move'], ['phases' => $phases, 'phase' => 0, 'label' => $save['name'], 'to' => $save['name']], true, $input);
            }
            $this->need($request, $server, $this->writes($jobs));

            return $this->begin($request, $jobs, 'switch', $save['name'], ['set'], ['set' => $jobs->picking($save['name']), 'to' => $save['name']], true, $input);
        });
    }

    public function create(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $this->may($request, $server, 'switch');
        $input = $request->validate(['name' => ['required', 'string', 'max:100'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            $jobs->room();
            $jobs->free($input['name']);
            if ($jobs->profile['shape'] === 'fixed') {
                $now = $jobs->saves()[Shelf::CURRENT] ?? null;
                throw_if($now === null, Refused::class, 'empty_already');
                $label = $jobs->label();
                $pairs = array_map(fn (string $path): array => [$path, Shelf::renamed($jobs->profile, $now, $path, $label, '')], $now['paths']);

                return $this->begin($request, $jobs, 'new', $input['name'], ['move'], ['phases' => [$pairs], 'phase' => 0, 'label' => $input['name'], 'to' => $input['name']], true, $input);
            }
            throw_unless($jobs->profile['create'], Refused::class, 'no_create');
            $this->need($request, $server, $this->writes($jobs));

            return $this->begin($request, $jobs, 'new', $input['name'], ['set'], ['set' => $jobs->picking($input['name']), 'to' => $input['name']], true, $input);
        });
    }

    public function delete(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'delete');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $input): array {
            $save = $jobs->save($input['save']);
            $active = $jobs->inUse($save);
            // The one in use is wiped, not deleted: the setting would point at nothing.
            throw_if($active === true && $jobs->profile['shape'] !== 'fixed', Refused::class, 'delete_active');
            $size = array_sum(array_column(Shelf::content($save, $jobs->files), 0));
            $paths = $save['shelved'] ? [$save['base']] : $save['paths'];

            return $this->begin($request, $jobs, 'delete', $save['name'], ['move'], ['keep_from' => $paths, 'keep_size' => $size], $active !== false && ! $save['shelved'], $input,
                keeps: $paths, label: ($save['name'] === Shelf::CURRENT));
        });
    }

    public function wipe(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'delete');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'degree' => ['required', 'string', 'max:12'], 'seen' => ['required', 'array', 'max:100'], 'seen.*' => ['string', 'max:400'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $input): array {
            $save = $jobs->save($input['save']);
            $taken = $jobs->wiped($save, $input['degree']);
            $paths = array_column($taken, 'path');
            throw_if($paths === [], Refused::class, 'nothing');
            // Only what the person saw and said yes to.
            throw_if(array_diff($paths, $input['seen']) !== [] || array_diff($input['seen'], $paths) !== [], Refused::class, 'changed');

            return $this->begin($request, $jobs, 'wipe', $save['name'], ['move'], ['keep_size' => array_sum(array_column($taken, 'size'))], $jobs->inUse($save) !== false && ! $save['shelved'], $input, keeps: $paths);
        });
    }

    public function pack(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'download');
        $input = $request->validate(['save' => ['required', 'string', 'max:255'], 'stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            throw_unless(Allowed::limit($server, 'download', true), Refused::class, 'no_download');
            $save = $jobs->save($input['save']);
            $base = match ($jobs->profile['shape']) {
                'fixed' => $save['base'],
                'nested' => Files::parent($save['paths'][0]),
                default => $jobs->root(),
            };
            $names = array_map(fn (string $path): string => $base === '' ? $path : substr($path, strlen($base) + 1), $save['paths']);

            return $this->begin($request, $jobs, 'pack', $save['name'] === Shelf::CURRENT ? ($jobs->own->label ?? 'save') : $save['name'], ['pack'], ['base' => $base, 'names' => $names], $jobs->inUse($save) !== false && ! $save['shelved'], $input, live: true);
        });
    }

    public function link(Request $request, Server $server, NodeJwt $jwt, int $job): JsonResponse
    {
        $this->may($request, $server, 'download');

        return $this->answer(function () use ($request, $server, $jwt, $job): array {
            throw_unless(Allowed::limit($server, 'download', true), Refused::class, 'no_download');
            $pack = Job::query()->where('server_id', $server->id)->where('owner_id', $server->owner_id)->find($job);
            throw_unless($pack?->ready(), Refused::class, 'gone');
            $file = $pack->data['archive'];
            throw_if((new Files($server))->facts($file) === null, Refused::class, 'gone');
            $token = $this->token($jwt, $server, $request->user(), JwtScope::FileDownload, ['file_path' => $file]);
            Activity::event('server:file.download')->subject($server)->property('file', $file)->log();

            return ['url' => $server->node->getConnectionAddress().'/download/file?token='.$token];
        });
    }

    /** An address the browser sends the file to. It goes straight to the node, as uploads of the panel do. */
    public function upload(Request $request, Server $server, NodeJwt $jwt): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $jwt): array {
            // Said before the file travels, not after. The import asks again.
            $jobs->room();
            $folder = Names::FOLDER.'/in-'.bin2hex(random_bytes(8));
            $jobs->files->folder($folder);
            Cache::put("savex:upload:$server->uuid:$folder", $request->user()->id, 3600 * 6);
            Cache::put('savex:uploads', [$server->id => time()] + Cache::get('savex:uploads', []), 86400 * 2);

            return ['url' => $server->node->getConnectionAddress().'/upload/file?token='.$this->token($jwt, $server, $request->user(), JwtScope::FileUpload, []), 'folder' => $folder];
        });
    }

    public function import(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate([
            'folder' => ['required', 'string', 'regex:~^\.saves/in-[0-9a-f]{16}$~D'],
            'file' => ['required', 'string', 'max:255', 'regex:~^[^/\\\\\x00-\x1f]+$~uD'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            // Redis gives a number back as text.
            throw_if((int) Cache::get("savex:upload:$server->uuid:$input[folder]") !== $request->user()->id, Refused::class, 'gone');
            $from = "$input[folder]/$input[file]";
            $facts = $jobs->files->facts($from);
            throw_if($facts['folder'] ?? true, Refused::class, 'lost', $input['file']);
            $most = min($this->largest($server), $server->node->upload_size);
            throw_if($facts['size'] > $most * 1024 * 1024, Refused::class, 'large', (string) $most);
            $jobs->room();
            $jobs->free($input['name']);
            $root = $jobs->profile['shape'] === 'fixed' ? '' : $jobs->root();
            $archive = preg_match('/\.(zip|tar\.gz|tgz)$/i', $input['file']) === 1;
            // Factorio's saves are zip files themselves: they go in as they are.
            $single = array_values(array_filter($jobs->profile['main'], fn (string $ending): bool => str_ends_with(strtolower($input['file']), '.'.strtolower($ending))));
            if ($single !== []) {
                return $this->begin($request, $jobs, 'import', $input['name'], ['move'], ['phases' => [[[$from, $goal = Shelf::below($root, "$input[name].$single[0]")]]], 'phase' => 0, 'to' => $input['name'], 'sent' => $input['folder'],
                    'made' => [$goal => Half::mark(['' => [$facts['size'], $facts['changed']]])]], false, []);
            }
            throw_unless($archive, Refused::class, 'kind');

            return $this->begin($request, $jobs, 'import', $input['name'], ['read', 'unpack', 'place'], ['to' => $input['name'], 'from' => $from, 'root' => $root, 'sent' => $input['folder']], false, []);
        });
    }

    /** What was moved aside comes back. What stands in its place now is moved aside in turn. */
    public function back(Request $request, Server $server, int $kept): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['stop' => ['boolean']]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input, $kept): array {
            $one = Kept::query()->where('server_id', $server->id)->where('owner_id', $server->owner_id)->find($kept) ?? throw new Refused('gone');
            $displaced = [];
            $returning = [];
            foreach ($one->pairs as [$place, $lies]) {
                if ($jobs->files->facts($lies) === null) {
                    continue;
                }
                $returning[] = [$lies, $place];
                if ($jobs->files->facts($place) !== null) {
                    $displaced[] = [$place, '@/'.$place];
                }
            }
            throw_if($returning === [] && $one->setting === null, Refused::class, 'gone');
            // What comes back as a save of its own needs a place among the saves, as a copy does.
            if ($returning !== [] && in_array($one->kind, ['delete', 'wipe', 'back'], true) && ! isset($jobs->saves()[$one->save])) {
                $jobs->room();
            }
            $data = ['phase' => 0, 'from_kept' => $one->id, 'displaced' => $displaced, 'returning' => $returning];
            if ($one->setting !== null) {
                $this->may($request, $server, 'switch');
                $this->need($request, $server, isset($one->setting['var']) ? ['startup.update'] : ['file.update']);
                $data['set'] = ['old' => $one->setting['new'], 'new' => $one->setting['old']] + $one->setting;
            }
            // Every right and state first: a job made before a refusal would lock the page and be counted as done.
            $running = $jobs->state() !== 'offline';
            throw_if($running && ! ($input['stop'] ?? false), Refused::class, 'running');
            if ($running) {
                $this->need($request, $server, ['control.stop', 'control.start']);
            }
            $job = Job::query()->create(['server_id' => $server->id, 'owner_id' => $server->owner_id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'kind' => 'back', 'save' => $one->save,
                'status' => 'running', 'step' => 'move', 'steps' => ['move'], 'data' => []]);
            $moved = array_map(fn (array $pair): array => [$pair[0], $job->folder().substr($pair[1], 1)], $displaced);
            $data['phases'] = array_values(array_filter([$moved, $returning]));
            $data['keep'] = $moved;
            unset($data['displaced'], $data['returning']);
            $steps = [...($running ? ['stop'] : []), ...($data['phases'] === [] ? [] : ['move']), ...(isset($data['set']) ? ['set'] : []), ...($running ? ['start', 'watch'] : [])];
            $job->fill(['step' => $steps[0], 'steps' => $steps, 'data' => $data + ['profile' => $jobs->profile, 'was_running' => $running]])->save();
            Work::next($job, 0);

            return ['job' => $job->shown()];
        });
    }

    public function forget(Request $request, Server $server, int $kept): JsonResponse
    {
        $this->may($request, $server, 'delete');

        return $this->change($server, function (Jobs $jobs) use ($server, $kept): array {
            $one = Kept::query()->where('server_id', $server->id)->where('owner_id', $server->owner_id)->find($kept) ?? throw new Refused('gone');
            if ($jobs->files->facts($one->folder) !== null) {
                $jobs->files->remove($one->folder);
            }
            $one->delete();
            Activity::event('server:saves.forget')->subject($server)->property('save', $one->save)->log();

            return ['done' => true];
        });
    }

    public function cancel(Request $request, Server $server): JsonResponse
    {
        $job = Job::runningOn($server);
        $this->may($request, $server, match ($job?->kind) {
            'pack' => 'download', 'wipe', 'delete' => 'delete', 'switch' => 'switch', default => 'change'
        });

        return $this->answer(function () use ($job): array {
            throw_unless($job?->cancellable(), Refused::class, 'gone');
            Job::query()->whereKey($job->id)->update(['cancel' => true]);

            return ['done' => true];
        });
    }

    public function plan(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'plan');
        $this->may($request, $server, 'delete');
        $input = $request->validate([
            'id' => ['nullable', 'integer'], 'degree' => ['required', 'string', 'max:12'], 'start' => ['required', 'boolean'], 'on' => ['required', 'boolean'],
            'minutes' => ['present', 'array', 'max:6'], 'minutes.*' => ['integer', 'between:1,1440', 'distinct'],
            'rule' => ['required', 'array:type,weekday,nth,time,zone,first'],
            'rule.type' => ['required', Rule::in(['weekly', 'biweekly', 'monthly'])],
            'rule.weekday' => ['required_unless:rule.type,biweekly', 'integer', 'between:0,6'],
            'rule.nth' => ['required_if:rule.type,monthly', 'integer', Rule::in([1, 2, 3, 4, -1])],
            'rule.first' => ['required_if:rule.type,biweekly', 'date_format:Y-m-d'],
            'rule.time' => ['required', 'date_format:H:i'],
            'rule.zone' => ['required', 'timezone:all'],
        ]);

        return $this->change($server, function (Jobs $jobs) use ($request, $server, $input): array {
            throw_unless(in_array($input['degree'], array_column($jobs->profile['wipes'], 'id'), true), Refused::class, 'degree');
            if ($input['minutes'] !== []) {
                $this->need($request, $server, ['control.console']);
            }
            $most = (int) Allowed::limit($server, 'planned', 2);
            $plan = isset($input['id']) ? (Plan::query()->where('server_id', $server->id)->find($input['id']) ?? throw new Refused('gone')) : null;
            throw_if($plan === null && Plan::query()->where('server_id', $server->id)->count() >= $most, Refused::class, 'most_plans', (string) $most);
            $plan ??= new Plan(['server_id' => $server->id]);
            $minutes = array_map(intval(...), $input['minutes']);
            rsort($minutes);
            $plan->fill(['user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'degree' => $input['degree'], 'rule' => $input['rule'], 'minutes' => $minutes,
                'start' => $input['start'], 'on' => $input['on'], 'next_at' => Dates::next($input['rule'], new \DateTimeImmutable)])->save();
            Activity::event('server:saves.plan')->subject($server)->property('save', $input['degree'])->log();

            return ['plan' => $plan->shown()];
        });
    }

    public function unplan(Request $request, Server $server, int $plan): JsonResponse
    {
        $this->may($request, $server, 'plan');

        return $this->answer(function () use ($server, $plan): array {
            $one = Plan::query()->where('server_id', $server->id)->find($plan) ?? throw new Refused('gone');
            $one->delete();
            Activity::event('server:saves.unplan')->subject($server)->log();

            return ['done' => true];
        });
    }

    /** Which game this is, or a profile of one's own. Only the owner of the server and administrators: it says which folders are moved. */
    public function profile(Request $request, Server $server): JsonResponse
    {
        abort_unless($this->owns($request, $server), 403);
        $this->may($request, $server, 'change');
        $input = $request->validate([
            'game' => ['nullable', Rule::in(array_keys(Profiles::all()))],
            'own' => ['nullable', 'array:name,shape,folder,ending,variable,save,warn'],
            'own.name' => ['required_with:own', 'string', 'max:40', 'not_regex:/[\x00-\x1f\x7f<>]/'],
            'own.shape' => ['required_with:own', Rule::in(['folders', 'files', 'fixed'])],
            'own.folder' => ['required_with:own', 'string', 'max:200', fn (string $field, mixed $value, Closure $fail) => Names::path((string) $value) ?: $fail((string) trans('ext-saves::ui.stops.path', [], request()->user()?->language))],
            'own.ending' => ['required_if:own.shape,files', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,10}(\.[A-Za-z0-9]{1,10})?$/D'],
            'own.variable' => ['nullable', 'string', 'regex:/^[A-Z_][A-Z0-9_]{0,60}$/D'],
            'own.save' => ['nullable', 'string', 'max:100', 'not_regex:/[\x00-\x1f\x7f]/'],
            'own.warn' => ['nullable', 'string', 'max:100', 'not_regex:/[\x00-\x1f\x7f]/', 'regex:/\{text\}/'],
        ]);
        // A console line somebody else's click or plan will send.
        if (! empty($input['own']['save']) || ! empty($input['own']['warn'])) {
            $this->need($request, $server, ['control.console']);
        }

        return $this->answer(fn (): array => Alone::on($server, function () use ($server, $input): array {
            $own = Own::for($server);
            $own->game = $input['game'] ?? null;
            $own->custom = empty($input['own']) ? null : array_map(fn (mixed $value): string => (string) $value, $input['own']);
            $own->label = null;
            $own->save();
            // Plans made for another game would wipe something else.
            Plan::query()->where('server_id', $server->id)->update(['on' => false]);
            Activity::event('server:saves.profile')->subject($server)->property('save', $own->custom['name'] ?? $own->game ?? '')->log();

            return ['done' => true];
        }));
    }

    /**
     * Puts a job together: stops a running server first (when the person said so) and starts it again.
     *
     * @param  list<string>  $steps
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $keeps  paths that are moved aside into the folder of the job
     * @return array<string, mixed>
     */
    private function begin(Request $request, Jobs $jobs, string $kind, string $save, array $steps, array $data, bool $inUse, array $input, ?array $keeps = null, bool $live = false, bool $label = false): array
    {
        $server = $jobs->server;
        $state = $jobs->state();
        $running = $state !== 'offline';
        // A game that writes a whole save on command may be copied while it runs.
        if ($running && $live && $jobs->profile['live'] && $jobs->profile['save'] !== []) {
            $this->need($request, $server, ['control.console']);
            $data['save_first'] = $jobs->profile['save'];
            $inUse = false;
        }
        if ($running && $inUse) {
            throw_unless($input['stop'] ?? false, Refused::class, 'running');
            $this->need($request, $server, ['control.stop', 'control.start']);
            $steps = ['stop', ...$steps, 'start', 'watch'];
            $data['was_running'] = true;
        }
        if ($keeps !== null) {
            $data['keeping'] = $keeps;
        }
        if ($label) {
            $data['label'] = null;
        }
        $job = Job::query()->create(['server_id' => $server->id, 'owner_id' => $server->owner_id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'kind' => $kind, 'save' => $save,
            'status' => 'running', 'step' => $steps[0], 'steps' => $steps, 'data' => []]);
        if ($keeps !== null) {
            $pairs = array_map(fn (string $path): array => [$path, $job->folder()."/$path"], $keeps);
            $data = ['phases' => [$pairs], 'phase' => 0, 'keep' => $pairs] + $data;
        }
        $job->data = $data + ['profile' => $jobs->profile];
        $job->save();
        Work::next($job, 0);

        return ['job' => $job->shown()];
    }

    /** What writing the setting that picks the save needs. @return list<string> */
    private function writes(Jobs $jobs): array
    {
        $variable = $jobs->setting()['spec']['var'] ?? null;
        if ($variable === null) {
            return ['file.update'];
        }
        // What the panel does not let people change on the Startup page is not changed from here either.
        $found = $jobs->server->variables()->where('env_variable', $variable)->first();
        throw_unless($found?->user_editable || request()->user()?->root_admin, Refused::class, 'locked', $variable);

        return ['startup.update'];
    }

    private function jobs(Server $server): Jobs
    {
        $jobs = new Jobs($server);
        throw_if($jobs->profile === null, Refused::class, 'no_game');

        return $jobs;
    }

    /** @param Closure(Jobs): array<string, mixed> $do */
    private function change(Server $server, Closure $do): JsonResponse
    {
        return $this->answer(fn (): array => Alone::on($server, function () use ($server, $do): array {
            throw_if($server->isSuspended() || $server->transfer !== null || $server->status !== null, Refused::class, 'busy');

            return $do($this->jobs($server));
        }));
    }

    /** @param Closure(): array<string, mixed> $do */
    private function answer(Closure $do): JsonResponse
    {
        try {
            return new JsonResponse($do());
        } catch (Refused $problem) {
            return new JsonResponse(['stop' => $problem->getMessage(), 'detail' => $problem->detail], 422);
        } catch (DaemonConnectionException $problem) {
            Files::note($problem);

            return new JsonResponse(['stop' => Files::full($problem) ? 'disk' : 'node'], 502);
        }
    }

    private function version(Jobs $jobs, array $save, array $content): ?array
    {
        $kind = $jobs->profile['version'];
        if ($kind === null) {
            return null;
        }
        $main = array_values(array_filter(array_keys($content), fn (string|int $path): bool => array_any($jobs->profile['main'], fn (string $ending): bool => str_ends_with((string) $path, ".$ending"))))[0] ?? null;
        if ($main === null) {
            return null;
        }
        [$size, $time] = $content[$main];

        return Cache::remember('savex:version:'.sha1("{$jobs->server->uuid}|$main|$size|$time"), 86400, fn (): array => ['of' => rescue(fn () => Versions::read($kind, $jobs->files->head((string) $main, 4096)), null, false)])['of'];
    }

    private function page_of(string $extension): ?string
    {
        if (! Extensions::isAvailable($extension)) {
            return null;
        }

        return ['rusttools' => 'rust', 'arktools' => 'ark', 'zomboidtools' => 'zomboid', 'factorio' => 'factorio'][$extension] ?? null;
    }

    private function largest(Server $server): int
    {
        $plan = (int) Allowed::limit($server, 'upload', 0);

        return $plan > 0 ? min($plan, Rules::number('archive')) : Rules::number('archive');
    }

    private function owns(Request $request, Server $server): bool
    {
        return $request->user()->id === $server->owner_id || $request->user()->root_admin;
    }

    private function may(Request $request, Server $server, string $right): void
    {
        abort_unless($this->rights($request, $server)[$right], 403);
    }

    /** @param list<string> $permissions */
    private function need(Request $request, Server $server, array $permissions): void
    {
        foreach ($permissions as $permission) {
            abort_unless($request->user()->can($permission, $server), 403);
        }
    }

    /** @return array<string, bool> */
    private function rights(Request $request, Server $server): array
    {
        $user = $request->user();

        return array_map(fn (string $right): bool => $user->can("ext.saves.$right", $server) && array_all(self::NEEDS[$right], fn (string $need): bool => $user->can($need, $server)),
            array_combine(array_keys(self::NEEDS), array_keys(self::NEEDS)));
    }

    /** @return list<array<string, mixed>> */
    private function history(Server $server): array
    {
        return Job::query()->where('server_id', $server->id)->where('owner_id', $server->owner_id)->where('status', '!=', 'running')->latest('id')->limit(8)->get()->map(fn (Job $job): array => $job->shown())->all();
    }

    /** @param array<string, mixed> $claims */
    private function token(NodeJwt $jwt, Server $server, User $user, JwtScope $scope, array $claims): string
    {
        return $jwt->issue($server->node, $scope, identifiedBy: $user->id.$server->uuid, expiresAt: \Carbon\CarbonImmutable::now()->addMinutes(15), user: $user, claims: $claims + ['server_uuid' => $server->uuid])->toString();
    }
}
