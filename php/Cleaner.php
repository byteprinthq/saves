<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/** Every hour: what was kept long enough goes for good, and finished archives and forgotten uploads go, too. */
final class Cleaner
{
    /** Uploads nobody did anything with, and leftovers of jobs, in seconds. */
    private const int LEFT = 6 * 3600;

    /** Asked before anything runs: is there a kept copy or a job that could leave something behind? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Job::query()->exists() || Kept::query()->exists() || Cache::get('savex:uploads', []) !== [], false, false);
    }

    public static function run(float $until = INF): void
    {
        $days = Rules::number('days');
        $old = $days === 0 ? collect() : Kept::query()->where('created_at', '<', now()->subDays($days))->get();
        $recent = Job::query()->where('finished_at', '>', now()->subDays(3))->pluck('server_id')->all();
        $busy = Job::query()->where('status', 'running')->pluck('server_id')->all();
        $half = Job::query()->where('note', 'left')->pluck('server_id')->all();
        $ids = array_diff(array_unique([...$old->pluck('server_id')->all(), ...$recent, ...$half, ...array_keys(Cache::get('savex:uploads', []))]), $busy);
        foreach (Server::query()->whereIn('id', $ids)->get()->shuffle() as $server) {
            if (microtime(true) > $until) {
                break;
            }
            if (Round::leftOut($server->node_id)) {
                continue;
            }
            try {
                Alone::on($server, fn () => self::server($server, $old->where('server_id', $server->id)->all()));
            } catch (Throwable $problem) {
                if (Round::noAnswer($problem)) {
                    Round::leaveOut($server->node_id);
                }
                // Its node does not answer, or somebody is at work there. The next hour comes.
            }
        }
        // One that got stuck may hold the only copy of something. It stays until a person decides.
        Job::query()->where('status', '!=', 'running')->where('finished_at', '<', now()->subDays(90))->where(fn ($query) => $query->whereNull('note')->orWhereNotIn('note', ['stuck', 'held']))->delete();
    }

    /** @param array<int, Kept> $old */
    private static function server(Server $server, array $old): void
    {
        if (Job::moving($server)) {
            return;
        }
        $files = new Files($server);
        // What a copy or an import left half made goes now that the node answers, as far as it is certainly theirs.
        foreach (Job::query()->where('server_id', $server->id)->where('note', 'left')->get() as $job) {
            if (($there = Half::claim($job, $files)) !== null) {
                $files->remove(...$there);
                $job->note = 'node';
                $job->save();
            }
        }
        $gone = array_flip(array_map(fn (Kept $kept): string => basename($kept->folder), $old));
        $stay = [];
        foreach (Kept::query()->where('server_id', $server->id)->pluck('folder') as $folder) {
            if (! isset($gone[basename((string) $folder)])) {
                $stay[basename((string) $folder)] = true;
            }
        }
        $known = [];
        foreach (Job::query()->where('server_id', $server->id)->get() as $job) {
            $known[(string) $job->id] = true;
            if ($job->ready() || $job->status === 'running' || in_array($job->note, ['stuck', 'held'], true)) {
                $stay[(string) $job->id] = true;
            }
        }
        $over = [];
        foreach ($files->in(Names::FOLDER) as $name => $one) {
            $name = (string) $name;
            // Only names we gave ourselves. A number nobody knows (the database was set back) may be the only copy of something.
            $upload = preg_match('/^in-[0-9a-f]{16}$/D', $name) === 1;
            if (! isset($stay[$name]) && (isset($gone[$name]) || ($one['changed'] < time() - self::LEFT && ($upload || isset($known[$name]))))) {
                $over[] = Names::FOLDER.'/'.$name;
            }
        }
        if ($over !== []) {
            $files->remove(...$over);
        }
        foreach ($old as $kept) {
            $kept->delete();
        }
    }
}
