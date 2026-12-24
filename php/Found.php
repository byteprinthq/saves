<?php

declare(strict_types=1);

namespace Saves;

/** The save inside of an unpacked archive, whatever folder of it it lies in. */
final class Found
{
    /** @return list<array{0: string, 1: string}> from, to */
    public static function pairs(array $profile, Files $files, string $inside, string $name, string $root): array
    {
        $all = [];
        $folders = [];
        [$found] = $files->tree([$inside]);
        foreach (array_keys($found) as $below) {
            $path = ltrim((string) $below, '/');
            $all[] = $path;
            for ($folder = Files::parent($path); $folder !== ''; $folder = Files::parent($folder)) {
                $folders[$folder] = true;
            }
        }
        $at = fn (string $path): string => $path === '' ? $inside : "$inside/$path";

        return array_map(fn (array $pair): array => [$at($pair[0]), $pair[1]], self::match($profile, $all, array_map(strval(...), array_keys($folders)), $name, $root));
    }

    /**
     * @param  list<string>  $files  paths in the archive
     * @param  list<string>  $folders
     * @return list<array{0: string, 1: string}>
     */
    public static function match(array $profile, array $files, array $folders, string $name, string $root): array
    {
        if ($profile['shape'] === 'files') {
            $mains = [];
            foreach ($files as $path) {
                foreach ($profile['main'] as $ending) {
                    if (str_ends_with($path, ".$ending")) {
                        $mains[] = substr($path, 0, -strlen($ending) - 1);
                    }
                }
            }
            throw_if($mains === [], Refused::class, 'no_save');
            throw_if(count($mains) > 1, Refused::class, 'many');
            $pairs = [];
            foreach ($profile['with'] as $ending) {
                if (in_array("$mains[0].$ending", $files, true)) {
                    $pairs[] = ["$mains[0].$ending", Shelf::below($root, "$name.$ending")];
                }
            }

            return $pairs;
        }
        if ($profile['shape'] === 'fixed') {
            $pairs = [];
            foreach ($profile['paths'] as $pattern) {
                // As much of the end of the pattern as the archive holds: the whole way to it, or only the last folder.
                $parts = explode('/', $pattern);
                for ($from = 0; $from < count($parts); $from++) {
                    $tail = '~^(?:.*/)?'.str_replace('\*', '[^/]+', preg_quote(implode('/', array_slice($parts, $from)), '~')).'$~D';
                    $hits = array_values(array_filter([...$files, ...$folders], fn (string $path): bool => preg_match($tail, $path) === 1));
                    if ($hits === []) {
                        continue;
                    }
                    throw_if(count($hits) > 1, Refused::class, 'many');
                    // Where the pattern has a star and the archive does not say which folder it is, it cannot be placed.
                    $inner = $pattern;
                    foreach (array_keys($parts, '*', true) as $star) {
                        $given = explode('/', $hits[0]);
                        $place = count($given) - (count($parts) - $star);
                        throw_if($place < 0 || $from > $star, Refused::class, 'no_save');
                        $inner = preg_replace('/\*/', $given[$place], $inner, 1);
                    }
                    $pairs[] = [$hits[0], Names::SHELF."/$name/$inner"];
                    break;
                }
            }
            throw_if($pairs === [], Refused::class, 'no_save');

            return $pairs;
        }
        // A save that is a folder: the one that holds the marker file, else the only folder on top, else the archive itself.
        if ($profile['marker'] !== null) {
            $marked = array_values(array_filter($files, fn (string $path): bool => basename($path) === $profile['marker'] && ! preg_match('~(^|/)backup/~i', $path)));
            throw_if($marked === [], Refused::class, 'no_save');
            throw_if(count($marked) > 1, Refused::class, 'many');
            $folder = Files::parent($marked[0]);
        } else {
            $top = array_unique(array_map(fn (string $path): string => explode('/', $path)[0], $files));
            $folder = count($top) === 1 && in_array(reset($top), $folders, true) ? (string) reset($top) : '';
            // Two folders deep: world and save.
            if ($profile['shape'] === 'nested' && $folder !== '') {
                $second = array_unique(array_map(fn (string $path): string => implode('/', array_slice(explode('/', $path), 0, 2)), $files));
                $folder = count($second) === 1 && in_array(reset($second), $folders, true) ? (string) reset($second) : $folder;
            }
        }

        return [[$folder, Shelf::below($root, $name)]];
    }
}
