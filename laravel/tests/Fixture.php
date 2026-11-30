<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Tests;

/**
 * A throwaway project on disk, cleaned up when the process ends.
 */
final class Fixture
{
    /**
     * @param  array<string, string>  $tree  relative path => contents
     */
    public static function make(array $tree): string
    {
        $root = sys_get_temp_dir().'/codepulse-laravel-'.bin2hex(random_bytes(6));
        mkdir($root, 0700, true);

        foreach ($tree as $rel => $content) {
            $abs = $root.'/'.$rel;
            $dir = dirname($abs);
            if (! is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($abs, $content);
        }

        register_shutdown_function(static fn () => self::remove($root));

        return $root;
    }

    public static function remove(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::remove($path.'/'.$entry);
        }
        @rmdir($path);
    }

    /**
     * @param  array{files: array<int, array{path: string, content: string}>}  $result
     * @return array<int, string>
     */
    public static function paths(array $result): array
    {
        $paths = array_column($result['files'], 'path');
        sort($paths);

        return $paths;
    }

    /**
     * @param  array{skipped: array<int, array{path: string, reason: string}>}  $result
     */
    public static function reason(array $result, string $path): ?string
    {
        foreach ($result['skipped'] as $skip) {
            if ($skip['path'] === $path || $skip['path'] === $path.'/') {
                return $skip['reason'];
            }
        }

        return null;
    }
}
