<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Tests;

use CodePulse\Laravel\Collector;
use CodePulse\Laravel\LimitExceeded;
use PHPUnit\Framework\TestCase;

final class CollectorTest extends TestCase
{
    // ------------------------------------------------------------------ ignore rules

    public function testABareGitignoreNameMatchesAtAnyDepth(): void
    {
        $rules = Collector::compileIgnore('secrets.txt');
        self::assertTrue(Collector::isIgnored($rules, 'secrets.txt'));
        self::assertTrue(Collector::isIgnored($rules, 'app/deep/secrets.txt'));
        self::assertFalse(Collector::isIgnored($rules, 'other.txt'));
    }

    public function testALeadingSlashAnchorsToTheRoot(): void
    {
        $rules = Collector::compileIgnore('/public');
        self::assertTrue(Collector::isIgnored($rules, 'public', true));
        self::assertFalse(Collector::isIgnored($rules, 'resources/public', true));
    }

    public function testATrailingSlashMatchesDirectoriesOnly(): void
    {
        $rules = Collector::compileIgnore('cache/');
        self::assertTrue(Collector::isIgnored($rules, 'cache', true));
        self::assertFalse(Collector::isIgnored($rules, 'cache', false));
    }

    public function testWildcardsBehave(): void
    {
        self::assertTrue(Collector::isIgnored(Collector::compileIgnore('*.log'), 'storage/laravel.log'));
        self::assertFalse(Collector::isIgnored(Collector::compileIgnore('*.log'), 'app/Logger.php'));
        self::assertTrue(Collector::isIgnored(Collector::compileIgnore('app/**/*.generated.php'), 'app/a/b/x.generated.php'));
        self::assertFalse(Collector::isIgnored(Collector::compileIgnore('app/*.php'), 'app/Models/User.php'));
    }

    public function testALaterNegationReIncludesAFile(): void
    {
        $rules = Collector::compileIgnore("*.generated.php\n!keep.generated.php");
        self::assertTrue(Collector::isIgnored($rules, 'a.generated.php'));
        self::assertFalse(Collector::isIgnored($rules, 'keep.generated.php'));
    }

    public function testCommentsAndBlankLinesAreSkipped(): void
    {
        self::assertCount(1, Collector::compileIgnore("# a comment\n\nvendor"));
    }

    public function testANestedIgnoreFileOnlyAppliesBelowItsOwnDirectory(): void
    {
        $rules = Collector::compileIgnore('out', 'modules/web');
        self::assertTrue(Collector::isIgnored($rules, 'modules/web/out', true));
        self::assertFalse(Collector::isIgnored($rules, 'modules/api/out', true));
    }

    // ------------------------------------------------------------------ policy

    public function testDependencyDirectoriesAndBuildOutputAreDenied(): void
    {
        foreach ([
            'vendor/laravel/framework/src/x.php',
            'node_modules/left-pad/index.js',
            '.git/config',
            'public/build/app.js',
            'storage/framework/views/abc.php',
        ] as $path) {
            self::assertSame('excluded-by-policy', Collector::deniedReason($path), "should deny $path");
        }
    }

    public function testLockfilesAreDenied(): void
    {
        foreach (['composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml'] as $file) {
            self::assertSame('excluded-by-policy', Collector::deniedReason($file), "should deny $file");
        }
    }

    public function testAnythingThatCouldHoldACredentialIsDenied(): void
    {
        foreach ([
            '.env', '.env.local', '.env.production', '.env.example',
            'storage/oauth-private.key', 'storage/oauth-public.key',
            'certs/server.pem', 'id_rsa', '.npmrc', 'credentials.json', 'service-account.json',
        ] as $path) {
            self::assertNotNull(Collector::deniedReason($path), "should deny $path");
        }
    }

    public function testOrdinaryApplicationSourceIsNotDenied(): void
    {
        foreach ([
            'app/Models/User.php',
            'app/Http/Controllers/KeyController.php',
            'config/auth.php',
            'routes/web.php',
            'resources/views/welcome.blade.php',
        ] as $path) {
            self::assertNull(Collector::deniedReason($path), "should allow $path");
        }
    }

    public function testOnlyTextSourceExtensionsAreUploadable(): void
    {
        foreach (['User.php', 'app.js', 'app.css', 'welcome.blade.php', 'composer.json', 'artisan', '.gitignore'] as $file) {
            self::assertTrue(Collector::looksLikeTextSource($file), "$file should be text");
        }
        foreach (['logo.png', 'font.woff2', 'app.zip', 'video.mp4', 'noextension'] as $file) {
            self::assertFalse(Collector::looksLikeTextSource($file), "$file should not be text");
        }
    }

    public function testANulByteMeansBinaryWhateverTheExtensionSays(): void
    {
        self::assertTrue(Collector::looksBinary("PK\0\x01"));
        self::assertFalse(Collector::looksBinary('<?php echo 1;'));
    }

    // ------------------------------------------------------------------ collection

    public function testCollectsApplicationSourceAndNothingElse(): void
    {
        $root = Fixture::make([
            'app/Models/User.php' => '<?php',
            'routes/web.php' => '<?php',
            'vendor/autoload.php' => '<?php',
            'node_modules/x/i.js' => 'bad',
            '.env' => 'APP_KEY=base64:secret',
            'public/logo.png' => 'PNG',
        ]);

        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertSame(['app/Models/User.php', 'routes/web.php'], Fixture::paths($result));
        self::assertSame('excluded-by-policy', Fixture::reason($result, 'vendor'));
        self::assertSame('possible-credential-file', Fixture::reason($result, '.env'));
        self::assertSame('not-text', Fixture::reason($result, 'public/logo.png'));
    }

