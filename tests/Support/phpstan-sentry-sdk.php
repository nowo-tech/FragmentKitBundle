<?php

declare(strict_types=1);

/**
 * PHPStan settings for the Sentry SDK generation in vendor/ (included by phpstan.neon.dist).
 *
 * The bundle supports sentry-symfony 5.x (hub) and 6.x (`Sentry` service); only one is installed. The type of the other one
 * comes from a stand-in. PHPStan caches this file: delete its cache (`/tmp/phpstan`) after switching versions locally.
 */
$hub = is_file(dirname(__DIR__, 2) . '/vendor/sentry/sentry/src/State/HubInterface.php');

return [
    'parameters' => [
        'scanFiles' => [__DIR__ . ($hub ? '/Sdk6/Sentry.php' : '/Sdk5/HubInterface.php')],
    ],
];
