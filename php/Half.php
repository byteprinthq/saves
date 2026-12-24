<?php

declare(strict_types=1);

namespace Saves;

/**
 * What a copy or an import that could not be taken back left half made. The job claims those places only as long as every file there is
 * certainly its own. Anything else, and anything that cannot be told, stays and is shown: losing nothing matters more than tidiness.
 */
final class Half
{
    /** The clocks of the node and of the panel may differ by this. */
    private const int SKEW = 60;

    /** How one place looked when the job made it. @param array<string, array{0: int, 1: int}> $files below it => size, time */
    public static function mark(array $files): string
    {
        ksort($files, SORT_STRING);

        return sha1((string) json_encode($files));
    }

    /**
     * What the job still claims, to be hidden or cleared away. Null when it claims nothing any more; that is written down, and it never claims again.
     *
     * @return list<string>|null
     */
    public static function claim(Job $job, Files $files): ?array
    {
        $data = $job->data;
        $places = isset($data['own']) ? [(string) $data['own']] : array_column(array_slice($data['copy'] ?? [], 0, (int) ($data['copied'] ?? 0) + 100), 1);
        foreach ($data['phases'] ?? [] as $round) {
            $places = [...$places, ...array_column($round, 1)];
        }
        $beside = array_map(strval(...), (array) ($data['beside'] ?? []));
        $there = array_map(strval(...), array_keys(array_filter($files->are([...$places, ...$beside]))));
        if ($there !== [] && self::all($job, $files, $there, $beside)) {
            return $there;
        }
        $job->note = $there === [] ? 'node' : 'half';
        $job->save();

        return null;
    }

    /** @param list<string> $there @param list<string> $beside */
    private static function all(Job $job, Files $files, array $there, array $beside): bool
    {
        $from = (int) $job->created_at?->getTimestamp() - self::SKEW;
        $till = (int) $job->finished_at?->getTimestamp() + self::SKEW;
        $sizes = [];
        foreach ($job->data['copy'] ?? [] as $pair) {
            $sizes[$pair[1]] = $pair[2] ?? null;
        }
        foreach ($files->tree($there) as $n => $found) {
            // An import moves files that keep the time they had in the archive: only what was noted down then tells.
            if ($job->kind === 'import') {
                if (($job->data['made'][$there[$n]] ?? null) !== self::mark($found)) {
                    return false;
                }

                continue;
            }
            foreach ($found as $below => [$size, $changed]) {
                $path = $there[$n].$below;
                $mine = in_array($path, $beside, true) || ($sizes[$path] ?? null) === $size;
                if (! $mine || $changed < $from || $changed > $till) {
                    return false;
                }
            }
        }

        return true;
    }
}
