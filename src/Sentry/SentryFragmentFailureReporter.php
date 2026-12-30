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
 * The two address extras are sent without query string, credentials or `#` part. Exception messages keep their text, except
 * for the parts of an address that {@see self::cleanMessage()} removes.
 */
final readonly class SentryFragmentFailureReporter implements FragmentFailureReporterInterface
{
    /** What starts a query: the first `?` or `#` of an address with a scheme; in any other text, only a `?` with `name=`. */
    private const NAMED_QUERY = '\?(?=[\w.%\[\]&-]+=)';

    /** What follows the scheme, also as JSON writes it (`:\/\/`). */
    private const SCHEME_END = ':(?://|\\\\/\\\\/)';

    /** Opening and closing quote of a quoted text. */
    private const QUOTES = ['"' => '"', "'" => "'", '`' => '`', '<' => '>'];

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
                    $exception->setValue(self::cleanMessage($exception->getValue()));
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
     * Removes from the addresses in a message:
     *
     * - the query, up to the closing quote when the address is in quotes (the end of the message if it is never closed), or
     *   up to the next space or quote when it is not;
     * - the credentials: what is between `//` and `@`.
     *
     * A quote followed by a letter, a digit, `_`, `&` or `%` does not close anything: it is part of the query. Without a scheme
     * only a `?` followed by `name=` (letters, digits and `_ . % [ ] & -`) starts a query. Text without that form, such as most
     * regular expressions, stays as it is.
     *
     * Not removed: see "Addresses in the reports" in docs/USAGE.md.
     *
     * No pattern reads the same text twice (possessive quantifiers), so the time grows with the length of the message only.
     * If PCRE still gives up (a message of megabytes made of quotes, without JIT), the message is replaced, never sent as it is.
     */
    private static function cleanMessage(string $message): string
    {
        $patterns = [];
        foreach (self::QUOTES as $open => $close) {
            $withScheme = '[^"\'`<>?#:]*+(?:(?!' . self::SCHEME_END . '):[^"\'`<>?#:]*+)*+' . self::SCHEME_END . '[^\s"\'`<>?#]*+\K[?#]';
            $other      = '[^"\'`<>?]*+\K' . self::NAMED_QUERY;
            $patterns[] = '~(?<![\w\x80-\xff])' . $open . '(?:' . $withScheme . '|' . $other . ')' . self::upTo($close, '') . '~';
        }

        $rest       = self::upTo('"\'`<>', '\s');
        $patterns[] = '~' . self::SCHEME_END . '[^\s"\'`<>?#]*+\K(?:[?#]' . $rest . ')?+|' . self::NAMED_QUERY . $rest . '~';
        $patterns[] = '~(?://|' . self::SCHEME_END . ')\K(?:' . self::upTo('"\'`<>', '\s/?#@') . '@)++~';

        return preg_replace($patterns, '', $message) ?? '[message removed: its addresses could not be cleaned]';
    }

    /**
     * Pattern for everything before one of the closing quotes, or before one of the other characters.
     */
    private static function upTo(string $quotes, string $others): string
    {
        $text = '[^' . $quotes . $others . ']*+';

        return $text . '(?:[' . $quotes . '](?=[\w&%])' . $text . ')*+';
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
