<?php

declare(strict_types=1);

namespace Saves;

/** Names of saves and paths on a server. */
final class Names
{
    /** Where this extension keeps things on a server. */
    public const string FOLDER = '.saves';

    /** Saves of games with one fixed place wait here to be switched to. */
    public const string SHELF = 'saves-shelf';

    /** A name a new save can have. It becomes a file or folder name and may go into a settings file. */
    public static function good(string $name, bool $nested = false): bool
    {
        $one = '[\p{L}\p{N}_](?:[\p{L}\p{N}_ .-]{0,46}[\p{L}\p{N}_])?';

        return preg_match($nested ? "~^$one/$one$~Du" : "~^$one$~Du", $name) === 1;
    }

    /** A relative path inside the server that stays inside it and is none of our own. */
    public static function path(string $path): bool
    {
        return $path !== '' && strlen($path) <= 200 && preg_match('~[\\\\\x00-\x1f\x7f*?]|^/|/$|//|(^|/)\.{1,2}(/|$)~', $path) !== 1
            && ! preg_match('~^(\.saves|'.self::SHELF.'|\.trash|\.worlds|\.rusttools|\.factorio)(/|$)~i', $path);
    }
}
