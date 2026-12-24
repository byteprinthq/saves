<?php

declare(strict_types=1);

namespace Saves;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** One change at a time for each server, whoever makes it: a person, or the hourly cleaning. */
final class Alone
{
    /** Longer than any request may run, so it does not end under somebody's hands. It is given back as soon as the work is over. */
    private const int SECONDS = 600;

    /**
     * @template T
     *
     * @param  Closure(Lock): T  $do
     * @return T
     */
    public static function on(Server $server, Closure $do): mixed
    {
        $lock = Cache::lock("savex:server:$server->id", self::SECONDS);
        throw_unless($lock->get(), Refused::class, 'busy');
        try {
            throw_if(Job::runningOn($server) !== null, Refused::class, 'busy');

            return $do($lock);
        } finally {
            $lock->release();
        }
    }
}
