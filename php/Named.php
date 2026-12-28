<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Events\Extensions\ExtensionLoadFailed;
use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;

/**
 * Everything of Bloxent is free, and our name on it is what we ask for it (LICENSE). Where the name was taken out, our extensions stop.
 * The panel itself goes on, nothing is deleted, nobody is told, and with the name back everything works again by itself.
 * Other changes to the code are allowed and are not looked at. The same file in every extension.
 */
final class Named
{
    /** The fingerprint of this extension, made once by Zrzur. */
    public const string MARK = '527aaa091a0357eece55f36c5c491343';

    private const string LINK = 'https://zrzur.com';

    private const string WHY = 'The name "Bloxent by Zrzur" was taken out of %s. It has to stay, the license says so. Until it is back, the extensions of Bloxent do not work. Your panel and your data are not touched. Install the extension anew to bring it back.';

    /** @throws InvalidExtensionException */
    public static function orStop(string $id, string $folder): void
    {
        if (! self::asked($id)) {
            return;
        }
        $without = self::surely($folder, true) ? $id : self::another($folder);
        if ($without === null) {
            return;
        }
        $why = sprintf(self::WHY, $without);
        self::once($id, $why);
        throw new InvalidExtensionException($why);
    }

    /** Looked at when a page of the panel is opened, on our own addresses and on the command line. Other answers do not wait for it. */
    private static function asked(string $id): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        $path = '/'.request()->decodedPath().'/';

        return ! str_starts_with($path, '/api/') || str_contains($path, "/extensions/$id/");
    }

    /** One without the name stops all of ours. What cannot be read there does not count: it may just be on its way. */
    private static function another(string $folder): ?string
    {
        // Looked up once for all of ours.
        if (app()->bound('byteprint.without')) {
            return app('byteprint.without') ?: null;
        }
        $found = '';
        foreach (glob(dirname($folder).'/*/fingerprint.json') ?: [] as $file) {
            // Others may have a file of this name too, and theirs is not our business.
            if (preg_match('/bloxent/i', (string) @file_get_contents($file)) === 1 && self::surely(dirname($file), false)) {
                $found = basename(dirname($file));
                break;
            }
        }
        app()->instance('byteprint.without', $found);

        return $found ?: null;
    }

    /** Seen twice: while an extension is being updated its files are away, or half written, for a moment. */
    private static function surely(string $folder, bool $own): bool
    {
        if (! self::lost($folder, $own)) {
            return false;
        }
        // One wait for all of ours together, however many are without it: a page must not get slow.
        if (! app()->bound('byteprint.waited')) {
            app()->instance('byteprint.waited', true);
            usleep(250_000);
            clearstatcache();
        }

        return self::lost($folder, $own);
    }

    private static function lost(string $folder, bool $own): bool
    {
        $says = static function (string $file, string ...$words) use ($folder, $own): bool {
            $text = is_file("$folder/$file") ? @file_get_contents("$folder/$file") : false;
            if ($text === false) {
                // There, but not readable: a fault of the machine, not of a person.
                return ! $own || is_file("$folder/$file");
            }
            foreach ($words as $word) {
                if ($word[0] === '/' ? preg_match($word, $text) !== 1 : ! str_contains($text, $word)) {
                    return false;
                }
            }

            return true;
        };

        // Without the year: the next one must not stop those of this one.
        return ! $says('LICENSE', '/Copyright \(c\) [\d ,-]+Zrzur/')
            || ! $says('extension.json', '"Zrzur"')
            || ! $says('fingerprint.json', '"Zrzur"', self::LINK)
            // Without its page an extension does not work anyway, and while somebody builds one it is not there.
            || (is_file("$folder/dist/client.js") && ! $says('dist/client.js', self::LINK, 'Bloxent by'));
    }

    /** The panel writes a line for every refusal, at every page. One an hour is enough for its log. */
    private static function once(string $id, string $why): void
    {
        if (rescue(fn (): bool => Cache::add("byteprint:named:$id", 1, 3600), true, false) || config('logging.channels.null') === null) {
            return;
        }
        $was = Log::getDefaultDriver();
        $back = static fn () => Log::setDefaultDriver($was);
        // The panel says this right after its line.
        Event::listen(ExtensionLoadFailed::class, static function (ExtensionLoadFailed $event) use ($id, $back): void {
            $event->identifier === $id && $back();
        });
        app()->booted($back);
        Log::setDefaultDriver('null');
    }
}
