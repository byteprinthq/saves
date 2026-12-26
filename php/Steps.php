<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Support\Facades\Auth;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Throwable;

/**
 * The work of a job, step by step. Every step can run again without harm: it looks at what is there and does only what is missing.
 * Files are only ever moved or copied: what has to go is moved into a folder of its own and written down as kept.
 */
final class Steps
{
    private const int NEXT = 0;

    private const int WAIT = 3;

    private const int TURN = 30;

    private const int STOP = 180;

    private const int START = 300;

    private const int ARCHIVE = 3600;

    /** How long a node may be away before what was begun is taken back. */
    private const int AWAY = 1800;

    /** How long a job waits for a transfer, a reinstall or a restore to be over. */
    private const int HELD = 6 * 3600;

    /** A step that took the worker down this often is not tried again. */
    private const int TRIES = 5;

    private const int BATCH = 100;

    /** An archive that does not grow for so long is ready. */
    private const int STILL = 30;

    private const array PERCENT = ['warn' => 2, 'stop' => 8, 'prepare' => 15, 'read' => 12, 'unpack' => 25, 'place' => 55, 'copy' => 20, 'move' => 70, 'set' => 85, 'pack' => 20, 'start' => 90, 'watch' => 94];

    private Server $server;

    private Files $files;

    private float $until = 0;

    public function __construct(private readonly SendsServerPower $power, private readonly SendsServerCommands $commands) {}

    /** @return int seconds to wait before the next step */
    public function run(Job $job): int
    {
        $server = $job->server();
        if ($server === null) {
            return self::NEXT;
        }
        $this->server = $server;
        $this->files = new Files($server);
        $this->until = microtime(true) + self::TURN;
        if (($user = $job->user()) !== null) {
            Auth::setUser($user);
        }
        try {
            if (($wait = $this->held($job)) !== null) {
                return $wait;
            }
            // Counted and written down before the work: a worker that dies runs no catch, and would be given the same work again.
            $tries = (int) ($job->data['tries'] ?? 0);
            if ($tries >= self::TRIES) {
                $this->abandon($job);

                return self::NEXT;
            }
            $this->remember($job, ['tries' => $tries + 1]);
            $job->save();
            if (isset($job->data['undoing'])) {
                return $this->undo($job, ...$job->data['undoing']);
            }
            if ($job->cancel && $job->cancellable()) {
                return $this->undo($job, 'cancelled', 'cancelled');
            }
            throw_if($server->isSuspended() || $server->transfer !== null || $server->status !== null, Refused::class, 'busy');

            $wait = $this->{$job->step}($job);
            $this->remember($job, ['again' => 0, 'away' => null]);

            return $wait;
        } catch (Refused $problem) {
            if (($wait = $this->held($job)) !== null) {
                return $wait;
            }

            return $this->give($job, $problem->getMessage(), $problem->detail);
        } catch (Throwable $problem) {
            if (($wait = $this->held($job)) !== null) {
                return $wait;
            }
            if ($problem instanceof DaemonConnectionException && Files::full($problem)) {
                return $this->give($job, 'disk');
            }
            // A node that cannot be reached is waited for, not given up on after a few seconds.
            if (Files::away($problem)) {
                $since = $job->data['away'] ?? time();
                $this->remember($job, ['away' => $since]);
                if (time() - $since < self::AWAY) {
                    return self::TURN;
                }
                Files::note($problem);

                return $this->give($job, 'node');
            }
            $again = ($job->data['again'] ?? 0) + 1;
            if ($again <= 5) {
                $this->remember($job, ['again' => $again]);

                return self::WAIT * $again;
            }
            Files::note($problem);

            return $this->give($job, 'node');
        } finally {
            $this->remember($job, ['tries' => 0]);
            Auth::forgetGuards();
        }
    }

    /**
     * A transfer, a reinstall or a restore that began meanwhile: nothing is renamed or removed until it is over. The job waits, and if that
     * takes too long it ends without touching anything. Null: go on.
     */
    private function held(Job $job): ?int
    {
        $server = $job->server();
        $moving = $server !== null && Job::moving($server);
        $since = $job->data['held'] ?? null;
        if ($since === null && ! $moving) {
            return null;
        }
        $since ??= time();
        $this->remember($job, ['held' => $since]);
        if ($moving && time() - $since < self::HELD) {
            return self::TURN;
        }
        // Over at last. A planned wipe that has not moved anything is not done hours after its hour.
        $late = isset($job->data['due']) && ! isset($job->data['phases']) && time() - $job->data['due'] > 3600;
        if (! $moving && ! $late) {
            $this->remember($job, ['held' => null]);

            return null;
        }
        $this->keep($job);
        $this->over($job, 'failed', in_array($job->kind, ['copy', 'import'], true) ? 'left' : 'held', null);

        return self::NEXT;
    }

