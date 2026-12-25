<?php

declare(strict_types=1);

namespace Saves;

/**
 * Whether this run of the panel can need our routes. The panel goes through all its routes again for every extension it starts, so routes
 * that nobody asks for make every page slower. The same file in every extension.
 */
final class OwnRoutes
{
    /** These start the panel anew for every answer. Whatever starts it once for many answers gets every route. */
    private const array ONE_ANSWER = ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed'];

    /** Started every minute, and never looking at a route. */
    private const array EVERY_MINUTE = ['schedule:run', 'schedule:finish', 'p:schedule:process'];

    public static function needed(string $id): bool
    {
        if (PHP_SAPI === 'cli') {
            return ! in_array($_SERVER['argv'][1] ?? '', self::EVERY_MINUTE, true);
        }

        return ! in_array(PHP_SAPI, self::ONE_ANSWER, true) || str_contains('/'.request()->decodedPath().'/', "/extensions/$id/");
    }
}
