<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One thing that is done to the saves of a server, running or over.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $kind copy, rename, switch, new, delete, wipe, pack, import or back
 * @property string $save
 * @property string $status running, done, failed or cancelled
 * @property string $step warn, stop, prepare, read, unpack, place, copy, move, set, pack, start or watch
 * @property list<string> $steps
 * @property array<string, mixed> $data
 * @property int $percent
 * @property int $tick
 * @property string|null $note
 * @property string|null $detail
 * @property bool $cancel a column of its own, so that a running step does not write over it
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
final class Job extends Model
{
    /** An archive to download waits this long. */
    public const int PACK_HOURS = 24;

    protected $table = 'savex_jobs';

    protected $guarded = [];

    protected $attributes = ['percent' => 0, 'tick' => 0, 'cancel' => false, 'data' => '{}'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'data' => 'array', 'cancel' => 'boolean', 'finished_at' => 'datetime'];
    }

    public static function runningOn(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->where('status', 'running')->first();
    }

    /** While this lasts nothing on the server is renamed or removed. */
    public static function moving(Server $server): bool
    {
        return $server->transfer !== null || in_array($server->status, [Server::STATUS_INSTALLING, Server::STATUS_RESTORING_BACKUP], true);
    }

    /** The names of copies and imports that are not whole. @return array<string, int> name => the job */
    public static function halves(Server $server, Files $files): array
    {
        $all = [];
        $jobs = self::query()->where('server_id', $server->id)->whereIn('kind', ['copy', 'import'])
            ->where(fn ($query) => $query->where('status', 'running')->orWhere('note', 'left'))->get();
        foreach ($jobs as $job) {
            if (isset($job->data['to']) && ($job->status === 'running' || Half::claim($job, $files) !== null)) {
                $all[(string) $job->data['to']] = $job->id;
            }
        }

        return $all;
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return $this->user_id === null ? null : User::query()->find($this->user_id);
    }

    public function folder(): string
    {
        return Names::FOLDER.'/'.$this->id;
    }

    public function cancellable(): bool
    {
        return in_array($this->step, ['warn', 'stop', 'read', 'unpack', 'copy', 'pack'], true);
    }

    public function ready(): bool
    {
        return $this->kind === 'pack' && $this->status === 'done' && isset($this->data['archive']) && $this->finished_at?->addHours(self::PACK_HOURS)->isFuture();
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'save' => $this->save, 'status' => $this->status, 'step' => $this->step, 'steps' => $this->steps, 'percent' => $this->percent,
            'note' => $this->note, 'detail' => $this->detail, 'by' => $this->user_name, 'at' => $this->created_at?->toAtomString(), 'finished' => $this->finished_at?->toAtomString(),
            'cancel' => $this->status === 'running' && $this->cancellable(), 'cancelling' => $this->cancel, 'to' => $this->data['to'] ?? null,
            'due' => $this->data['due'] ?? null,
            'archive' => $this->ready() ? ['size' => $this->data['size'] ?? null] : null];
    }
}
