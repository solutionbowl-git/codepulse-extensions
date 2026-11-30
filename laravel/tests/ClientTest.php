<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Tests;

use CodePulse\Laravel\Client;
use CodePulse\Laravel\CodePulseException;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    public function testRefusesPlainHttpUnlessTheHostIsLocal(): void
    {
        foreach ([
            'https://cp.test' => true,
            'http://localhost:3011' => true,
            'http://127.0.0.1:3011' => true,
            'http://dev.localhost:3011' => true,
            'http://cp.test' => false,
            'http://project-estimate.code-pulse.ai' => false,
        ] as $url => $allowed) {
            $got = true;
            try {
                Client::requireTls($url);
            } catch (CodePulseException $e) {
                $got = false;
            }
            self::assertSame($allowed, $got, $url);
        }
    }
}
