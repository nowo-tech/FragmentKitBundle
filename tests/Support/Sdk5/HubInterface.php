<?php

declare(strict_types=1);

namespace Sentry\State;

use Sentry\EventId;
use Throwable;

/**
 * Stand-in for the hub of sentry-symfony 5.x, loaded only when 6.x is installed: the methods the bundle calls. The CI cells
 * on sentry-symfony 5 run the tests against the real interface.
 */
interface HubInterface
{
    /**
     * @param callable(Scope): void $callback
     */
    public function withScope(callable $callback): void;

    public function captureException(Throwable $exception): ?EventId;
}
