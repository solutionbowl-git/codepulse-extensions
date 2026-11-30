<?php

declare(strict_types=1);

namespace CodePulse\Laravel\Console;

use CodePulse\Laravel\Client;
use CodePulse\Laravel\CodePulseException;
use CodePulse\Laravel\Collector;
use CodePulse\Laravel\Redactor;
use Illuminate\Console\Command;

/**
 * php artisan codepulse:scan
 *
 * Activation first, always: if the subscription has lapsed or the key was revoked we stop
 * there, having read nothing from disk and sent nothing anywhere.
 */
final class ScanCommand extends Command
{
    protected $signature = 'codepulse:scan
        {--dry-run : List what would be uploaded and send nothing (no key or network needed)}
        {--truncate : If the project exceeds the scan limits, upload as much as fits}
        {--no-wait : Upload and exit without waiting for the findings}
        {--status= : Skip the scan and fetch the findings of an earlier scan id}
        {--fail-on= : Exit non-zero if any finding is this severity or worse (critical|high|medium|low)}
        {--json : Print the result as JSON}';

    protected $description = 'Upload this application\'s source to Code Pulse and report the findings';

    private const SEVERITY_ORDER = ['critical', 'high', 'medium', 'low'];

    public function handle(): int
    {
        try {
            return $this->run_();
        } catch (CodePulseException $e) {
            $this->newLine();
            if ($e->refusal() !== null) {
                $this->error('Code Pulse refused this key: '.$e->getMessage());
            } else {
                $this->error(Redactor::scrub($e->getMessage()));
            }
            if ($e->hint() !== null) {
                $this->newLine();
                $this->line(Redactor::scrub($e->hint()));
            }
            $this->newLine();

            return self::FAILURE;
        }
    }

    private function run_(): int
    {
        if ($this->option('status') !== null) {
            /** @var Client $client */
            $client = app(Client::class);

            return $this->present($client->getScan((int) $this->option('status')));
        }

        $dryRun = (bool) $this->option('dry-run');

        // --- collect -----------------------------------------------------
        // In a dry run nothing leaves the machine, so no key and no network are needed.
        $client = null;
        if (! $dryRun) {
            /** @var Client $client */
            $client = app(Client::class);

            $this->line('Activating '.(string) config('codepulse.project').' against '.(string) config('codepulse.url').' ...');
            $activation = $client->activate();
            $this->line('  account:  '.(string) ($activation['project'] ?? '-'));
            $this->line('  products: '.(implode(', ', (array) ($activation['products'] ?? [])) ?: 'none'));

            if (! ($activation['can_scan'] ?? false)) {
                throw new CodePulseException(
                    'This key is valid but the account has no product that can run a scan.',
                    'Subscribe to a product in your Code Pulse portal, then run the scan again.'
                );
            }
        }

        $this->line('Collecting source from '.base_path().' ...');
        $collected = Collector::collect(base_path(), [
            'paths' => (array) config('codepulse.paths', ['.']),
            'exclude' => (array) config('codepulse.exclude', []),
            'use_gitignore' => (bool) config('codepulse.use_gitignore', true),
            'on_limit' => $this->option('truncate') ? 'truncate' : (string) config('codepulse.on_limit', 'fail'),
        ]);

        $this->line(sprintf(
            '  %d files, %.2f MB to upload',
            $collected['stats']['file_count'],
            $collected['stats']['total_bytes'] / 1048576
        ));
        foreach ($this->summariseSkips($collected['skipped']) as $line) {
            $this->line('  '.$line);
        }
        if ($collected['redactions'] !== []) {
            $parts = [];
            foreach ($collected['redactions'] as $rule => $n) {
                $parts[] = $rule.' x'.$n;
            }
            $this->line('  redacted before upload: '.implode(', ', $parts));
        }
        if ($collected['stats']['truncated']) {
            $this->warn('  truncated to fit the scan limits — some files were not uploaded');
        }
        if ($collected['stats']['file_count'] === 0) {
            throw new CodePulseException(
                'No source files to scan.',
                'Check the "paths" in config/codepulse.php, and that your .gitignore is not excluding everything.'
            );
        }

        if ($dryRun) {
            foreach ($collected['files'] as $file) {
                $this->line('  '.$file['path']);
            }
            $this->newLine();
            $this->info('Nothing was sent.');

            return self::SUCCESS;
        }

        // --- upload ------------------------------------------------------
        $this->line('Uploading ...');
        $submitted = $client->scan($collected['files']);
        $scanId = (int) ($submitted['scan_id'] ?? 0);
        $this->line(sprintf('  scan %d accepted (%d files)', $scanId, (int) ($submitted['files'] ?? 0)));

        if ($this->option('no-wait')) {
            $this->info(sprintf('Queued. Fetch the findings later with: php artisan codepulse:scan --status=%d', $scanId));

            return self::SUCCESS;
        }

        $last = null;
        $scan = $client->waitForScan($scanId, function (string $status) use (&$last): void {
            if ($status !== $last) {
                $last = $status;
                $this->line('  '.$status.' ...');
            }
        });

        return $this->present($scan);
    }

