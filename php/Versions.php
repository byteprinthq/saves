<?php

declare(strict_types=1);

namespace Saves;

/** What the first bytes of a save say about it. Anything that does not look as expected gives null, and the page shows nothing. */
final class Versions
{
    /** @return array{version: string, name?: string, hours?: float}|null */
    public static function read(string $kind, string $head): ?array
    {
        return match ($kind) {
            'satisfactory' => self::satisfactory($head),
            'mindustry' => self::mindustry($head),
            default => null,
        };
    }

    /** Header of the file as the wiki of the game describes it. */
    private static function satisfactory(string $head): ?array
    {
        if (strlen($head) < 16) {
            return null;
        }
        [$header, $save, $build] = array_values(unpack('V3', $head));
        if ($header < 8 || $header > 40 || $save > 200 || $build < 100_000 || $build > 100_000_000) {
            return null;
        }
        $at = 12;
        $text = function () use (&$at, $head): ?string {
            if (strlen($head) < $at + 4) {
                return null;
            }
            $length = unpack('l', substr($head, $at, 4))[1];
            $bytes = $length < 0 ? -$length * 2 : $length;
            if ($bytes > 4000 || strlen($head) < $at + 4 + $bytes) {
                return null;
            }
            $raw = substr($head, $at + 4, $bytes);
            $at += 4 + $bytes;

            return rtrim($length < 0 ? (string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : mb_scrub($raw), "\0");
        };
        $found = ['version' => "build $build"];
        if ($header >= 14 && $text() === null) {
            return $found;
        }
        // map, options
        if ($text() === null || $text() === null) {
            return $found;
        }
        if (($session = $text()) !== null && $session !== '' && strlen($head) >= $at + 4) {
            $found['name'] = mb_substr($session, 0, 60);
            $found['hours'] = round(unpack('V', substr($head, $at, 4))[1] / 3600, 1);
        }

        return $found;
    }

    /** A zlib stream that starts with "MSAV" and the number of the save format. */
    private static function mindustry(string $head): ?array
    {
        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        $plain = $inflate === false ? false : @inflate_add($inflate, substr($head, 0, 512));
        if (! is_string($plain) || strlen($plain) < 8 || ! str_starts_with($plain, 'MSAV')) {
            return null;
        }
        $number = unpack('N', substr($plain, 4, 4))[1];

        return $number > 0 && $number < 1000 ? ['version' => "format $number"] : null;
    }
}