    public function testTheEnvFileIsNeverCollectedEvenWithItsSecrets(): void
    {
        $root = Fixture::make([
            '.env' => 'DB_PASSWORD=realsecretvalue',
            '.env.example' => 'DB_PASSWORD=',
            'config/database.php' => "<?php return ['password' => env('DB_PASSWORD')];",
        ]);

        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertSame(['config/database.php'], Fixture::paths($result));
        self::assertStringNotContainsString('realsecretvalue', (string) json_encode($result['files']));
    }

    public function testOnlyTheConfiguredPathsAreScanned(): void
    {
        $root = Fixture::make([
            'app/Models/User.php' => '<?php',
            'tests/Feature/ExampleTest.php' => '<?php',
            'resources/views/home.blade.php' => 'x',
            'composer.json' => '{}',
        ]);

        $result = Collector::collect($root, ['paths' => ['app', 'composer.json']]);

        self::assertSame(['app/Models/User.php', 'composer.json'], Fixture::paths($result));
    }

    public function testAConfiguredPathThatDoesNotExistIsReportedNotFatal(): void
    {
        $root = Fixture::make(['app/X.php' => '<?php']);
        $result = Collector::collect($root, ['paths' => ['app', 'modules']]);

        self::assertSame(['app/X.php'], Fixture::paths($result));
        self::assertSame('missing', Fixture::reason($result, 'modules'));
    }

    public function testHonoursTheProjectGitignore(): void
    {
        $root = Fixture::make([
            '.gitignore' => "generated/\n*.generated.php\n",
            'app/User.php' => '<?php',
            'app/Schema.generated.php' => '<?php',
            'generated/x.php' => '<?php',
        ]);

        $result = Collector::collect($root, ['paths' => ['.']]);
        self::assertSame(['.gitignore', 'app/User.php'], Fixture::paths($result));

        $without = Collector::collect($root, ['paths' => ['.'], 'use_gitignore' => false]);
        self::assertTrue(in_array('app/Schema.generated.php', Fixture::paths($without), true));
    }

    public function testExtraExcludePatternsAreApplied(): void
    {
        $root = Fixture::make([
            'app/User.php' => '<?php',
            'tests/UnitTest.php' => '<?php',
            'resources/js/app.min.js' => 'x',
        ]);

        $result = Collector::collect($root, ['paths' => ['.'], 'exclude' => ['tests/', '*.min.js']]);

        self::assertSame(['app/User.php'], Fixture::paths($result));
        self::assertSame('excluded-by-config', Fixture::reason($result, 'resources/js/app.min.js'));
    }

    public function testSkipsAFileOverThePerFileSizeLimit(): void
    {
        $root = Fixture::make([
            'app/Small.php' => '<?php',
            'app/Huge.php' => str_repeat('x', 300 * 1024),
        ]);

        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertSame(['app/Small.php'], Fixture::paths($result));
        self::assertSame('over-file-size-limit', Fixture::reason($result, 'app/Huge.php'));
    }

    public function testNeverFollowsASymlink(): void
    {
        $root = Fixture::make(['app/User.php' => '<?php']);
        $outside = Fixture::make(['id_rsa' => 'PRIVATE']);

        if (! @symlink($outside.'/id_rsa', $root.'/app/Linked.php')) {
            return; // no symlink permission here; the rule is still in the code
        }

        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertSame(['app/User.php'], Fixture::paths($result));
        self::assertSame('symlink', Fixture::reason($result, 'app/Linked.php'));
    }

    public function testRedactsSecretsInsideCollectedFiles(): void
    {
        $root = Fixture::make(['config/services.php' => "<?php return ['key' => 'AKIAIOSFODNN7EXAMPLE'];"]);

        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $result['files'][0]['content']);
        self::assertSame(1, $result['redactions']['aws-access-key-id']);
    }

    public function testRefusesToUploadMoreFilesThanTheServerAccepts(): void
    {
        $tree = [];
        for ($i = 0; $i < 25; $i++) {
            $tree["app/F$i.php"] = '<?php';
        }
        $root = Fixture::make($tree);

        try {
            Collector::collect($root, ['paths' => ['.'], 'max_files' => 10]);
            self::fail('expected LimitExceeded');
        } catch (LimitExceeded $e) {
            self::assertStringContainsString('larger than one scan can carry', $e->getMessage());
            self::assertStringContainsString('Largest directories', (string) $e->hint());
        }
    }

    public function testTruncateKeepsWhatFitsInAStableOrder(): void
    {
        $tree = [];
        for ($i = 0; $i < 10; $i++) {
            $tree[sprintf('app/F%02d.php', $i)] = '<?php';
        }
        $root = Fixture::make($tree);

        $result = Collector::collect($root, ['paths' => ['.'], 'max_files' => 4, 'on_limit' => 'truncate']);

        self::assertSame(['app/F00.php', 'app/F01.php', 'app/F02.php', 'app/F03.php'], Fixture::paths($result));
        self::assertTrue($result['stats']['truncated']);
        self::assertSame(6, count(array_filter($result['skipped'], static fn (array $s): bool => $s['reason'] === 'over-scan-limit')));
    }

    public function testTheLimitsMatchWhatTheServerEnforces(): void
    {
        self::assertSame(2000, Collector::MAX_FILES);
        self::assertSame(20 * 1024 * 1024, Collector::MAX_TOTAL_BYTES);
    }

    public function testStatsDescribeWhatIsActuallyGoingToBeSent(): void
    {
        $root = Fixture::make(['app/A.php' => '12345', 'app/B.php' => '123']);
        $result = Collector::collect($root, ['paths' => ['.']]);

        self::assertSame(2, $result['stats']['file_count']);
        self::assertSame(8, $result['stats']['total_bytes']);
        self::assertFalse($result['stats']['truncated']);
    }
}
