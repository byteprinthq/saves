<?php

// The time of the next turn is the same moment after it was stored, whatever time zone the panel runs in. Nothing stays: all of it is rolled back.
declare(strict_types=1);

use Saves\Plan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$server = (int) DB::table('servers')->min('id');
$asked = $wrong = 0;
DB::beginTransaction();
foreach (['UTC', 'Europe/Berlin', 'America/New_York', 'Asia/Kolkata'] as $zone) {
    config(['app.timezone' => $zone]);
    date_default_timezone_set($zone);
    foreach (['2027-01-04 17:00', '2027-07-05 16:00'] as $moment) {
        $at = new DateTimeImmutable($moment, new DateTimeZone('UTC'));
        $one = Plan::query()->forceCreate(['server_id' => $server, 'next_at' => $at] + ['on' => true, 'degree' => 'map', 'rule' => [], 'minutes' => [], 'user_id' => null, 'user_name' => 'zone']);
        $read = Plan::query()->findOrFail($one->id);
        foreach (['stored and read' => $read->next_at->getTimestamp(), 'before it was stored' => $one->next_at->getTimestamp()] as $what => $got) {
            $asked++;
            if ($got !== $at->getTimestamp()) {
                $wrong++;
                echo "WRONG $zone $moment, $what: ".($got - $at->getTimestamp())." seconds off\n";
            }
        }
        // The clock asks the database whether the time has come.
        $asked++;
        $come = Plan::query()->whereKey($one->id)->where('next_at', '<=', now()->setTimestamp($at->getTimestamp()))->exists() && ! Plan::query()->whereKey($one->id)->where('next_at', '<=', now()->setTimestamp($at->getTimestamp() - 60))->exists();
        if (! $come) {
            $wrong++;
            echo "WRONG $zone $moment: the clock finds it at another time\n";
        }
    }
}
DB::rollBack();
echo "$asked asked, "."$wrong wrong"."\n";
exit($wrong === 0 ? 0 : 1);