    private function moving(): bool
    {
        return Job::moving($this->server->fresh() ?? $this->server);
    }

    /** Once the server is started again everything is done, and its files are its own: then nothing is moved back any more. */
    private function give(Job $job, string $note, ?string $detail = null): int
    {
        if (in_array($job->step, ['start', 'watch'], true)) {
            $this->finish($job, 'no_answer');

            return self::NEXT;
        }

        return $this->undo($job, 'failed', $note, $detail);
    }

    /** Ends a job without asking the node for anything. What it had begun stays written down. */
    private function abandon(Job $job): void
    {
        $this->keep($job);
        $this->over($job, 'failed', self::left($job), null);
    }

    /** What to say when something could not be put back, by what there is to show for it. */
    private static function left(Job $job): string
    {
        return match (true) {
            in_array($job->kind, ['copy', 'import'], true) => 'left',
            in_array($job->kind, ['delete', 'wipe', 'switch', 'new', 'back'], true) => 'stuck',
            default => 'half',
        };
    }

    private function over(Job $job, string $status, ?string $note, ?string $detail): void
    {
        $job->status = $status;
        $job->note = $note;
        $job->detail = $detail;
        $job->finished_at = now();
        $this->log($job, 'failed');
    }

    public function state(): string
    {
        return (string) (json_decode((string) json_encode(\Pterodactyl\Facades\Daemon::server($this->server)->details()), true)['state'] ?? 'unknown');
    }

    /** Tells the players, at the minutes that were chosen, and waits for the hour. */
    private function warn(Job $job): int
    {
        $left = (int) ($job->data['due'] ?? 0) - time();
        $minutes = $job->data['minutes'] ?? [];
        $told = $job->data['told'] ?? [];
        foreach ($minutes as $minute) {
            if ($left <= $minute * 60 && ! in_array($minute, $told, true)) {
                $told[] = $minute;
                // Only the nearest one is said when several are due at once.
                if (! array_any($minutes, fn (int $other): bool => $other < $minute && $left <= $other * 60)) {
                    $line = Profiles::warning($job->data['profile'], (string) trans('ext-saves::settings.warning', ['minutes' => max(1, (int) ceil($left / 60))], $job->data['language'] ?? 'en'));
                    if ($line !== null) {
                        rescue(fn () => $this->commands->send($this->server, $line), report: false);
                    }
                }
                $this->remember($job, ['told' => $told]);
            }
        }
        if ($left <= 0) {
            return $this->forward($job);
        }

        return min(30, max(1, $left));
    }

    /** For a planned wipe: what there is to move is looked up when the server is off. */
    private function prepare(Job $job): int
    {
        $this->quiet($job);
        if (! isset($job->data['phases'])) {
            $jobs = new Jobs($this->server);
            $taken = $jobs->wiped($jobs->save($job->save), $job->data['degree']);
            throw_if($taken === [], Refused::class, 'nothing');
            $pairs = array_map(fn (array $one): array => [$one['path'], $job->folder().'/'.$one['path']], $taken);
            $this->remember($job, ['phases' => [$pairs], 'phase' => 0, 'keep' => $pairs, 'keep_size' => array_sum(array_column($taken, 'size'))]);
        }

        return $this->forward($job);
    }

