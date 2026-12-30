<?php

declare(strict_types=1);

namespace Sentry\SentryBundle;

use Sentry\EventId;
use Sentry\State\Scope;
use Throwable;

/**
 * Stand-in for the service of sentry-symfony 6.x, loaded only when 5.x is installed: the methods the bundle calls. The CI
 * cells on sentry-symfony 6 run the tests against the real class.
 */
class Sentry
{
    /**
     * @param callable(Scope): void $callback
     */
    public function withIsolationScope(callable $callback): void
    {
    }

    public function captureException(Throwable $exception): ?EventId
    {
        return null;
    }
}
