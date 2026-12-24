<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Database\Eloquent\Model;

/**
 * What was moved aside and can come back.
 *
 * @property int $id
 * @property int $server_id
 * @property string $kind delete, wipe, new, import, switch or back
 * @property string $save
 * @property string $user_name
 * @property string $folder
 * @property list<array{0: string, 1: string}> $pairs the place, where it lies now
 * @property array<string, mixed>|null $setting what picked the save before
 * @property int $size
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Kept extends Model
{
    protected $table = 'savex_kept';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['pairs' => 'array', 'setting' => 'array'];
    }

    /** @return array<string, mixed> */
    public function shown(int $days): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'save' => $this->save, 'by' => $this->user_name, 'size' => $this->size, 'at' => $this->created_at->toAtomString(),
            'until' => $days > 0 ? $this->created_at->addDays($days)->toAtomString() : null];
    }
}
