<?php

declare(strict_types=1);

/**
 * The handful of PHPUnit assertions these tests use, for when PHPUnit is not installed.
 * Loaded only by tests/standalone.php, and only when the real PHPUnit is absent.
 */

namespace PHPUnit\Framework;

use Exception;

class AssertionFailedError extends Exception
{
}

abstract class TestCase
{
    protected function fail(string $message): void
    {
        throw new AssertionFailedError($message);
    }

    public static function assertTrue($condition, string $message = ''): void
    {
        if ($condition !== true) {
            throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that '.var_export($condition, true).' is true.');
        }
    }

    public static function assertFalse($condition, string $message = ''): void
    {
        if ($condition !== false) {
            throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that '.var_export($condition, true).' is false.');
        }
    }

    public static function assertSame($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailedError(
                ($message !== '' ? $message.': ' : '').
                'Failed asserting that '.var_export($actual, true).' is identical to '.var_export($expected, true).'.'
            );
        }
    }

    public static function assertEquals($expected, $actual, string $message = ''): void
    {
        if ($expected != $actual) { // phpcs:ignore
            throw new AssertionFailedError(
                ($message !== '' ? $message.': ' : '').
                'Failed asserting that '.var_export($actual, true).' equals '.var_export($expected, true).'.'
            );
        }
    }

    public static function assertNull($actual, string $message = ''): void
    {
        self::assertSame(null, $actual, $message);
    }

    public static function assertNotNull($actual, string $message = ''): void
    {
        if ($actual === null) {
            throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is not null.');
        }
    }

    public static function assertCount(int $expected, $haystack, string $message = ''): void
    {
        self::assertSame($expected, count($haystack), $message);
    }

    public static function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
    {
        if (! str_contains($haystack, $needle)) {
            throw new AssertionFailedError(
                ($message !== '' ? $message.': ' : '')."Failed asserting that '$haystack' contains '$needle'."
            );
        }
    }

    public static function assertStringNotContainsString(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailedError(
                ($message !== '' ? $message.': ' : '')."Failed asserting that '$haystack' does not contain '$needle'."
            );
        }
    }
}
