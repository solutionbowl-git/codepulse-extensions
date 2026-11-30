<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

use CodePulse\Laravel\Console\ActivateCommand;
use CodePulse\Laravel\Console\ScanCommand;
use Illuminate\Support\ServiceProvider;

final class CodePulseServiceProvider extends ServiceProvider
{
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/codepulse.php', 'codepulse');

        $this->app->bind(Client::class, function ($app): Client {
            /** @var \Illuminate\Contracts\Config\Repository $config */
            $config = $app['config'];

            $key = (string) $config->get('codepulse.key', '');
            if ($key === '') {
                throw new CodePulseException(
                    'No Code Pulse key configured.',
                    "Add it to your .env:\n  CODEPULSE_KEY=cp_ext_...\n\nCreate a key in your Code Pulse portal under Extensions. It is shown once."
                );
            }
            if (! preg_match('/^cp_ext_[A-Za-z0-9_-]{43}$/', $key)) {
                throw new CodePulseException(
                    'CODEPULSE_KEY does not look like a Code Pulse extension key.',
                    'A key is "cp_ext_" followed by 43 characters. Copy it again from your portal — a key is shown only once, so create a new one if you no longer have it.'
                );
            }

            return new Client(
                $key,
                (string) $config->get('codepulse.url'),
                (string) $config->get('codepulse.project', 'laravel'),
                self::VERSION,
                (int) $config->get('codepulse.timeout', 180),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/codepulse.php' => $this->app->configPath('codepulse.php'),
            ], 'codepulse-config');

            $this->commands([
                ScanCommand::class,
                ActivateCommand::class,
            ]);
        }
    }
}
