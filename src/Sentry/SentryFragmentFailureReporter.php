<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Sentry;

use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\Model\FragmentFailureContext;
use Sentry\Event;
use Sentry\SentryBundle\Sentry;
use Sentry\Severity;
use Sentry\State\HubInterface;

/**
 * Reports suppressed fragment failures to Sentry when its service is available.
 *
 * The service is `Sentry\State\HubInterface` on sentry-symfony 5.x and `Sentry\SentryBundle\Sentry` on 6.x, which removed
 * the hub. Only one of the two types exists in an installation; naming the other one is safe because PHP does not load it.
 *
 * Uses {@see HubInterface::withScope()} / {@see Sentry::withIsolationScope()} so tags/extras do not leak across requests when
 * the kernel is reused (FrankenPHP worker, `FRANKENPHP_RESET_KERNEL` unset/false). Only the shared service is kept, never a
 * scope.
 *
 * Addresses are sent as paths, without query string, credentials or `#` part. This includes the ones that Symfony puts in
 * exception messages.
 */
final readonly class SentryFragmentFailureReporter implements FragmentFailureReporterInterface
{
    /**
     * @param array{enabled: bool, level: string} $config
     */
    public function __construct(
        private HubInterface|Sentry|null $hub,
        private array $config,
    ) {
    }

    /**
     * Sends the failure to Sentry (when its service is available and reporting is enabled) with fragment tags and extras.
     */
    public function report(FragmentFailureContext $context): void
    {
        $hub = $this->hub;
        if ($hub === null || !$this->config['enabled']) {
            return;
        }

        $severity = $this->resolveSeverity($this->config['level']);

        // @igor-ignore - Cache callback; captured vars are per-call arguments only
        $capture = static function ($scope) use ($context, $severity, $hub): void {
            $scope->setLevel($severity);
            $scope->addEventProcessor(static function (Event $event): Event {
                foreach ($event->getExceptions() as $exception) {
                    $exception->setValue(self::withoutQueryStrings($exception->getValue()));
                }

                return $event;
            });
            $scope->setTag('fragment.failure', 'true');
            $scope->setTag('fragment.status_code', (string) $context->statusCode);
            $scope->setTag('fragment.suppressed', 'true');

            if ($context->route !== null) {
                $scope->setExtra('fragment.route', $context->route);
            }

            if ($context->parentRoute !== null) {
                $scope->setExtra('fragment.parent_route', $context->parentRoute);
            }

            if ($context->parentUri !== null) {
                $scope->setExtra('fragment.parent_uri', self::address($context->parentUri));
            }

            if ($context->fragmentUri !== null) {
                $scope->setExtra('fragment.uri', self::address($context->fragmentUri));
            }

            if ($context->controller !== null) {
                $scope->setExtra('fragment.controller', $context->controller);
            }

            $hub->captureException($context->exception);
        };

        if ($hub instanceof HubInterface) {
            $hub->withScope($capture);

            return;
        }

        $hub->withIsolationScope($capture);
    }

    private static function address(string $uri): string
    {
        return (string) preg_replace(['~[?#].*~s', '~^((?:[a-z][a-z0-9+.\-]*:)?//)[^/]*@~i'], ['', '$1'], $uri);
    }

    /**
     * Removes the query string of every quoted address (`"https://…?…"`, `"GET https://…?…"`, `"/…?…"`) in a message.
     */
    private static function withoutQueryStrings(string $message): string
    {
        return (string) preg_replace('~("(?:[A-Z]+ )?(?:[a-z][a-z0-9+.\-]*:/)?/[^"?#\s]*)[?#][^"]*"~i', '$1"', $message);
    }

    private function resolveSeverity(string $level): Severity
    {
        return match (strtolower($level)) {
            'debug' => Severity::debug(),
            'info'  => Severity::info(),
            'error' => Severity::error(),
            'fatal' => Severity::fatal(),
            default => Severity::warning(),
        };
    }
}
