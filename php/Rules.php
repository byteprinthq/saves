<?php

declare(strict_types=1);

namespace Saves;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Field;

/** What the owner of the panel decided. */
final class Rules
{
    private const array DEFAULTS = ['archive' => 2048, 'unpacked' => 10240, 'days' => 14];

    /** @return list<Field> */
    public static function form(): array
    {
        $make = fn (string $key, array $rules): Field => Field::make($key, $key, self::DEFAULTS[$key], $rules)->label((string) trans("ext-saves::settings.$key"))->help((string) trans("ext-saves::settings.{$key}_help"));

        return [
            $make('archive', ['integer', 'between:1,100000'])->field('number'),
            $make('unpacked', ['integer', 'between:1,1000000'])->field('number'),
            $make('days', ['integer', 'between:0,3650'])->field('number'),
        ];
    }

    public static function number(string $key): int
    {
        return (int) (Extensions::settings('saves')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key]);
    }
}
