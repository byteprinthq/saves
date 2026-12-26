<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Throwable;

/**
 * What the schedule of the panel only asks for, because it asks nodes: it runs in the queue, one of each kind at a time, so that a
 * node that is slow holds up no schedule of any server.
 */
final class Round implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds after which nothing further is asked. What is left comes the next time. */
    private const int SECONDS = 25;

    /** Seconds a node that did not answer is left alone. */
    private const int REST = 300;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    /** @param 'clock'|'clean' $what */
    public function __construct(public readonly string $what)
    {
        $this->onQueue('low');
    }

    public function uniqueId(): string
    {
        return $this->what;
    }

    public function handle(): void
    {
        $until = microtime(true) + self::SECONDS;
        match ($this->what) {
            'clock' => Clock::plans($until),
            'clean' => Cleaner::run($until),
        };
    }

    /**
     * Only a node that could not be reached at all, or did not answer in time, is left alone. An error it answers with, for example about the
     * files of one server, says nothing about the others on it.
     */
    public static function noAnswer(Throwable $problem): bool
    {
        for ($one = $problem; $one !== null; $one = $one->getPrevious()) {
            if ($one instanceof DaemonConnectionException && $one->getPrevious() instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    public static function leaveOut(int $node): void
    {
        Cache::put("saves:silent:$node", true, self::REST);
    }

    public static function leftOut(int $node): bool
    {
        return Cache::has("saves:silent:$node");
    }
}
