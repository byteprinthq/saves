<?php

declare(strict_types=1);

namespace Saves;

use Pterodactyl\Models\Server;

/** What is known of each game: where its saves lie, what belongs to one, which setting picks it. */
final class Profiles
{
    /** Games that have tools of their own for wiping: id of the extension, its page. */
    public const array ELSEWHERE = [
        'rust' => ['invocation' => 'RustDedicated', 'game' => 'Rust', 'extension' => 'rusttools'],
        'ark' => ['invocation' => 'ShooterGameServer|ArkAscendedServer', 'game' => 'ARK', 'extension' => 'arktools'],
        'zomboid' => ['invocation' => 'ProjectZomboid|start-server\.sh .*-servername', 'game' => 'Project Zomboid', 'extension' => 'zomboidtools'],
        'factorio' => ['invocation' => 'bin/x64/factorio\b.*--start-server', 'game' => 'Factorio', 'extension' => 'factorio'],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $all = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            foreach (glob(dirname(__DIR__).'/games/*.json') ?: [] as $file) {
                $one = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
                self::$all[$one['id']] = self::complete($one);
            }
        }

        return self::$all;
    }

    /** @param array<string, mixed> $one @return array<string, mixed> */
    private static function complete(array $one): array
    {
        return $one + ['roots' => [''], 'main' => [], 'with' => [], 'paths' => [], 'marker' => null, 'active' => [], 'save' => [], 'warn' => null, 'escape' => null, 'spaces' => null,
            'wipes' => [['id' => 'all']], 'keeps' => [], 'notes' => [], 'create' => false, 'version' => null, 'live' => false, 'custom' => false, 'invocation' => ''];
    }

    /**
     * The name of a game as a heading. Names stay as they are in every language, but for the one that joins two with a word.
     *
     * @param  array<string, mixed>  $profile
     */
    public static function name(array $profile): string
    {
        return $profile['id'] === 'terraria' ? (string) trans('ext-saves::ui.terraria_game', [], request()->user()?->language) : $profile['game'];
    }

    public static function detect(string $invocation): ?string
    {
        foreach (self::all() as $id => $one) {
            if (preg_match('~(?<![A-Za-z])(?:'.$one['invocation'].')~i', $invocation)) {
                return $id;
            }
        }

        return null;
    }

    public static function elsewhere(string $invocation): ?string
    {
        foreach (self::ELSEWHERE as $id => $one) {
            if (preg_match('~(?:'.$one['invocation'].')~i', $invocation)) {
                return $id;
            }
        }

        return null;
    }

    /** The profile of a server: the one somebody chose or wrote, else the one its start command shows. @return array<string, mixed>|null */
    public static function of(Server $server, ?Own $own): ?array
    {
        if ($own?->custom !== null) {
            return self::custom($own->custom);
        }
        $id = $own?->game ?? self::detect((string) $server->startup);
        $profile = $id === null ? null : (self::all()[$id] ?? null);
        // TShock writes its worlds into the folder of the server itself, unless somebody made the folder the plain server uses.
        if ($id === 'terraria' && preg_match('~TShock~i', (string) $server->startup)) {
            $profile['roots'][] = '';
        }

        return $profile;
    }

    /**
     * A profile somebody wrote for their own server.
     *
     * @param  array<string, mixed>  $own  name, shape, folder, ending, variable, save, warn
     * @return array<string, mixed>
     */
    public static function custom(array $own): array
    {
        $files = $own['shape'] === 'files';
        $fixed = $own['shape'] === 'fixed';

        return self::complete([
            'id' => 'custom', 'game' => $own['name'], 'shape' => $own['shape'], 'custom' => true,
            'roots' => $fixed ? [''] : [$own['folder']], 'paths' => $fixed ? [$own['folder']] : [],
            'main' => $files ? [$own['ending']] : [], 'with' => $files ? [$own['ending']] : [],
            'active' => ($own['variable'] ?? '') === '' ? [] : [['var' => $own['variable']]],
            'save' => ($own['save'] ?? '') === '' ? [] : [$own['save']],
            'warn' => ($own['warn'] ?? '') === '' ? null : $own['warn'],
            'create' => ($own['variable'] ?? '') !== '',
        ]);
    }

    /** The line that tells the players. The text is ours plus a number, but it is made safe all the same. */
    public static function warning(array $profile, string $text): ?string
    {
        if ($profile['warn'] === null) {
            return null;
        }
        $text = trim((string) preg_replace('/[\x00-\x1f\x7f"\\\\;]+/u', ' ', $text));
        if ($profile['spaces'] !== null) {
            $text = str_replace(' ', $profile['spaces'], $text);
        }

        return str_replace('{text}', $text, $profile['warn']);
    }
}
