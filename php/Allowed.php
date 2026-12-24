<?php

// Copied by ext/plans/share.sh, the same file in every extension: change it there, not here.

declare(strict_types=1);

namespace Saves;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/** What the extension Plans allows this extension on a server. Without Plans, or if Plans fails: open, and the default. */
final class Allowed
{
    private const ID = 'saves';

    public static function open(Server $server): bool
    {
        return self::ask(fn (): bool => \Plans\Plans::open(self::ID, $server), true);
    }

    /** $default is what the extension does without Plans; the same value as in plans.json. */
    public static function limit(Server $server, string $key, mixed $default): mixed
    {
        return self::ask(fn (): mixed => \Plans\Plans::limit(self::ID, $server, $key), $default) ?? $default;
    }

    private static function ask(callable $question, mixed $otherwise): mixed
    {
        try {
            return class_exists(\Plans\Plans::class) && app(ExtensionRepository::class)->enabled()->has('plans') ? $question() : $otherwise;
        } catch (Throwable $trouble) {
            report($trouble);

            return $otherwise;
        }
    }
}
