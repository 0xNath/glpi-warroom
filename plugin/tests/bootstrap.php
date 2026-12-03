<?php

/**
 * Lightweight test harness and autoloader for glpi-warroom unit tests.
 *
 * Usage: php plugin/tests/<suite>_test.php
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Warroom\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$GLOBALS['assertions'] = 0;
$GLOBALS['failures'] = 0;

function check(bool $condition, string $label): void
{
    $GLOBALS['assertions']++;
    if (!$condition) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function checkThrows(string $exceptionClass, callable $fn, string $label): void
{
    $GLOBALS['assertions']++;
    try {
        $fn();
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAIL (expected {$exceptionClass}): {$label}\n");
    } catch (\Throwable $e) {
        if (!($e instanceof $exceptionClass)) {
            $GLOBALS['failures']++;
            fwrite(STDERR, "FAIL (got " . get_class($e) . ", expected {$exceptionClass}): {$label}\n");
        }
    }
}

function finishSuite(string $suiteName): never
{
    $passed = $GLOBALS['assertions'] - $GLOBALS['failures'];
    echo sprintf("%s: %d/%d assertions passed\n", $suiteName, $passed, $GLOBALS['assertions']);
    exit($GLOBALS['failures'] === 0 ? 0 : 1);
}
