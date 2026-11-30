<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

use RuntimeException;

/**
 * An error the developer can act on. The artisan commands print the message and the hint and
 * stop; they never show a stack trace for one of these.
 */
class CodePulseException extends RuntimeException
{
    private ?string $hint;

    private ?string $refusal;

    public function __construct(string $message, ?string $hint = null, ?string $refusal = null)
    {
        parent::__construct($message);
        $this->hint = $hint;
        $this->refusal = $refusal;
    }

    public function hint(): ?string
    {
        return $this->hint;
    }

    /** One of invalid_key, revoked, account_suspended, no_active_subscription — or null. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }
}
