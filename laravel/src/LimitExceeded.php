<?php

declare(strict_types=1);

namespace CodePulse\Laravel;

/**
 * The collected project is bigger than the server will accept. Thrown before anything is
 * uploaded, so an oversized project never becomes a rejected request.
 */
final class LimitExceeded extends CodePulseException
{
}
