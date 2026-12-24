<?php
// With SAVEX set, the classes and words of that folder are tested in this process instead of the installed ones. To be loaded after the
// autoloader and before the panel starts.
$code = getenv('SAVEX') ?: null;
if ($code !== null) {
    spl_autoload_register(static function (string $class) use ($code): void {
        if (str_starts_with($class, 'Saves\\') && is_file($file = "$code/php/".substr($class, 6).'.php')) { require $file; }
    }, true, true);
    foreach (glob("$code/php/*.php") as $file) { class_exists('Saves\\'.basename($file, '.php')); }
}
