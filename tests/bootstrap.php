<?php

/*
 * @INFO: PHPUnit bootstrap.
 *
 * @HINT: Uses Composer's autoloader when present. GROQUEL_AUTOLOAD can point at
 *        any other autoloader (e.g. a vendored dependency set in CI sandboxes).
 */
$autoloader = getenv('GROQUEL_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';

require $autoloader;

/* @NOTE: Registers the package namespaces in case the autoloader above is not Composer's. */
spl_autoload_register(static function (string $class): void {
    $map = [
        'Groquel\\Laravel\\Tests\\' => __DIR__ . '/',
        'Groquel\\Laravel\\' => __DIR__ . '/../src/',
    ];

    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});
