<?php

declare(strict_types=1);

namespace Saves;

/**
 * The saves of a server, found by its profile. A save is a list of paths (files or folders), each from the folder of the server,
 * below a base: everything below the base keeps its place when the save is copied, renamed or packed.
 */
final class Shelf
{
    public const string CURRENT = 'current';

    /** The folder the saves lie in: the first of the known ones that is there. */
    public static function root(array $profile, Files $files): string
    {
        foreach ($profile['roots'] as $root) {
            if ($root === '' || ($files->facts($root)['folder'] ?? false)) {
                return $root;
            }
        }

        return $profile['roots'][0];
    }

    /** A name below a folder of saves. The folder of the server itself is ''. */
    public static function below(string $root, string $name): string
    {
        return $root === '' ? $name : "$root/$name";
    }

    /**
     * @return array<string, array{name: string, base: string, paths: list<string>, shelved: bool}> by name. For a game with a fixed place the one
     *         in place has the name "current".
     */
    public static function all(array $profile, Files $files): array
    {
        $all = [];
        $add = function (string $name, string $base, array $paths, bool $shelved = false) use (&$all): void {
            $all[$name] = ['name' => $name, 'base' => $base, 'paths' => $paths, 'shelved' => $shelved];
        };
        if ($profile['shape'] === 'fixed') {
            if (($now = self::fixed($profile, $files, '')) !== []) {
                $add(self::CURRENT, '', $now);
            }
            foreach ($files->in(Names::SHELF) as $name => $one) {
                $base = Names::SHELF."/$name";
                if ($one['folder'] && Names::good((string) $name) && (string) $name !== self::CURRENT && ($paths = self::fixed($profile, $files, $base)) !== []) {
                    $add((string) $name, $base, $paths, true);
                }
            }

            return $all;
        }
        $root = self::root($profile, $files);
        $in = $files->in($root);
        if ($profile['shape'] === 'files') {
            foreach ($in as $file => $one) {
                foreach ($profile['main'] as $ending) {
                    if (! $one['folder'] && str_ends_with((string) $file, ".$ending") && ($name = substr((string) $file, 0, -strlen($ending) - 1)) !== '') {
                        $paths = [];
                        foreach ($profile['with'] as $with) {
                            if (isset($in["$name.$with"]) && ! $in["$name.$with"]['folder']) {
                                $paths[] = self::below($root, "$name.$with");
                            }
                        }
                        $add($name, $root, $paths);
                    }
                }
            }

            return $all;
        }
        foreach ($in as $folder => $one) {
            if (! $one['folder'] || str_starts_with((string) $folder, '.')) {
                continue;
            }
            if ($profile['shape'] === 'folders') {
                $add((string) $folder, $root, [self::below($root, (string) $folder)]);

                continue;
            }
            foreach ($files->in(self::below($root, (string) $folder)) as $second => $two) {
                if ($two['folder'] && ! str_starts_with((string) $second, '.')) {
                    $add("$folder/$second", $root, [self::below($root, "$folder/$second")]);
                }
            }
        }

        return $all;
    }

    /** The paths of a game with a fixed place that are there below $base. A star stands for one folder. @return list<string> */
    private static function fixed(array $profile, Files $files, string $base): array
    {
        $found = [];
        foreach ($profile['paths'] as $pattern) {
            $tries = [$base === '' ? [] : explode('/', $base)];
            foreach (explode('/', $pattern) as $part) {
                $next = [];
                foreach ($tries as $sofar) {
                    $here = $files->in(implode('/', $sofar));
                    foreach ($part === '*' ? array_keys(array_filter($here, fn (array $one): bool => $one['folder'])) : (isset($here[$part]) ? [$part] : []) as $name) {
                        $next[] = [...$sofar, (string) $name];
                    }
                }
                $tries = $next;
            }
            foreach ($tries as $parts) {
                $found[] = implode('/', $parts);
            }
        }

        return $found;
    }

    /** The files of a save with size and time. @param array{paths: list<string>} $save @return array<string, array{0: int, 1: int}> path => size, time */
    public static function content(array $save, Files $files): array
    {
        $all = [];
        foreach ($files->tree($save['paths']) as $place => $found) {
            foreach ($found as $below => $facts) {
                $all[$save['paths'][$place].$below] = $facts;
            }
        }

        return $all;
    }

    /** A path of a save as it lies below another base, or with another name. */
    public static function renamed(array $profile, array $save, string $path, string $name, string $root): string
    {
        if ($profile['shape'] === 'fixed') {
            $inner = $save['base'] === '' ? $path : substr($path, strlen($save['base']) + 1);

            return ($name === self::CURRENT ? '' : Names::SHELF."/$name/").$inner;
        }
        if ($profile['shape'] === 'files') {
            $file = basename($path);

            return self::below($root, $name.substr($file, strlen(basename($save['name']))));
        }

        return self::below($root, $name);
    }
}
