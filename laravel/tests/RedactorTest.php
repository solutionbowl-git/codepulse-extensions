<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Tests;

use CodePulse\Laravel\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    public function testRedactsAnAwsKeyButKeepsTheSurroundingLine(): void
    {
        $out = Redactor::redact("'key' => 'AKIAIOSFODNN7EXAMPLE',");
        self::assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $out['content']);
        self::assertStringContainsString("'key' =>", $out['content']);
        self::assertSame(1, $out['redactions']['aws-access-key-id']);
    }

    public function testRedactsUnquotedConfigValues(): void
    {
        $out = Redactor::redact("services:\n  db:\n    environment:\n      POSTGRES_PASSWORD: s3cret-real-value\n");
        self::assertStringNotContainsString('s3cret-real-value', $out['content']);

        $out = Redactor::redact("api_token = abcdef1234567890\n");
        self::assertStringNotContainsString('abcdef1234567890', $out['content']);
    }

    public function testTheUnquotedRuleLeavesCodeAndProseAlone(): void
    {
        foreach ([
            "\$password = getPassword(\$user);\n",
            "      POSTGRES_PASSWORD: \${DB_PASS}\n",
            "// the password is stored hashed with bcrypt\n",
        ] as $src) {
            self::assertSame($src, Redactor::redact($src)['content'], $src);
        }
    }

    public function testRedactsAWholePrivateKeyBlock(): void
    {
        $pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEAxyz\nabc==\n-----END RSA PRIVATE KEY-----";
        $out = Redactor::redact("before\n$pem\nafter");
        self::assertStringNotContainsString('MIIEowIBAAKCAQEAxyz', $out['content']);
        self::assertStringContainsString('before', $out['content']);
        self::assertStringContainsString('after', $out['content']);
    }

    public function testRedactsOurOwnExtensionKey(): void
    {
        $key = 'cp_ext_'.str_repeat('a', 43);
        $out = Redactor::redact("CODEPULSE_KEY=$key");
        self::assertStringNotContainsString($key, $out['content']);
        self::assertSame(1, $out['redactions']['codepulse-key']);
    }

    public function testRedactsALaravelAppKey(): void
    {
        $out = Redactor::redact("'key' => 'base64:".str_repeat('A', 42)."=='");
        self::assertStringNotContainsString(str_repeat('A', 42), $out['content']);
        self::assertSame(1, $out['redactions']['laravel-app-key']);
    }

    public function testRedactsAssignedSecretsInConfigFiles(): void
    {
        foreach ([
            "'password' => 'realpassword123',",
            "\$apiKey = 'abcdef1234567890';",
            "'client_secret' => 'zzzzzyyyyyxxxxx1',",
        ] as $line) {
            $out = Redactor::redact($line);
            self::assertStringContainsString('[REDACTED:', $out['content'], "not redacted: $line");
        }
    }

    public function testLeavesPlaceholdersAlone(): void
    {
        foreach ([
            "'password' => 'changeme',",
            "'api_key' => 'your-api-key',",
            "'key' => 'base64:',",
        ] as $line) {
            $out = Redactor::redact($line);
            self::assertSame($line, $out['content'], 'should not have touched a placeholder');
        }
    }

    public function testDoesNotTouchEnvCallsWhichHoldNoSecret(): void
    {
        // The whole point of config/*.php is `env('DB_PASSWORD')` with no value inline.
        $line = "'password' => env('DB_PASSWORD'),";
        self::assertSame($line, Redactor::redact($line)['content']);
    }

    public function testRedactsCredentialsInAConnectionUrlButKeepsTheHost(): void
    {
        $out = Redactor::redact('DATABASE_URL=mysql://appuser:sup3rs3cret@db.internal:3306/app');
        self::assertStringNotContainsString('sup3rs3cret', $out['content']);
        self::assertStringContainsString('@db.internal:3306/app', $out['content']);
    }

    public function testRedactsABearerTokenButKeepsTheWordBearer(): void
    {
        $out = Redactor::redact("'Authorization' => 'Bearer abcdefghijklmnopqrstuvwx'");
        self::assertStringContainsString('Bearer [REDACTED:bearer-token]', $out['content']);
        // A value an earlier rule already took out must not be redacted a second time.
        self::assertStringNotContainsString('[REDACTED:assigned-secret]', $out['content']);
    }

    public function testRedactionIsStableWhenAppliedTwice(): void
    {
        $once = Redactor::redact("'key' => 'AKIAIOSFODNN7EXAMPLE',")['content'];
        self::assertSame($once, Redactor::redact($once)['content']);
    }

    public function testScrubHidesAKeyInAnythingWeAreAboutToPrint(): void
    {
        self::assertSame('failed with cp_ext_***', Redactor::scrub('failed with cp_ext_'.str_repeat('z', 43)));
        self::assertSame('', Redactor::scrub(null));
    }
}
