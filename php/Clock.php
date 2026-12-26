<?php

declare(strict_types=1);

namespace Saves;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Every minute: starts the planned wipes that are due, early enough for their first warning. */
final class Clock
{
    /** The panel was away longer than this: then the wipe is left out. Nobody expects it hours later. */
    private const int LATE = 3600;

    /** Minutes before the hour from which the job exists. */
    private const int LOCK = 5;

    /** Asked before anything runs: is a wipe planned within a day and its warnings, or is work going on? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => self::soon()->exists() || Job::query()->where('status', 'running')->exists(), false, false);
    }

    /** Inside the schedule: what looks at a server asks its node, so that goes to the queue. */
    public static function minute(): void
    {
        Work::wake();
        if (self::soon()->exists()) {
            Round::dispatch('clock');
        }
    }

    public static function tick(): void
    {
        Work::wake();
        self::plans();
    }

    private static function soon(): Builder
    {
        return Plan::query()->where('on', true)->where('next_at', '<=', now()->addMinutes(1441));
    }

    /** The nearest first. After $until no further server is looked at: what is left comes the next minute. */
    public static function plans(float $until = INF): void
    {
        foreach (self::soon()->orderBy('next_at')->get() as $plan) {
            if (microtime(true) > $until) {
                return;
            }
            try {
                $server = $plan->server();
                if ($server !== null && ! Round::leftOut($server->node_id)) {
                    Alone::on($server, fn () => self::look($plan->id));
                }
            } catch (Throwable $problem) {
                if (isset($server) && Round::noAnswer($problem)) {
                    Round::leaveOut($server->node_id);
                }
                // One server's trouble does not keep the others waiting. A busy one is looked at again in a minute.
                if (! $problem instanceof Refused) {
                    Files::note($problem);
                }
            }
        }
    }

    private static function look(int $id): void
    {
        $plan = Plan::query()->where('on', true)->find($id);
        $due = $plan?->next_at;
        if ($due === null || $due->getTimestamp() - max([0, ...$plan->minutes]) * 60 > time() + 30) {
            return;
        }
        $left = $due->getTimestamp() - time();
        // The page is locked only shortly before the hour. Earlier warnings are said without a job.
        $near = array_values(array_filter($plan->minutes, fn (int $minute): bool => $minute <= self::LOCK));
        if ($left > max([0, ...$near]) * 60 + 30) {
            self::remind($plan, $left);

            return;
        }
        $server = $plan->server();
        $user = $plan->user_id === null ? null : User::query()->find($plan->user_id);
        $note = null;
        if (time() - $due->getTimestamp() > self::LATE) {
            $note = 'late';
        } elseif (! self::may($user, $server)) {
            $note = 'rights';
        } elseif (! Allowed::open($server) || (int) Allowed::limit($server, 'planned', 2) === 0 || $server->isSuspended()) {
            $note = 'closed';
        } else {
            $jobs = new Jobs($server);
            $save = $jobs->profile === null ? null : array_values(array_filter($jobs->saves(), fn (array $one): bool => $jobs->inUse($one) === true))[0] ?? null;
            if ($save === null) {
                $note = 'no_save';
            } else {
                $running = $jobs->state() !== 'offline';
                $steps = [...($near !== [] && $running ? ['warn'] : []), 'stop', 'prepare', 'move', ...($running && $plan->start ? ['start', 'watch'] : [])];
                $jobs->begin($user, $plan->user_name, 'wipe', $save['name'], $steps, ['due' => $due->getTimestamp(), 'minutes' => $near, 'degree' => $plan->degree,
                    'was_running' => $running, 'language' => $user->language]);
            }
        }
        $plan->last = $note ?? 'ok';
        $plan->next_at = Dates::next($plan->rule, max($due->toDateTimeImmutable(), new DateTimeImmutable));
        $plan->save();
    }

    private static function may(?User $user, Server $server): bool
    {
        return $user !== null && $user->can('ext.saves.delete', $server) && $user->can('file.delete', $server) && $user->can('control.stop', $server) && $user->can('control.start', $server);
    }

    /** Says a warning that is long before the hour, once, when the server runs and the game can be told. */
    private static function remind(Plan $plan, int $left): void
    {
        $key = "savex:told:{$plan->id}:{$plan->next_at?->getTimestamp()}";
        $told = (array) Cache::get($key, []);
        $due = array_values(array_filter($plan->minutes, fn (int $minute): bool => $minute > self::LOCK && $left <= $minute * 60 + 30));
        $server = $plan->server();
        if (array_diff($due, $told) === [] || $server === null || $server->isSuspended()) {
            return;
        }
        $user = $plan->user_id === null ? null : User::query()->find($plan->user_id);
        if (! self::may($user, $server) || ! Allowed::open($server)) {
            return;
        }
        $jobs = new Jobs($server);
        $line = $jobs->profile === null || $jobs->state() !== 'running' ? null
            : Profiles::warning($jobs->profile, (string) trans('ext-saves::settings.warning', ['minutes' => max(1, (int) round($left / 60))], $user->language));
        if ($line !== null) {
            app(SendsServerCommands::class)->send($server, $line);
        }
        Cache::put($key, array_values(array_unique([...$told, ...$due])), 2 * 86400);
    }
}
