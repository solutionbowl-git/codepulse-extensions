<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

/**
 * Decides what source leaves the application, and enforces the scan limits before anything
 * is sent. Deliberately framework-free, so it can be unit tested without booting Laravel.
 *
 * Mirrors extensions/npm/src/ignore.js and collect.js.
 */
final class Collector
{
    public const MAX_FILES = 2000;
    public const MAX_TOTAL_BYTES = 20971520; // 20 MB, the server's limit
    public const MAX_FILE_BYTES = 204800;    // ~200 KB per file

    /** Directory names we never descend into, at any depth. */
    public const DENY_DIRS = [
        'node_modules', 'bower_components', 'jspm_packages',
        'vendor', 'Pods',
        '.git', '.hg', '.svn',
        'dist', 'build', 'out', '.next', '.nuxt', '.svelte-kit', '.output',
        '.parcel-cache', '.turbo', '.cache', '.yarn', 'coverage', '.nyc_output',
        'target', '__pycache__', '.venv', 'venv',
        '.idea', '.vscode', 'tmp', 'temp', 'logs',
        // Laravel: storage/framework holds compiled views and caches, never source.
        'framework',
    ];

    /** Exact filenames we never upload. */
    public const DENY_FILES = [
        'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'npm-shrinkwrap.json', 'bun.lockb',
        'composer.lock', 'Gemfile.lock', 'poetry.lock', 'Cargo.lock', 'go.sum',
        '.npmrc', '.yarnrc', '.netrc', '_netrc', '.htpasswd', '.pgpass',
        'credentials', 'credentials.json', 'secrets.json', 'secrets.yml', 'secrets.yaml',
        'id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519',
        'oauth-private.key', 'oauth-public.key', // Laravel Passport
    ];

    /** Filename patterns that are, or might hold, a credential. */
    public const DENY_PATTERNS = [
        '/^\.env(\..*)?$/i',
        '/^id_rsa.*/i', '/^id_dsa.*/i', '/^id_ecdsa.*/i', '/^id_ed25519.*/i',
        '/\.(pem|key|p12|pfx|jks|keystore|ppk|asc|gpg|kdbx)$/i',
        '/\.(crt|cer|der)$/i',
        '/(^|[._-])credentials?([._-]|$)/i',
        '/service[-_]?account.*\.json$/i',
        '/^\.?secrets?\b/i',
    ];

    /** Text source extensions we are willing to upload. An allowlist, not a blocklist. */
    public const TEXT_EXTENSIONS = [
        'php', 'phtml', 'inc', 'blade',
        'js', 'jsx', 'mjs', 'cjs', 'ts', 'tsx', 'vue', 'svelte',
        'css', 'scss', 'sass', 'less',
        'html', 'htm', 'twig',
        'json', 'jsonc', 'yml', 'yaml', 'toml', 'ini', 'cfg', 'conf', 'neon',
        'xml', 'sql', 'graphql', 'gql', 'proto', 'csv',
        'md', 'markdown', 'txt', 'rst',
        'sh', 'bash', 'stub', 'dist', 'editorconfig',
    ];

    /** Extension-less files that are still source. */
    public const TEXT_FILENAMES = [
        'artisan', 'Dockerfile', 'Makefile', 'Procfile', 'Gemfile',
        '.gitignore', '.gitattributes', '.editorconfig', '.styleci.yml', 'LICENSE', 'README',
    ];

    // ------------------------------------------------------------------ gitignore

