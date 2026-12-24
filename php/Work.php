<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** One short step of a job; the next one follows by itself. */
final class Work implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /** Steps catch their own problems. A step that runs twice sees by its number that it is not its turn any more. */
    public int $tries = 5;

    public int $timeout = 300;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $which, private readonly int $tick) {}

    public function handle(Steps $steps): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock('savex:work:'.$this->which, 320);
        if (! $lock->get()) {
            return;
        }
        try {
            $job = Job::query()->find($this->which);
            if ($job === null || $job->status !== 'running' || $job->tick !== $this->tick) {
                return;
            }
            $wait = $steps->run($job);
            $job->tick++;
            $job->save();
        } finally {
            $lock->release();
        }
        if ($job->status === 'running') {
            self::next($job, $wait);
        }
    }

    public static function next(Job $job, int $seconds): void
    {
        $next = new self($job->id, $job->tick);
        $next->delay = $seconds > 0 ? $seconds : null;
        dispatch($next);
    }

    /** Every minute: a job whose step got lost, because the worker was restarted, goes on. */
    public static function wake(): void
    {
        foreach (Job::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(6))->get() as $job) {
            $job->tick++;
            $job->updated_at = now();
            $job->save();
            self::next($job, 0);
        }
    }
}
