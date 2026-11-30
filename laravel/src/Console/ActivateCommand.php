<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Console;

use CodePulse\Laravel\Client;
use CodePulse\Laravel\CodePulseException;
use Illuminate\Console\Command;

final class ActivateCommand extends Command
{
    protected $signature = 'codepulse:activate';

    protected $description = 'Check the Code Pulse key and show what this account can do';

    public function handle(): int
    {
        try {
            /** @var Client $client */
            $client = app(Client::class);
            $data = $client->activate();
        } catch (CodePulseException $e) {
            return $this->reportFailure($e);
        }

        $this->info('Key accepted for '.(string) ($data['project'] ?? config('codepulse.project')).'.');
        $this->line('  platform:     '.(string) ($data['platform'] ?? '-'));
        $this->line('  products:     '.(implode(', ', (array) ($data['products'] ?? [])) ?: 'none'));
        $this->line('  capabilities: '.(implode(', ', (array) ($data['capabilities'] ?? [])) ?: 'none'));
        $this->line('  can scan:     '.(($data['can_scan'] ?? false) ? 'yes' : 'no'));

        return ($data['can_scan'] ?? false) ? self::SUCCESS : self::FAILURE;
    }

    /** A refusal is an instruction, not a crash: message only, no stack trace. */
    private function reportFailure(CodePulseException $e): int
    {
        $this->newLine();
        if ($e->refusal() !== null) {
            $this->error('Code Pulse refused this key: '.$e->getMessage());
        } else {
            $this->error($e->getMessage());
        }
        if ($e->hint() !== null) {
            $this->newLine();
            $this->line($e->hint());
        }
        $this->newLine();

        return self::FAILURE;
    }
}