    /**
     * Compile the lines of a .gitignore into matchable rules.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function compileIgnore(string $text, string $base = ''): array
    {
        $rules = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $raw) {
            $line = rtrim($raw);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $negated = false;
            $dirOnly = false;
            $pattern = $line;

            if (str_starts_with($pattern, '!')) {
                $negated = true;
                $pattern = substr($pattern, 1);
            }
            if (str_ends_with($pattern, '/')) {
                $dirOnly = true;
                $pattern = substr($pattern, 0, -1);
            }
            $anchored = str_contains($pattern, '/');
            if (str_starts_with($pattern, '/')) {
                $pattern = substr($pattern, 1);
            }

            $re = '';
            $len = strlen($pattern);
            for ($i = 0; $i < $len; $i++) {
                $ch = $pattern[$i];
                if ($ch === '*') {
                    if ($i + 1 < $len && $pattern[$i + 1] === '*') {
                        if ($i + 2 < $len && $pattern[$i + 2] === '/') {
                            $re .= '(?:.*\/)?';
                            $i += 2;
                        } else {
                            $re .= '.*';
                            $i += 1;
                        }
                    } else {
                        $re .= '[^\/]*';
                    }
                } elseif ($ch === '?') {
                    $re .= '[^\/]';
                } else {
                    $re .= preg_quote($ch, '/');
                }
            }

            $rules[] = [
                're' => '/'.($anchored ? '^' : '^(?:.*\/)?').$re.'(?:\/.*)?$/',
                'negated' => $negated,
                'dir_only' => $dirOnly,
                'base' => $base === '' ? '' : rtrim($base, '/').'/',
            ];
        }

        return $rules;
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     */
    public static function isIgnored(array $rules, string $relPath, bool $isDir = false): bool
    {
        $ignored = false;
        foreach ($rules as $rule) {
            $ruleBase = (string) $rule['base'];
            if ($ruleBase !== '' && ! str_starts_with($relPath, $ruleBase)) {
                continue;
            }
            if ($rule['dir_only'] && ! $isDir) {
                continue;
            }
            $subject = $ruleBase === '' ? $relPath : substr($relPath, strlen($ruleBase));
            if (preg_match((string) $rule['re'], $subject)) {
                $ignored = ! $rule['negated'];
            }
        }

        return $ignored;
    }

    // ------------------------------------------------------------------ policy

    /** Is this path denied outright? Not overridable by a `!` line in a .gitignore. */
    public static function deniedReason(string $relPath): ?string
    {
        $parts = explode('/', $relPath);
        $name = array_pop($parts);

        foreach ($parts as $dir) {
            if (in_array($dir, self::DENY_DIRS, true)) {
                return 'excluded-by-policy';
            }
        }
        if (in_array($name, self::DENY_DIRS, true)) {
            return 'excluded-by-policy';
        }
        if (in_array($name, self::DENY_FILES, true)) {
            return 'excluded-by-policy';
        }
        foreach (self::DENY_PATTERNS as $re) {
            if (preg_match($re, $name)) {
                return 'possible-credential-file';
            }
        }

        return null;
    }

    public static function looksLikeTextSource(string $name): bool
    {
        if (in_array($name, self::TEXT_FILENAMES, true)) {
            return true;
        }
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === strlen($name) - 1) {
            return false;
        }