    private function stop(Job $job): int
    {
        $state = $this->state();
        if ($state === 'offline') {
            // A planned wipe does not start a server that somebody stopped meanwhile.
            if (! isset($job->data['stopping']) && isset($job->data['due'])) {
                $job->steps = array_values(array_diff($job->steps, ['start', 'watch']));
            }

            return $this->forward($job);
        }
        if (! isset($job->data['stopping'])) {
            if (! ($job->data['was_running'] ?? false)) {
                // It was off when this was asked for and somebody started it since.
                throw_unless($job->user()?->can('control.stop', $this->server) && $job->user()->can('control.start', $this->server), Refused::class, 'started');
                $job->steps = array_values(array_unique([...$job->steps, 'start', 'watch']));
            }
            // The game writes its save first.
            if (! isset($job->data['saved']) && $state === 'running' && $job->data['profile']['save'] !== []) {
                foreach ($job->data['profile']['save'] as $line) {
                    rescue(fn () => $this->commands->send($this->server, $line), report: false);
                }
                $this->remember($job, ['saved' => true]);

                return self::WAIT * 2;
            }
            $this->power->send($this->server, 'stop');
            $this->remember($job, ['stopping' => time(), 'told_stop' => time(), 'was_running' => true]);
        } elseif (time() - $job->data['stopping'] > self::STOP) {
            // Nobody is thrown out by force: that can damage a save.
            throw new Refused('stop');
        } elseif (time() - $job->data['told_stop'] > 20) {
            $this->power->send($this->server, 'stop');
            $this->remember($job, ['told_stop' => time()]);
        }

        return self::WAIT;
    }

    /** Somebody may have started it while this waited. */
    private function quiet(Job $job): void
    {
        throw_if(in_array('stop', $job->steps, true) && $this->state() !== 'offline', Refused::class, 'started');
    }

    /**
     * The node only copies a file beside itself, so each copy is moved over afterwards. A folder is listed once in a turn and the
     * copies are moved many at a time: with one listing per file a folder of a few thousand files takes hours.
     */
    private function copy(Job $job): int
    {
        $this->quiet($job);
        $todo = $job->data['copy'];
        $at = (int) ($job->data['copied'] ?? 0);
        $lists = [];
        $list = function (string $folder) use (&$lists): array {
            return $lists[$folder] ??= $this->files->names($folder);
        };
        // Copies that a break left beside their originals go first.
        if (($left = array_keys(array_filter($this->files->are((array) ($job->data['beside'] ?? []))))) !== []) {
            $this->files->remove(...$left);
        }
        $this->remember($job, ['beside' => null]);
        $made = [];
        while ($at < count($todo) && microtime(true) <= $this->until && ! $this->moving()) {
            $batch = array_slice($todo, $at, self::BATCH);
            $pairs = [];
            foreach ($batch as [$from, $to]) {
                $into = Files::parent($to);
                if (isset($list($into)[basename($to)])) {
                    continue;
                }
                $folder = Files::parent($from);
                $name = Files::copyName(basename($from), $list($folder));
                $lists[$folder][$name] = true;
                $pairs[] = [$from, ($folder === '' ? '' : "$folder/").$name, $to];
            }
            if ($pairs !== []) {
                $this->remember($job, ['beside' => array_column($pairs, 1)]);
                $job->save();
                foreach ($pairs as [$from]) {
                    $this->files->duplicate($from);
                }
                foreach (array_unique(array_map(fn (array $pair): string => Files::parent($pair[2]), $pairs)) as $into) {
                    if ($list($into) === []) {
                        $this->files->folder($into);
                    }
                }
                $this->files->rename(array_map(fn (array $pair): array => [$pair[1], $pair[2]], $pairs));
                foreach ($pairs as [, $beside, $to]) {
                    unset($lists[Files::parent($beside)][basename($beside)]);
                    $lists[Files::parent($to)][basename($to)] = true;
                    $made[] = $to;
                }
            }
            $at += count($batch);
            $this->remember($job, ['copied' => $at, 'beside' => null]);
            $job->save();
            $this->percent($job, 'copy', $at, count($todo));
        }
        // The node says nothing about a file it could not move: looked at once, at the end of the turn. The lists are not needed any more.
        $lists = [];
        foreach ($this->files->are($made) as $path => $is) {
            throw_unless($is, Refused::class, 'lost', basename((string) $path));
        }

        return $at < count($todo) ? self::WAIT : $this->forward($job);
    }

    /** Several rounds of moving, one after the other. Which one it is at is written down before it begins. */
    private function move(Job $job): int
    {
        $this->quiet($job);
        while (isset($job->data['phases'][$job->data['phase'] ?? 0]) && ! $this->moving()) {
            $phase = $job->data['phase'] ?? 0;
            $this->remember($job, ['moving' => true]);
            $job->save();
            $this->files->move($job->data['phases'][$phase]);
            $this->remember($job, ['phase' => $phase + 1]);
            $job->save();
        }

        return isset($job->data['phases'][$job->data['phase'] ?? 0]) ? self::TURN : $this->forward($job);
    }