    /**
     * @param  array<string, mixed>  $scan
     */
    private function present(array $scan): int
    {
        /** @var array<int, array<string, mixed>> $findings */
        $findings = is_array($scan['findings'] ?? null) ? $scan['findings'] : [];

        if ($this->option('json')) {
            $this->line((string) json_encode($scan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->exitCodeFor($findings);
        }

        $this->newLine();

        if (($scan['status'] ?? '') === 'failed') {
            $this->error('The analysis failed on the server. Nothing was reported for this scan.');
            if (! empty($scan['error'])) {
                $this->line('  '.Redactor::scrub((string) $scan['error']));
            }

            return self::FAILURE;
        }

        if ($findings === []) {
            $this->info(sprintf('No findings in %d files.', (int) ($scan['file_count'] ?? 0)));

            return self::SUCCESS;
        }

        usort($findings, function (array $a, array $b): int {
            $d = array_search($a['severity'] ?? '', self::SEVERITY_ORDER, true) <=> array_search($b['severity'] ?? '', self::SEVERITY_ORDER, true);

            return $d !== 0 ? $d : strcmp((string) ($a['file_path'] ?? ''), (string) ($b['file_path'] ?? ''));
        });

        foreach ($findings as $finding) {
            $where = (string) ($finding['file_path'] ?? '');
            if (! empty($finding['line_start'])) {
                $where .= ':'.(int) $finding['line_start'];
            }
            $this->newLine();
            $this->line('<options=bold>'.strtoupper((string) ($finding['severity'] ?? '?')).'</> '.$where);
            $this->line('  '.Redactor::scrub((string) ($finding['title'] ?? '')));
            if (! empty($finding['detail'])) {
                $this->line('  '.Redactor::scrub((string) $finding['detail']));
            }
            if (! empty($finding['suggestion'])) {
                $this->line('  -> '.Redactor::scrub((string) $finding['suggestion']));
            }
            if (! empty($finding['kind'])) {
                $this->line('  ['.(string) $finding['kind'].']');
            }
        }

        $counts = [];
        foreach ($findings as $finding) {
            $severity = (string) ($finding['severity'] ?? '?');
            $counts[$severity] = ($counts[$severity] ?? 0) + 1;
        }
        $summary = [];
        foreach (self::SEVERITY_ORDER as $severity) {
            if (isset($counts[$severity])) {
                $summary[] = $counts[$severity].' '.$severity;
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '%d findings in %d files: %s',
            count($findings),
            (int) ($scan['file_count'] ?? 0),
            implode(', ', $summary)
        ));

        return $this->exitCodeFor($findings);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function exitCodeFor(array $findings): int
    {
        $failOn = $this->option('fail-on');
        if ($failOn === null || $failOn === '' || $failOn === 'none') {
            return self::SUCCESS;
        }
        $threshold = array_search($failOn, self::SEVERITY_ORDER, true);
        if ($threshold === false) {
            return self::SUCCESS;
        }
        foreach ($findings as $finding) {
            $index = array_search($finding['severity'] ?? '', self::SEVERITY_ORDER, true);
            if ($index !== false && $index <= $threshold) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array{path: string, reason: string}>  $skipped
     * @return array<int, string>
     */
    private function summariseSkips(array $skipped): array
    {
        $labels = [
            'excluded-by-policy' => 'excluded by policy (dependencies, build output, lockfiles, credential files)',
            'possible-credential-file' => 'possible credential files (never uploaded)',
            'gitignored' => 'gitignored',
            'excluded-by-config' => 'excluded by config/codepulse.php',
            'not-text' => 'not text source (binary, image, archive, font, ...)',
            'over-file-size-limit' => 'larger than the per-file limit',
            'symlink' => 'symlinks (never followed)',
            'unreadable' => 'unreadable',
            'over-scan-limit' => 'dropped to fit the scan limits',
            'missing' => 'configured paths that do not exist',
        ];

        $counts = [];
        foreach ($skipped as $skip) {
            $counts[$skip['reason']] = ($counts[$skip['reason']] ?? 0) + 1;
        }
        arsort($counts);

        $lines = [];
        foreach ($counts as $reason => $n) {
            $lines[] = 'skipped '.$n.': '.($labels[$reason] ?? $reason);
        }

        return $lines;
    }
}