        return in_array(strtolower(substr($name, $dot + 1)), self::TEXT_EXTENSIONS, true);
    }

    /** A NUL byte means binary whatever the extension claims. */
    public static function looksBinary(string $bytes): bool
    {
        return str_contains(substr($bytes, 0, 8000), "\0");
    }

    // ------------------------------------------------------------------ collection

    /**
     * Collect uploadable source.
     *
     * @param  string                $root  Application base path.
     * @param  array<string, mixed>  $opts  paths, exclude, use_gitignore, on_limit
     * @return array{files: array<int, array{path: string, content: string}>, skipped: array<int, array{path: string, reason: string}>, redactions: array<string, int>, stats: array<string, mixed>}
     *
     * @throws LimitExceeded
     */
    public static function collect(string $root, array $opts = []): array
    {
        $root = rtrim($root, '/');
        /** @var array<int, string> $paths */
        $paths = $opts['paths'] ?? ['.'];
        /** @var array<int, string> $exclude */
        $exclude = $opts['exclude'] ?? [];
        $useGitignore = (bool) ($opts['use_gitignore'] ?? true);
        $onLimit = (string) ($opts['on_limit'] ?? 'fail');
        $maxFiles = (int) ($opts['max_files'] ?? self::MAX_FILES);
        $maxTotalBytes = (int) ($opts['max_total_bytes'] ?? self::MAX_TOTAL_BYTES);
        $maxFileBytes = (int) ($opts['max_file_bytes'] ?? self::MAX_FILE_BYTES);

        $extra = self::compileIgnore(implode("\n", $exclude));
        $rootIgnores = [];
        if ($useGitignore && is_file($root.'/.gitignore')) {
            $rootIgnores = self::compileIgnore((string) file_get_contents($root.'/.gitignore'));
        }
        if (is_file($root.'/.codepulseignore')) {
            $rootIgnores = array_merge($rootIgnores, self::compileIgnore((string) file_get_contents($root.'/.codepulseignore')));
        }

        $files = [];
        $skipped = [];
        $redactions = [];

        foreach ($paths as $relRoot) {
            $relRoot = trim($relRoot, '/');
            $abs = $relRoot === '' || $relRoot === '.' ? $root : $root.'/'.$relRoot;

            if (is_file($abs)) {
                self::takeFile($abs, $relRoot, $maxFileBytes, $files, $skipped, $redactions);
                continue;
            }
            if (! is_dir($abs)) {
                $skipped[] = ['path' => $relRoot, 'reason' => 'missing'];
                continue;
            }
            self::walk($abs, $relRoot === '.' ? '' : $relRoot, $root, $useGitignore, $extra, $rootIgnores, $maxFileBytes, $files, $skipped, $redactions);
        }

        // Stable order, so two runs of an unchanged project upload the same thing.
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $total = array_sum(array_column($files, 'bytes'));
        $truncated = false;

        if (count($files) > $maxFiles || $total > $maxTotalBytes) {
            if ($onLimit !== 'truncate') {
                throw new LimitExceeded(sprintf(
                    'This project is larger than one scan can carry: %d files, %.1f MB (limit %d files, %d MB).',
                    count($files),
                    $total / 1048576,
                    $maxFiles,
                    (int) round($maxTotalBytes / 1048576)
                ), self::limitHint($files));
            }

            $kept = [];
            $bytes = 0;
            foreach ($files as $file) {
                if (count($kept) >= $maxFiles || $bytes + $file['bytes'] > $maxTotalBytes) {
                    $skipped[] = ['path' => $file['path'], 'reason' => 'over-scan-limit'];

                    continue;
                }
                $kept[] = $file;
                $bytes += $file['bytes'];
            }
            $truncated = count($kept) < count($files);
            $files = $kept;
            $total = $bytes;
        }

        return [
            'files' => array_map(
                static fn (array $f): array => ['path' => $f['path'], 'content' => $f['content']],
                $files
            ),
            'skipped' => $skipped,
            'redactions' => $redactions,
            'stats' => [
                'file_count' => count($files),
                'total_bytes' => $total,
                'skipped' => count($skipped),
                'truncated' => $truncated,
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>>                      $extra
     * @param array<int, array<string, mixed>>                      $ignores
     * @param array<int, array{path: string, content: string, bytes: int}> $files
     * @param array<int, array{path: string, reason: string}>       $skipped
     * @param array<string, int>                                    $redactions
     */
    private static function walk(
        string $dirAbs,
        string $dirRel,
        string $root,
        bool $useGitignore,
        array $extra,
        array $ignores,
        int $maxFileBytes,
        array &$files,
        array &$skipped,
        array &$redactions
    ): void {
        if ($dirRel !== '') {
            foreach (['.gitignore', '.codepulseignore'] as $ignoreFile) {
                if ($ignoreFile === '.gitignore' && ! $useGitignore) {
                    continue;
                }
                $path = $dirAbs.'/'.$ignoreFile;
                if (is_file($path) && is_readable($path)) {
                    $ignores = array_merge($ignores, self::compileIgnore((string) file_get_contents($path), $dirRel));
                }
            }
        }

        $entries = @scandir($dirAbs);
        if ($entries === false) {
            $skipped[] = ['path' => $dirRel, 'reason' => 'unreadable'];

            return;
        }
        sort($entries);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $abs = $dirAbs.'/'.$entry;
            $rel = $dirRel === '' ? $entry : $dirRel.'/'.$entry;

            // A symlink can point anywhere on the filesystem. We never follow one.
            if (is_link($abs)) {
                $skipped[] = ['path' => $rel, 'reason' => 'symlink'];

                continue;
            }

            if (is_dir($abs)) {
                if (self::deniedReason($rel) !== null) {
                    $skipped[] = ['path' => $rel.'/', 'reason' => 'excluded-by-policy'];

                    continue;
                }
                if (self::isIgnored($ignores, $rel, true)) {
                    $skipped[] = ['path' => $rel.'/', 'reason' => 'gitignored'];

                    continue;
                }
                if (self::isIgnored($extra, $rel, true)) {
                    $skipped[] = ['path' => $rel.'/', 'reason' => 'excluded-by-config'];

                    continue;
                }
                self::walk($abs, $rel, $root, $useGitignore, $extra, $ignores, $maxFileBytes, $files, $skipped, $redactions);

                continue;
            }

            if (! is_file($abs)) {
                continue;
            }

            $reason = self::deniedReason($rel);
            if ($reason !== null) {
                $skipped[] = ['path' => $rel, 'reason' => $reason];

                continue;
            }
            if (! self::looksLikeTextSource($entry)) {
                $skipped[] = ['path' => $rel, 'reason' => 'not-text'];

                continue;
            }
            if (self::isIgnored($ignores, $rel, false)) {
                $skipped[] = ['path' => $rel, 'reason' => 'gitignored'];

                continue;
            }
            if (self::isIgnored($extra, $rel, false)) {
                $skipped[] = ['path' => $rel, 'reason' => 'excluded-by-config'];

                continue;
            }

            self::takeFile($abs, $rel, $maxFileBytes, $files, $skipped, $redactions);
        }
    }

    /**
     * Read, size-check, binary-check and redact one file.
     *
     * @param array<int, array{path: string, content: string, bytes: int}> $files
     * @param array<int, array{path: string, reason: string}>              $skipped
     * @param array<string, int>                                           $redactions
     */
    private static function takeFile(
        string $abs,
        string $rel,
        int $maxFileBytes,
        array &$files,
        array &$skipped,
        array &$redactions
    ): void {
        $size = @filesize($abs);
        if ($size === false || $size > $maxFileBytes) {
            $skipped[] = ['path' => $rel, 'reason' => 'over-file-size-limit'];

            return;
        }
        if (! is_readable($abs)) {
            $skipped[] = ['path' => $rel, 'reason' => 'unreadable'];

            return;
        }
        $bytes = @file_get_contents($abs);
        if ($bytes === false) {
            $skipped[] = ['path' => $rel, 'reason' => 'unreadable'];

            return;
        }
        if (self::looksBinary($bytes)) {
            $skipped[] = ['path' => $rel, 'reason' => 'not-text'];

            return;
        }

        $result = Redactor::redact($bytes);
        foreach ($result['redactions'] as $rule => $n) {
            $redactions[$rule] = ($redactions[$rule] ?? 0) + $n;
        }

        $files[] = [
            'path' => $rel,
            'content' => $result['content'],
            'bytes' => strlen($result['content']),
        ];
    }

    /**
     * "Your project is too big" is useless on its own; say which directories to exclude.
     *
     * @param array<int, array{path: string, content: string, bytes: int}> $files
     */
    private static function limitHint(array $files): string
    {
        $byDir = [];
        foreach ($files as $file) {
            $slash = strpos($file['path'], '/');
            $top = $slash === false ? '.' : substr($file['path'], 0, $slash);
            $byDir[$top]['files'] = ($byDir[$top]['files'] ?? 0) + 1;
            $byDir[$top]['bytes'] = ($byDir[$top]['bytes'] ?? 0) + $file['bytes'];
        }
        uasort($byDir, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        $lines = ['Largest directories in the collected set:'];
        foreach (array_slice($byDir, 0, 5, true) as $dir => $stats) {
            $lines[] = sprintf('  %-24s %5d files  %6.1f MB', $dir, $stats['files'], $stats['bytes'] / 1048576);
        }
        $lines[] = '';
        $lines[] = 'Narrow "paths" or add to "exclude" in config/codepulse.php, or run with --truncate.';

        return implode("\n", $lines);
    }
}
