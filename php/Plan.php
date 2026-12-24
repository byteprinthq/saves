<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * A wipe that comes back by plan. It takes the save that is in use when it is due.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $degree
 * @property array<string, mixed> $rule
 * @property list<int> $minutes when the players are told
 * @property bool $start whether the server is started again
 * @property bool $on
 * @property \Illuminate\Support\Carbon|null $next_at
 * @property string|null $last how the last turn went
 */
final class Plan extends Model
{
    protected $table = 'savex_plans';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rule' => 'array', 'minutes' => 'array', 'start' => 'boolean', 'on' => 'boolean', 'next_at' => 'datetime'];
    }

    /** Dates come in UTC. The panel reads what is stored in its own time zone, so they are written down in that one. */
    public static function stored(\DateTimeInterface $at): string
    {
        return now()->setTimestamp($at->getTimestamp())->format('Y-m-d H:i:s');
    }

    public function setNextAtAttribute(?\DateTimeInterface $at): void
    {
        $this->attributes['next_at'] = $at === null ? null : self::stored($at);
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        $next = $this->on && $this->next_at !== null ? Dates::several($this->rule, $this->next_at->toDateTimeImmutable()->modify('-1 minute'), 3) : [];

        return ['id' => $this->id, 'degree' => $this->degree, 'rule' => $this->rule, 'minutes' => $this->minutes, 'start' => $this->start, 'on' => $this->on, 'by' => $this->user_name,
            'last' => $this->last, 'next' => array_map(fn (\DateTimeImmutable $date): string => $date->format(DATE_ATOM), $next)];
    }
}
