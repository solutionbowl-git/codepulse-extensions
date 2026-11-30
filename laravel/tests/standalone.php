<?php

declare(strict_types=1);

/**
 * Runs the package's unit tests without Composer, PHPUnit or Laravel.
 *
 *   php extensions/laravel/tests/standalone.php
 *
 * The tests themselves are ordinary PHPUnit test cases, so `composer test` runs exactly the
 * same assertions once dependencies are installed. This file only supplies a minimal
 * TestCase when PHPUnit is not there, so the logic that decides what leaves a customer's
 * machine can always be verified with nothing but PHP.
 */

if (! class_exists(\PHPUnit\Framework\TestCase::class)) {
    require __DIR__.'/phpunit-shim.php';
}

spl_autoload_register(static function (string $class): void {
    foreach ([
        'CodePulse\\Laravel\\Tests\\' => __DIR__.'/',
        'CodePulse\\Laravel\\' => __DIR__.'/../src/',
    ] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $path = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;

                return;
            }
        }
    }
});

$passed = 0;
$failed = 0;

foreach (glob(__DIR__.'/*Test.php') ?: [] as $file) {
    require_once $file;
}

foreach (get_declared_classes() as $class) {
    if (! str_starts_with($class, 'CodePulse\\Laravel\\Tests\\') || ! str_ends_with($class, 'Test')) {
        continue;
    }
    echo substr($class, strrpos($class, '\\') + 1)."\n";

    $reflection = new ReflectionClass($class);
    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (! str_starts_with($method->getName(), 'test')) {
            continue;
        }
        $name = preg_replace('/(?<!^)[A-Z]/', ' $0', substr($method->getName(), 4));
        $name = strtolower(trim((string) $name));

        $instance = $reflection->newInstance();
        try {
            $instance->{$method->getName()}();
            $passed++;
            echo "  ok   $name\n";
        } catch (Throwable $e) {
            $failed++;
            echo "  FAIL $name\n       ".$e->getMessage()."\n";
        }
    }
    echo "\n";
}

echo "$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