    /** The setting that says which save the server takes. */
    private function set(Job $job): int
    {
        $this->quiet($job);
        $set = $job->data['set'];
        $this->write($set, $set['new']);
        $this->remember($job, ['set_done' => true]);

        return $this->forward($job);
    }

    /** @param array<string, mixed> $set */
    private function write(array $set, array $values): void
    {
        if (isset($set['var'])) {
            $variable = $this->server->variables()->where('env_variable', $set['var'])->first() ?? throw new Refused('setting');
            ServerVariable::query()->updateOrCreate(['server_id' => $this->server->id, 'variable_id' => $variable->id], ['variable_value' => (string) $values[0]]);

            return;
        }
        $before = $this->files->text($set['file']);
        $after = $before;
        foreach ($set['keys'] as $place => $key) {
            $after = Setting::write($set['format'], $after, $key, (string) $values[$place]) ?? throw new Refused('setting');
        }
        if ($after !== $before) {
            $this->files->write($set['file'], $after);
            throw_if($this->files->text($set['file']) !== $after, Refused::class, 'disk');
        }
    }

    private function pack(Job $job): int
    {
        $this->quiet($job);
        $root = $job->data['base'];
        $archives = fn (): array => array_filter($this->files->in($root), fn (string|int $name): bool => preg_match('/^archive-.*\.tar\.gz$/', (string) $name) === 1, ARRAY_FILTER_USE_KEY);
        if (! isset($job->data['packing'])) {
            foreach ($job->data['save_first'] ?? [] as $line) {
                rescue(fn () => $this->commands->send($this->server, $line), report: false);
                sleep(3);
            }
            $this->files->folder($job->folder());
            $this->remember($job, ['others' => array_map(strval(...), array_keys($archives()))]);
            $job->save();
            $name = $this->files->pack($root, $job->data['names'], 45);
            $this->remember($job, ['packing' => time()]);

            return $name !== null ? $this->packed($job, $name) : self::WAIT;
        }
        if ($this->files->facts($this->archive($job)) !== null) {
            return $this->packed($job, '');
        }
        $new = array_filter($archives(), fn (string|int $name): bool => ! in_array((string) $name, $job->data['others'], true), ARRAY_FILTER_USE_KEY);
        if ($new === []) {
            throw_if(($job->data['size'] ?? 0) > 0 || time() - $job->data['packing'] > 120, Refused::class, 'pack');

            return self::WAIT;
        }
        throw_if(count($new) > 1, Refused::class, 'pack');
        throw_if(time() - $job->data['packing'] > self::ARCHIVE, Refused::class, 'slow');
        $name = (string) array_key_first($new);
        if ($new[$name]['size'] !== ($job->data['size'] ?? -1)) {
            $this->remember($job, ['size' => $new[$name]['size'], 'grew' => time()]);

            return self::WAIT;
        }

        return time() - $job->data['grew'] >= self::STILL ? $this->packed($job, $name) : self::WAIT * 2;
    }

    private function archive(Job $job): string
    {
        return $job->folder().'/'.preg_replace('/[^\p{L}\p{N}_.-]+/u', '_', $job->save).'.tar.gz';
    }

    private function packed(Job $job, string $name): int
    {
        $archive = $this->archive($job);
        if ($name !== '') {
            $root = $job->data['base'];
            $this->files->move([[($root === '' ? '' : "$root/").$name, $archive]]);
        }
        $this->remember($job, ['archive' => $archive, 'size' => $this->files->facts($archive)['size'] ?? 0]);

        return $this->forward($job);
    }

    private function read(Job $job): int
    {
        $archive = $job->data['from'];
        $facts = $this->files->facts($archive) ?? throw new Refused('lost', basename($archive));
        throw_if($facts['size'] > Rules::number('archive') * 1024 * 1024, Refused::class, 'large', (string) Rules::number('archive'));
        $kind = Entries::kind($this->files->head($archive, 16)) ?? throw new Refused('archive');
        throw_unless(preg_match($kind === 'zip' ? '/\.zip$/i' : '/\.(tar\.gz|tgz)$/i', $archive), Refused::class, 'archive');
        $until = time() + 240;
        $entries = Entries::read($kind, $facts['size'], fn (callable $take) => $this->files->pour($archive, $take(...), max(1, $until - time())), Rules::number('unpacked') * 1024 * 1024);
        $entries->check();
        $this->remember($job, ['last' => $entries->last(), 'total' => $entries->size()]);

        return $this->forward($job);
    }

