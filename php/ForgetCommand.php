<?php

declare(strict_types=1);

namespace Saves;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** For the owner who removes the extension for good: takes away what it kept. The saves in their places and the shelf stay. */
#[AsCommand('saves:forget')]
final class ForgetCommand extends Command
{
    protected $signature = 'saves:forget {--force : Do not ask}';

    protected $description = 'Delete what was kept to bring it back, the plans and the history. Do this right before you remove Saves.';

    public function handle(): int
    {
        if (Job::query()->where('status', 'running')->exists()) {
            $this->error('Something is being done to a save. Wait until it is over.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Deleted and wiped saves cannot be brought back after this. Go on?')) {
            return self::FAILURE;
        }
        $left = 0;
        $ids = Job::query()->pluck('server_id')->merge(Kept::query()->pluck('server_id'))->unique();
        foreach (Server::query()->whereIn('id', $ids)->get() as $server) {
            try {
                $files = new Files($server);
                if ($files->facts(Names::FOLDER) !== null) {
                    $files->remove(Names::FOLDER);
                }
            } catch (Throwable) {
                $left++;
                $this->warn("$server->name: the node did not answer. The folder ".Names::FOLDER.' is still there.');
            }
        }
        // The tables stay: the extension is still installed, and its schedule reads them every minute.
        foreach (['savex_plans', 'savex_kept', 'savex_jobs', 'savex_own'] as $table) {
            DB::table($table)->delete();
        }
        $this->info($left === 0 ? 'Done. Now remove the extension.' : 'Done, except for the servers above.');

        return self::SUCCESS;
    }
}
