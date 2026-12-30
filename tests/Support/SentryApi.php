<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Support;

use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;

use function class_exists;
use function interface_exists;

/**
 * The Sentry SDK generation installed, so every test runs unchanged on sentry-symfony 5.x (hub) and 6.x (`Sentry` service).
 */
final class SentryApi
{
    /**
     * Id of the service that the installed SentryBundle registers.
     *
     * @return class-string
     */
    public static function serviceId(): string
    {
        return is_file(__DIR__ . '/../../vendor/sentry/sentry/src/State/HubInterface.php') ? HubInterface::class : Sentry::class;
    }

    /**
     * Loads the type of the generation that is not installed, so both code paths are tested on each one.
     */
    public static function loadStandIns(): void
    {
        if (!interface_exists(HubInterface::class)) {
            require_once __DIR__ . '/Sdk5/HubInterface.php';
        }
        if (!class_exists(Sentry::class)) {
            require_once __DIR__ . '/Sdk6/Sentry.php';
        }
    }
}