    private function unpack(Job $job): int
    {
        $into = $job->folder().'/x';
        [$last, $size] = $job->data['last'];
        if (! isset($job->data['unpacking'])) {
            // What a try before left goes first, and only the node's yes is written down.
            if ($this->files->facts($into) !== null) {
                $this->files->remove($into);
            }
            $this->files->folder($into);
            $done = $this->files->unpack($job->data['from'], $into, 45);
            $this->remember($job, ['unpacking' => time()]);
            if (! $done) {
                return self::WAIT;
            }
        }
        if (($this->files->facts("$into/$last")['size'] ?? -1) !== $size) {
            throw_if(time() - $job->data['unpacking'] > self::ARCHIVE / 2, Refused::class, 'slow');

            return self::WAIT * 2;
        }

        return $this->forward($job);
    }

    /** Finds the save in what was unpacked and puts it where the game looks for it. */
    private function place(Job $job): int
    {
        if (! isset($job->data['phases'])) {
            $profile = $job->data['profile'];
            $pairs = Found::pairs($profile, $this->files, $job->folder().'/x', $job->data['to'], $job->data['root']);
            throw_if(in_array(true, $this->files->are(array_column($pairs, 1)), true), Refused::class, 'taken', $job->data['to']);
            // How what goes into each place looks, so that it is known again should this stop half way.
            $made = [];
            foreach ($this->files->tree(array_column($pairs, 0)) as $n => $found) {
                $made[$pairs[$n][1]] = Half::mark($found);
            }
            $this->remember($job, ['phases' => [$pairs], 'phase' => 0, 'made' => $made]);
            $job->save();
        }

        return $this->move($job);
    }

    private function start(Job $job): int
    {
        if ($this->state() === 'offline') {
            $this->power->send($this->server, 'start');
        }
        $this->remember($job, ['started' => time()]);

        return $this->forward($job);
    }

    private function watch(Job $job): int
    {
        if ($this->state() === 'running') {
            return $this->forward($job);
        }
        if (time() - $job->data['started'] > self::START) {
            $this->finish($job, 'no_answer');

            return self::NEXT;
        }

        return self::WAIT;
    }

    private function forward(Job $job): int
    {
        $next = $job->steps[array_search($job->step, $job->steps, true) + 1] ?? null;
        $this->remember($job, ['again' => 0]);
        if ($next === null) {
            $this->finish($job);
        } else {
            $job->step = $next;
            $job->percent = self::PERCENT[$next] ?? $job->percent;
        }

        return self::NEXT;
    }

    /** What was moved aside is written down, so that it can come back. */
    private function finish(Job $job, ?string $note = null): void
    {
        $this->keep($job);
        if (isset($job->data['from_kept'])) {
            Kept::query()->whereKey($job->data['from_kept'])->delete();
        }
        if (array_key_exists('label', $job->data) && ($server = $job->server()) !== null) {
            $own = Own::for($server);
            $own->label = $job->data['label'];
            $own->save();
        }
        $job->status = 'done';
        $job->note = $note;
        $job->percent = 100;
        $job->finished_at = now();
        if ($job->kind !== 'pack') {
            $this->log($job, $job->kind);
        }
        $this->tidy($job);
    }

    private function keep(Job $job): void
    {
        $pairs = $job->data['keep'] ?? [];
        $setting = isset($job->data['set']) ? $job->data['set'] : null;
        // Renaming, copying and uploading take nothing away: there is nothing to bring back.
        if (($job->data['kept'] ?? false) || ! in_array($job->kind, ['delete', 'wipe', 'switch', 'new', 'back'], true) || ($pairs === [] && ($setting === null || $job->kind === 'back'))) {
            return;
        }
        Kept::query()->create(['server_id' => $job->server_id, 'owner_id' => $job->owner_id, 'kind' => $job->kind, 'save' => $job->save, 'user_name' => $job->user_name,
            'folder' => $job->folder(), 'pairs' => $pairs, 'setting' => $setting, 'size' => $job->data['keep_size'] ?? 0]);
        $this->remember($job, ['kept' => true]);
    }

