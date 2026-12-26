<?php

// What runs on the schedule of the panel, and when: nothing while nothing is set up, the right job at the right minute once something is.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use.
declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

const PREFIX = 'saves:';
const TABLES = ['savex_plans', 'savex_jobs', 'savex_kept'];

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Starts the console of the panel, which is where extensions hand in their jobs.
$app->make(Kernel::class)->all();
Queue::fake();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$mine = fn () => collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX));
// What the schedule would do at this time: the jobs whose minute it is and whose question is answered with yes.
$runs = function (string $time) use ($app, $mine): array {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
    $names = $mine()->filter(fn (Job $one): bool => $one->isDue($app) && $one->filtersPass($app))->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    return $names;
};
// A row with only what the question looks at; the rest may stay empty.
$row = fn (string $table, array $with) => DB::table($table)->insert($with);
$times = ['00:00', '00:23', '00:37', '00:53', '04:50', '12:00', '12:01', '12:05', '12:37', '12:47', '12:53'];
$server = (int) DB::table('servers')->min('id');
$clear = function (): void {
    foreach (TABLES as $table) {
        DB::table($table)->delete();
    }
};

DB::statement("SET SESSION sql_mode = ''");
DB::statement('SET SESSION foreign_key_checks = 0');
// What an upload of an earlier test left in the cache is not undone by the transaction.
Illuminate\Support\Facades\Cache::forget('savex:uploads');
DB::beginTransaction();
try {
    $clear();
    foreach ($times as $time) {
        $is("nothing set up, $time", [], $runs("2026-12-27 $time"));
    }

    Cache::forget('savex:uploads');
    $row('savex_plans', ['user_name' => 'x', 'on' => 1, 'next_at' => '2037-01-01 00:00:00', 'rule' => '{}', 'minutes' => '[]', 'server_id' => $server]);
    $is('a wipe far ahead', [], $runs('2026-12-27 12:01'));
    DB::table('savex_plans')->update(['next_at' => '2020-01-01 00:00:00']);
    $is('a wipe that is near', ['clock'], $runs('2026-12-27 12:01'));
    $clear();
    $row('savex_jobs', ['server_id' => $server, 'status' => 'running', 'kind' => 'x', 'save' => 'x', 'user_name' => 'x', 'step' => 'x', 'steps' => '[]', 'data' => '{}', 'updated_at' => '2020-01-01 00:00:00']);
    $is('work going on: the clock', ['clock'], $runs('2026-12-27 12:01'));
    $is('and the hourly cleaning at its own minute', ['clean', 'clock'], $runs('2026-12-27 12:37'));
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
echo "$asked checked, ", $wrong === 0 ? 'all right' : "$wrong wrong", "\n";
exit($wrong === 0 ? 0 : 1);
