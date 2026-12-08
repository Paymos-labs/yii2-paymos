<?php

declare(strict_types=1);

/**
 * Standalone zero-dependency test runner for `paymos/yii2-paymos`.
 * Discovers and executes all PHPUnit-compatible `tests/*Test.php` classes offline
 * without requiring Composer or external binaries.
 */

require_once __DIR__ . '/bootstrap.php';

$testFiles = glob(__DIR__ . '/*Test.php') ?: [];
sort($testFiles);

$passed = 0;
$failed = 0;

foreach ($testFiles as $file) {
    require_once $file;
    $className = 'Paymos\\Yii2\\Tests\\' . basename($file, '.php');
    if (!class_exists($className)) {
        fwrite(STDERR, "FAIL: Expected test class {$className} in {$file}\n");
        $failed++;
        continue;
    }

    $ref = new ReflectionClass($className);
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->getName(), 'test') || $method->getDeclaringClass()->getName() !== $className) {
            continue;
        }

        $label = $ref->getShortName() . '::' . $method->getName();
        try {
            $instance = $ref->newInstance();
            if (method_exists($instance, 'runTestMethod')) {
                $instance->runTestMethod($method->getName());
            } else {
                $instance->{$method->getName()}();
            }
            $passed++;
            echo "PASS {$label}\n";
        } catch (\Throwable $e) {
            $failed++;
            fwrite(STDERR, "FAIL {$label}: {$e->getMessage()}\n");
            fwrite(STDERR, "     at {$e->getFile()}:{$e->getLine()}\n");
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed (" . ($passed + $failed) . " total)\n";
exit($failed === 0 ? 0 : 1);
