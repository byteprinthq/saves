<?php

declare(strict_types=1);

namespace Saves;

/** Reads and changes one value in a settings file and leaves every other byte as it was. */
final class Setting
{
    private static function pattern(string $format, string $key): string
    {
        $key = preg_quote($key, '~');

        return match ($format) {
            'xml' => "~(<property\\s+name\\s*=\\s*\"$key\"\\s+value\\s*=\\s*\")([^\"]*)(\")~",
            'json' => "~(\"$key\"\\s*:\\s*\")((?:[^\"\\\\]|\\\\.)*)(\")~",
            default => "~^([ \\t]*$key=)([^\\r\\n]*)()~mi",
        };
    }

    public static function read(string $format, string $content, string $key): ?string
    {
        // Settings that are commented out in XML do not count.
        $content = $format === 'xml' ? (string) preg_replace('~<!--.*?-->~s', '', $content) : $content;
        if (! preg_match(self::pattern($format, $key), $content, $found)) {
            return null;
        }

        return match ($format) {
            'xml' => html_entity_decode($found[2], ENT_QUOTES | ENT_XML1),
            'json' => (string) json_decode('"'.$found[2].'"'),
            default => trim($found[2]),
        };
    }

    /** Null when the file holds no such setting: then it is not guessed where it would go. */
    public static function write(string $format, string $content, string $key, string $value): ?string
    {
        $value = match ($format) {
            'xml' => htmlspecialchars($value, ENT_QUOTES | ENT_XML1),
            'json' => substr((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
            default => str_replace(["\r", "\n"], '', $value),
        };
        $comments = [];
        if ($format === 'xml') {
            $content = (string) preg_replace_callback('~<!--.*?-->~s', function (array $one) use (&$comments): string {
                $comments[] = $one[0];

                return "\0".(count($comments) - 1)."\0";
            }, $content);
        }
        $new = preg_replace_callback(self::pattern($format, $key), fn (array $found): string => $found[1].$value.$found[3], $content, 1, $count);
        foreach ($comments as $place => $comment) {
            $new = str_replace("\0$place\0", $comment, (string) $new);
        }

        return $count === 1 ? $new : null;
    }
}
