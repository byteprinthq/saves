<?php

declare(strict_types=1);

// memory.php <folder of the classes>: a zip of 57 MB is read in a process that may have 128 MB and holds 80 MB already, as the queue of a panel with many
// extensions does. Started by units.php as a process of its own; without PHP's limit it would say nothing.
[, $php] = $argv;
preg_match('/^namespace (\w+);/m', (string) file_get_contents("$php/Entries.php"), $space);
// Saves uses helpers of the framework, such as throw_if.
require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $class) => require $php.'/'.basename(strtr($class, '\\', '/')).'.php');
if (ini_get('memory_limit') !== '128M') {
    exit("memory_limit has to be 128M\n");
}
$dir = sys_get_temp_dir().'/entries-memory-'.bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(static function () use ($dir): void {
    array_map(unlink(...), glob("$dir/*") ?: []);
    rmdir($dir);
});
file_put_contents("$dir/piece", random_bytes(1_000_000));
$zip = new ZipArchive;
$zip->open("$dir/large.zip", ZipArchive::CREATE);
for ($n = 0; $n < 57; $n++) {
    $zip->addFile("$dir/piece", "World/region/r.$n.0.mca");
    $zip->setCompressionIndex($n, ZipArchive::CM_STORE);
}
$zip->close();

$class = new ReflectionClass("$space[1]\\Entries");
$entries = $class->newInstanceWithoutConstructor();
$class->getConstructor()->invoke($entries, 1_000_000_000);
$held = str_repeat('x', 80 * 1024 * 1024);
$before = memory_get_usage();
memory_reset_peak_usage();
$class->getMethod('zip')->invoke($entries, (int) filesize("$dir/large.zip"), static function (callable $take) use ($dir): void {
    $file = fopen("$dir/large.zip", 'rb');
    while (($piece = (string) fread($file, 60_000)) !== '') {
        $take($piece);
    }
    fclose($file);
});
$most = (memory_get_peak_usage() - $before) / 1048576;
$found = count($class->getProperty('files')->getValue($entries));
printf("%d files, at most %.1f MB more, %d MB were taken\n", $found, $most, strlen($held) / 1048576);
exit($found === 57 && $most < 16 ? 0 : 1);
