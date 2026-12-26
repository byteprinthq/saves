<?php

// A node that accepts and never answers beside a healthy one, both pretended on this machine. The planner is not held up, every job ends in
// time, the healthy node is served, the silent one is asked once and then left alone, and nothing piles up in the queue. A third node answers
// every request with an error: that says something about what was asked, never that the node is silent.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use.
declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

const PREFIX = 'saves';
const KEY = 'saves:silent:';
const TABLES = ['savex_jobs', 'savex_plans', 'savex_kept'];
const EGG = 'Valheim';
const STARTUP = './valheim_server.x86_64';

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->make(Kernel::class)->all();
Queue::fake();

$asked = 0;
$wrong = 0;
$is = function (string $what, bool $good, string $got = '') use (&$asked, &$wrong): void {
    $asked++;
    if (! $good) {
        $wrong++;
        echo "WRONG $what $got\n";
    }
};

// The two pretended nodes: each writes a line for every request it gets.
$ports = [random_int(20000, 20999), random_int(21000, 21999), random_int(22000, 22999)];
$logs = [tempnam('/tmp', 'silent'), tempnam('/tmp', 'healthy'), tempnam('/tmp', 'failing')];
$code = [
    '$s = stream_socket_server("tcp://127.0.0.1:' . $ports[0] . '"); $held = []; while (true) { if ($c = @stream_socket_accept($s, 600)) { $held[] = $c; file_put_contents("' . $logs[0] . '", "asked\n", FILE_APPEND); } }',
    '$s = stream_socket_server("tcp://127.0.0.1:' . $ports[1] . '"); while (true) { if (! ($c = @stream_socket_accept($s, 600))) { continue; } $line = (string) fgets($c); $length = 0; while (($h = fgets($c)) !== false && trim($h) !== "") { if (stripos($h, "content-length:") === 0) { $length = (int) substr($h, 15); } } if ($length > 0) { stream_get_contents($c, $length); } file_put_contents("' . $logs[1] . '", $line, FILE_APPEND); $body = str_contains($line, "/api/servers/") && ! str_contains($line, "/files") && ! str_contains($line, "/logs") ? json_encode(["state" => "running", "is_suspended" => false, "utilization" => ["memory_bytes" => 1, "cpu_absolute" => 1, "disk_bytes" => 1, "uptime" => 600000, "network" => ["rx_bytes" => 0, "tx_bytes" => 0]]]) : (str_contains($line, "/logs") ? json_encode(["data" => []]) : "[]"); fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body); fclose($c); }',
    '$s = stream_socket_server("tcp://127.0.0.1:' . $ports[2] . '"); while (true) { if (! ($c = @stream_socket_accept($s, 600))) { continue; } $line = (string) fgets($c); while (($h = fgets($c)) !== false && trim($h) !== "") {} file_put_contents("' . $logs[2] . '", $line, FILE_APPEND); $body = "{\\"error\\":\\"no\\"}"; fwrite($c, "HTTP/1.1 500 Internal Server Error\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body); fclose($c); }',
];
$nodes = array_map(fn (string $one) => proc_open(['php', '-r', $one], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes), $code);
usleep(500000);
$count = fn (int $which): int => count(file($logs[$which]));

DB::statement("SET SESSION sql_mode = ''");
DB::statement('SET SESSION foreign_key_checks = 0');
DB::beginTransaction();
$made = [];
try {
    foreach (TABLES as $table) {
        DB::table($table)->delete();
    }
    $from = (array) DB::table('servers')->orderByDesc('id')->first();
    $node = (array) DB::table('nodes')->where('id', $from['node_id'])->first();
    $owner = (int) DB::table('users')->where('root_admin', 1)->orderBy('id')->value('id');
    DB::table('eggs')->where('id', $from['egg_id'])->update(['name' => EGG]);
    foreach ([0, 1, 2] as $which) {
        $name = ['silent', 'healthy', 'failing'][$which];
        $row = array_diff_key($node, ['id' => 1]);
        $nodeId = DB::table('nodes')->insertGetId(['uuid' => (string) Str::uuid(), 'name' => "$name-$ports[$which]", 'fqdn' => '127.0.0.1', 'scheme' => 'http', 'behind_proxy' => 0, 'daemonListen' => $ports[$which], 'daemon_token_id' => Str::random(16)] + $row);
        $uuid = (string) Str::uuid();
        $allocation = DB::table('allocations')->insertGetId(['node_id' => $nodeId, 'ip' => '127.0.0.1', 'port' => 25565 + $which]);
        $id = DB::table('servers')->insertGetId(['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'external_id' => null, 'name' => $name, 'node_id' => $nodeId, 'allocation_id' => $allocation, 'owner_id' => $owner, 'status' => null, 'startup' => STARTUP] + array_diff_key($from, ['id' => 1]));
        DB::table('allocations')->where('id', $allocation)->update(['server_id' => $id]);
        $made[$which] = ['server' => $id, 'node' => $nodeId];
    }
    foreach ($made as $which => $one) {
        $server = Server::query()->findOrFail($one['server']);
        $due = time() + 240 + $which;
        DB::table('savex_jobs')->insert(['server_id' => $server->id, 'user_id' => $owner, 'user_name' => 'x', 'kind' => 'copy', 'save' => 'a', 'status' => 'done', 'step' => 'done', 'steps' => '[]', 'data' => '{}', 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    $mine = collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX . ':'));
    $tick = function () use ($mine, $app): float {
        $from = microtime(true);
        foreach ($mine as $one) {
            $one->filtersPass($app) && $one->run($app);
        }

        return microtime(true) - $from;
    };
    $pushed = fn (): array => collect(Queue::pushedJobs())->flatMap(fn (array $of): array => array_column($of, 'job'))->all();
    $done = 0;
    foreach ([1, 2] as $round) {
        $before = [$count(0), $count(1), $count(2)];
        $first = $tick();
        $queued = array_slice($pushed(), $done);
        $second = $tick();
        $again = count($pushed()) - $done - count($queued);
        $is("round $round: the planner is not held up", $first < 3 && $second < 3, sprintf('%.1f s and %.1f s', $first, $second));
        $is("round $round: something is put into the queue", $queued !== []);
        $is("round $round: what already waits is not put in twice", $again === 0, "$again more");
        $longest = 0.0;
        foreach ($queued as $job) {
            $from = microtime(true);
            $app->call([$job, 'handle']);
            $took = microtime(true) - $from;
            $longest = max($longest, $took);
            $is("round $round: " . class_basename($job) . ' ends within its time', $took < min($job->timeout, 45), sprintf('%.1f s of %d', $took, $job->timeout));
            (new UniqueLock(Cache::store()))->release($job);
        }
        $done = count($pushed());
        $silent = $count(0) - $before[0];
        $healthy = $count(1) - $before[1];
        printf("round %d: planner %.2f s, %d jobs, longest %.1f s, silent node asked %d times, healthy node %d times\n", $round, $first, count($queued), $longest, $silent, $healthy);
        $round === 1
            ? $is('the silent node is asked once, then left alone', $silent === 1, "asked $silent times")
            : $is('a silent node is not asked again soon', $silent === 0, "asked $silent times");
        $round === 1 && $is('the healthy node is served', $healthy > 0);
        $round === 1 && $is('the failing node is asked', $count(2) > $before[2]);
        $is("round $round: an error of a node does not leave it out", ! Cache::has(KEY . $made[2]['node']));

    }
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($made as $one) {
        Cache::forget(KEY . $one['node']);
    }
    foreach ($nodes as $process) {
        proc_terminate($process);
    }
    array_map(unlink(...), $logs);
}
echo "$asked looked at, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
