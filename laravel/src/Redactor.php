<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

/**
 * Redaction of credential-shaped strings, applied to every file before it is uploaded.
 *
 * Mirrors extensions/npm/src/redact.js and the WordPress plugin rule for rule. It is a
 * safety net: files that are *about* secrets (.env, *.pem, id_rsa) are excluded wholesale by
 * the Collector and never reach here.
 */
final class Redactor
{
    /** Values that look like a secret but carry no risk; blanking them only hurts the analysis. */
    private const PLACEHOLDER = '/^(?:x+|y+|\*+|\.+|-+|changeme|change[-_]me|placeholder|your[-_ ][\w -]*|my[-_ ][\w -]*|todo|example|example[-_][\w-]*|null|none|undefined|false|true|secret|password|test|dummy|base64:[A-Za-z0-9+\/=]{0,6}|\$\{[^}]*\}|\$[A-Z_]+|\{\{[^}]*\}\}|<[^>]*>|%[A-Za-z_]+%)$/i';

    /**
     * The rules, in order. Each replaces only the secret itself, keeping the line readable.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rules(): array
    {
        return [
            // Our own key: the one thing we must never send back to ourselves.
            ['name' => 'codepulse-key', 're' => '/cp_ext_[A-Za-z0-9_-]{20,}/'],
            [
                'name' => 'private-key-block',
                're' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----[\s\S]*?-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----/',
            ],
            ['name' => 'aws-access-key-id', 're' => '/\b(?:AKIA|ASIA|AGPA|AIDA|AROA|ANPA|ANVA)[0-9A-Z]{16}\b/'],
            ['name' => 'github-token', 're' => '/\bgh[pousr]_[A-Za-z0-9]{36,}\b/'],
            ['name' => 'slack-token', 're' => '/\bxox[abposr]-[A-Za-z0-9-]{10,}\b/'],
            ['name' => 'stripe-key', 're' => '/\b[sr]k_(?:live|test)_[A-Za-z0-9]{16,}\b/'],
            ['name' => 'razorpay-key', 're' => '/\brzp_(?:live|test)_[A-Za-z0-9]{10,}\b/'],
            ['name' => 'google-api-key', 're' => '/\bAIza[0-9A-Za-z_-]{35}\b/'],
            ['name' => 'openai-key', 're' => '/\bsk-(?:proj-)?[A-Za-z0-9_-]{20,}\b/'],
            ['name' => 'jwt', 're' => '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/'],
            // A real Laravel APP_KEY, which is base64: followed by 32 encoded bytes.
            ['name' => 'laravel-app-key', 're' => '/\bbase64:[A-Za-z0-9+\/]{40,}={0,2}/'],
            [
                'name' => 'bearer-token',
                're' => '/\b([Bb]earer|BEARER)\s+([A-Za-z0-9._~+\/=-]{16,})/',
                'replacement' => '$1 [REDACTED:bearer-token]',
                'value_group' => 2,
            ],
            [
                'name' => 'url-credentials',
                're' => '/\b([a-z][a-z0-9+.-]*:\/\/)[^\s:\/@\'"]+:[^\s:\/@\'"]+@/i',
                'replacement' => '$1[REDACTED:url-credentials]@',
                'value_group' => 0,
            ],
            // define('DB_PASSWORD', '...')
            [
                'name' => 'php-define-secret',
                're' => '/(\bdefine\s*\(\s*[\'"][A-Za-z0-9_]*(?:PASS|PASSWORD|SECRET|TOKEN|KEY|SALT|NONCE|AUTH|USER)[A-Za-z0-9_]*[\'"]\s*,\s*)([\'"])([^\'"\n]{6,})\2/i',
                'replacement' => '$1$2[REDACTED:php-define-secret]$2',
                'value_group' => 3,
            ],
            // 'password' => '...' / $apiKey = '...' / env('X', 'fallback-secret')
            [
                'name' => 'assigned-secret',
                're' => '/\b([A-Za-z0-9_.$-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth|salt)[A-Za-z0-9_.$-]*)([\'"]?\s*(?:=>|[:=])\s*)([\'"])([^\'"\n]{6,})\3/i',
                'replacement' => '$1$2$3[REDACTED:assigned-secret]$3',
                'value_group' => 4,
            ],
            // Unquoted values, one per line: docker-compose, YAML, INI and Makefile style.
            //   POSTGRES_PASSWORD: s3cret-value
            // The value may hold no whitespace and no bracket, so prose and calls such as
            // `$password = getPassword($user)` are left alone.
            [
                'name' => 'assigned-secret',
                're' => '/^([ \t]*(?:-[ \t]+)?[\'"]?)([A-Za-z0-9_.$-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth|salt)[A-Za-z0-9_.$-]*)([\'"]?[ \t]*(?:=>|[:=])[ \t]*)([^\s\'"#=\n][^\s#\n]{4,})[ \t]*$/im',
                'replacement' => '$1$2$3[REDACTED:assigned-secret]',
                'value_group' => 4,
                'skip_if' => '/[()]/',
            ],
        ];
    }

    /**
     * @return array{content: string, redactions: array<string, int>}
     */
    public static function redact(string $content): array
    {
        $out = $content;
        $counts = [];

        foreach (self::rules() as $rule) {
            $name = (string) $rule['name'];
            $replacement = $rule['replacement'] ?? '[REDACTED:'.$name.']';
            $valueGroup = (int) ($rule['value_group'] ?? 0);
            $skipIf = (string) ($rule['skip_if'] ?? '');

            $result = preg_replace_callback(
                (string) $rule['re'],
                static function (array $m) use ($name, $replacement, $valueGroup, $skipIf, &$counts): string {
                    $value = $m[$valueGroup] ?? $m[0];

                    if (preg_match(self::PLACEHOLDER, trim($value))) {
                        return $m[0];
                    }
                    // An earlier rule already took this one out; redacting it again would only
                    // throw away the hint about what kind of secret it was.
                    if (str_contains($value, '[REDACTED:')) {
                        return $m[0];
                    }
                    // A rule can refuse a value that is really code, not a credential.
                    if ('' !== $skipIf && preg_match($skipIf, $value)) {
                        return $m[0];
                    }

                    $counts[$name] = ($counts[$name] ?? 0) + 1;

                    $out = (string) $replacement;
                    for ($i = count($m) - 1; $i >= 1; $i--) {
                        $out = str_replace('$'.$i, $m[$i], $out);
                    }

                    return $out;
                },
                $out
            );

            if (is_string($result)) {
                $out = $result;
            }
        }

        return ['content' => $out, 'redactions' => $counts];
    }

    /** Strip anything key-shaped out of text we are about to print or log. */
    public static function scrub(?string $text): string
    {
        return (string) preg_replace('/cp_ext_[A-Za-z0-9_-]{6,}/', 'cp_ext_***', (string) $text);
    }
}
