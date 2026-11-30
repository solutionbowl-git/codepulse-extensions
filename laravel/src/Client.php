<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Code Pulse extension API.
 *
 * Three calls, exactly as the server defines them. The key only ever appears in an
 * Authorization header — never in a URL, never in a log, never in an exception message.
 */
final class Client
{
    /** The four refusals the server documents. Their messages are shown to the developer verbatim. */
    public const REFUSALS = ['invalid_key', 'revoked', 'account_suspended', 'no_active_subscription'];

    /**
     * Hosts where plain http is a developer running the platform on their own machine,
     * not a mistake that would put the key on the wire in cleartext.
     */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'host.docker.internal'];

    public function __construct(
        private readonly string $key,
        private readonly string $baseUrl,
        private readonly string $project,
        private readonly string $version,
        private readonly int $timeout = 180,
    ) {
        self::requireTls($this->baseUrl);
    }

    /**
     * Refuse to send the key over plain http to anything but a local machine.
     *
     * @throws CodePulseException
     */
    public static function requireTls(string $baseUrl): void
    {
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if ('https' === $scheme || '' === $scheme) {
            return;
        }
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        if ('http' === $scheme && (in_array($host, self::LOCAL_HOSTS, true) || str_ends_with($host, '.localhost'))) {
            return;
        }

        throw new CodePulseException(
            sprintf('Refusing to send your Code Pulse key over %s:// to %s.', $scheme ?: '?', $host ?: $baseUrl),
            'Use an https:// URL. Plain http would put the key on the wire in cleartext, where anything between you and the server can read it.'
        );
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed> The `data` object.
     *
     * @throws CodePulseException
     */
    private function request(string $method, string $path, ?array $body = null, ?int $timeout = null): array
    {
        $url = rtrim($this->baseUrl, '/').'/papi/ext'.$path;

        try {
            $request = Http::withHeaders([
                // The only place the key ever appears.
                'Authorization' => 'Bearer '.$this->key,
                'Accept' => 'application/json',
                'User-Agent' => 'codepulse-extension/'.$this->version.' (laravel)',
            ])->timeout($timeout ?? $this->timeout);

            /** @var Response $response */
            $response = $method === 'GET'
                ? $request->get($url)
                : $request->asJson()->post($url, $body ?? []);
        } catch (ConnectionException $e) {
            throw new CodePulseException(
                sprintf('Could not reach Code Pulse at %s (%s).', $this->baseUrl, Redactor::scrub($e->getMessage())),
                'Check this machine can reach the Code Pulse host, and that CODEPULSE_URL is right if you set it.'
            );
        }

        $payload = $response->json();

        if ($response->successful()) {
            if (! is_array($payload) || ($payload['status'] ?? false) !== true) {
                throw new CodePulseException(sprintf('Code Pulse returned an unexpected response (HTTP %d).', $response->status()));
            }

            return is_array($payload['data'] ?? null) ? $payload['data'] : [];
        }

        $code = is_array($payload) ? (string) ($payload['code'] ?? '') : '';
        $message = is_array($payload) && isset($payload['message'])
            ? Redactor::scrub((string) $payload['message'])
            : sprintf('Code Pulse refused the request (HTTP %d).', $response->status());

        if (in_array($code, self::REFUSALS, true)) {
            // The server's own wording, which says what to do about it.
            throw new CodePulseException($message, null, $code);
        }
        if ($response->status() === 429) {
            throw new CodePulseException(
                'Too many requests for this key (the limit is 30 a minute).',
                'Wait a minute and run it again.'
            );
        }
        if ($response->status() === 413) {
            throw new CodePulseException($message, 'Narrow "paths" or "exclude" in config/codepulse.php, or run with --truncate.');
        }

        throw new CodePulseException($message);
    }

    /**
     * Called before any work is done.
     *
     * @return array<string, mixed>
     */
    public function activate(): array
    {
        return $this->request('POST', '/activate', [
            'project_name' => $this->project,
            'extension_version' => $this->version,
        ], 30);
    }

    /**
     * @param  array<int, array{path: string, content: string}>  $files
     * @return array<string, mixed>
     */
    public function scan(array $files): array
    {
        return $this->request('POST', '/scan', [
            'project_name' => $this->project,
            'extension_version' => $this->version,
            'files' => $files,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getScan(int $id): array
    {
        return $this->request('GET', '/scan/'.$id, null, 30);
    }

    /**
     * Poll until the scan finishes, staying well inside the 30-requests-a-minute budget.
     *
     * @param  callable(string): void|null  $onTick
     * @return array<string, mixed>
     *
     * @throws CodePulseException
     */
    public function waitForScan(int $id, ?callable $onTick = null, int $intervalSeconds = 4, int $timeoutSeconds = 600): array
    {
        $startedAt = time();

        while (true) {
            $scan = $this->getScan($id);
            $status = (string) ($scan['status'] ?? 'received');

            if ($onTick !== null) {
                $onTick($status);
            }
            if ($status === 'done' || $status === 'failed') {
                return $scan;
            }
            if (time() - $startedAt > $timeoutSeconds) {
                throw new CodePulseException(
                    sprintf('Scan %d is still %s after %d seconds.', $id, $status, $timeoutSeconds),
                    sprintf('It is still running on the server. Check it later with: php artisan codepulse:scan --status=%d', $id)
                );
            }
            sleep($intervalSeconds);
        }
    }
}