    /** Back to how it was. While the node is away this is tried again; what cannot be put back stays written down. */
    private function undo(Job $job, string $status, ?string $note = null, ?string $detail = null): int
    {
        if (($wait = $this->held($job)) !== null) {
            $this->remember($job, ['undoing' => [$status, $note, $detail]]);

            return $wait;
        }
        try {
            if ($job->data['set_done'] ?? false) {
                $this->write($job->data['set'], $job->data['set']['old']);
            }
            foreach (array_reverse(array_slice($job->data['phases'] ?? [], 0, ($job->data['phase'] ?? 0) + (($job->data['moving'] ?? false) ? 1 : 0))) as $round) {
                $back = $this->files->moved($round);
                if ($back !== []) {
                    $this->files->move($back);
                }
            }
            // Copies that are not whole go; there was nothing there before them.
            $made = [...array_column(array_slice($job->data['copy'] ?? [], 0, (int) ($job->data['copied'] ?? 0) + self::BATCH), 1), ...(array) ($job->data['beside'] ?? [])];
            if (($gone = array_keys(array_filter($this->files->are($made)))) !== []) {
                $this->files->remove(...array_map(strval(...), $gone));
            }
            // The folder that was made for the copy, and shelf folders that are empty again.
            if (($own = $job->data['own'] ?? null) !== null && $this->files->facts($own) !== null) {
                $this->files->remove($own);
            }
            foreach ($job->data['phases'] ?? [] as $round) {
                foreach (array_unique(array_map(fn (array $pair): string => implode('/', array_slice(explode('/', $pair[1]), 0, 2)), $round)) as $shelf) {
                    if (str_starts_with($shelf, Names::SHELF.'/') && $this->files->facts($shelf) !== null && $this->files->tree([$shelf])[0] === []) {
                        $this->files->remove($shelf);
                    }
                }
            }
            $this->tidy($job, true);
        } catch (Throwable $problem) {
            if (Files::away($problem)) {
                $this->remember($job, ['undoing' => [$status, $note, $detail]]);

                return self::TURN;
            }
            Files::note($problem);
            $status = 'failed';
            $note = self::left($job);
            $this->keep($job);
        }
        if (($job->data['was_running'] ?? false) && isset($job->data['stopping'])) {
            $state = rescue(fn (): string => $this->state(), 'unknown', false);
            if ($state === 'offline') {
                rescue(fn () => $this->power->send($this->server, 'start'));
            } elseif ($job->step === 'stop' && $note !== 'stop') {
                // The stop was asked for and the game still shuts down: started now it would only stop afterwards and stay off.
                $until = $job->data['restart_by'] ?? time() + self::STOP;
                if (time() < $until) {
                    $this->remember($job, ['undoing' => [$status, $note, $detail], 'restart_by' => $until]);

                    return self::WAIT;
                }
                $note = $status === 'cancelled' ? 'no_restart' : $note;
            }
        }
        $this->over($job, $status, $note, $detail);

        return self::NEXT;
    }

    /** The folder of the job goes when nothing in it is needed any more. */
    private function tidy(Job $job, bool $failed = false): void
    {
        rescue(function () use ($job, $failed): void {
            $folder = $job->folder();
            $needed = $job->kind === 'pack' && ! $failed || ($job->data['kept'] ?? false);
            if (! $needed && $this->files->facts($folder) !== null) {
                $this->files->remove($folder);
            } elseif ($needed && $this->files->facts("$folder/x") !== null) {
                $this->files->remove("$folder/x");
            }
            $sent = $job->data['sent'] ?? null;
            if ($sent !== null && $this->files->facts($sent) !== null) {
                $this->files->remove($sent);
            }
        }, report: false);
    }

    private function log(Job $job, string $what): void
    {
        $log = Activity::event("server:saves.$what")->subject($this->server)->property(['save' => $job->save, 'to' => $job->data['to'] ?? '']);
        if (($user = $job->user()) !== null) {
            $log->actor($user);
        }
        $log->log();
    }

    private function percent(Job $job, string $step, int $done, int $all): void
    {
        $from = self::PERCENT[$step];
        $job->percent = min(95, $from + (int) (40 * $done / max(1, $all)));
    }

    /** @param array<string, mixed> $more */
    private function remember(Job $job, array $more): void
    {
        $job->data = array_merge($job->data, $more);
    }
}
