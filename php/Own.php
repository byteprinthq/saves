<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * What was chosen for one server.
 *
 * @property int $server_id
 * @property string|null $game
 * @property array<string, string>|null $custom
 * @property string|null $label the name of the save that lies in the fixed place
 */
final class Own extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'savex_own';

    protected $primaryKey = 'server_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['custom' => 'array'];
    }

    public static function for(Server $server): self
    {
        return self::query()->find($server->id) ?? new self(['server_id' => $server->id]);
    }
}
