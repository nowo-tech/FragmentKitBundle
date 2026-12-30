<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Unit\Sentry;

use Nowo\FragmentKitBundle\Model\FragmentFailureContext;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use Nowo\FragmentKitBundle\Tests\Support\RecordingScope;
use Nowo\FragmentKitBundle\Tests\Support\SentryApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;

use function strlen;

/**
 * Both Sentry services on either installed SDK. Separate processes: the stand-in of the other generation must not reach the
 * kernel tests.
 */
#[CoversClass(SentryFragmentFailureReporter::class)]
#[RunTestsInSeparateProcesses]
final class SentryFragmentFailureReporterTest extends TestCase
{
    protected function setUp(): void
    {
        SentryApi::loadStandIns();
    }

    public function testReportNoopsWithoutASentryService(): void
    {
        $reporter = new SentryFragmentFailureReporter(null, ['enabled' => true, 'level' => 'warning']);
        $reporter->report(new FragmentFailureContext(new RuntimeException('x'), 500));

        $this->addToAssertionCount(1);
    }

    #[DataProvider('provideServices')]
    public function testReportNoopsWhenDisabled(string $class, string $method): void
    {
        $service = $this->service($class);
        $service->expects($this->never())->method($method);
        $service->expects($this->never())->method('captureException');

        $reporter = new SentryFragmentFailureReporter($service, ['enabled' => false, 'level' => 'warning']);
        $reporter->report(new FragmentFailureContext(new RuntimeException('x'), 403));
    }

    #[DataProvider('provideServices')]
    public function testReportCapturesExceptionWithTags(string $class, string $method): void
    {
        $exception = new RuntimeException('Error when rendering');
        $scope     = new RecordingScope();

        $reporter = new SentryFragmentFailureReporter($this->capturing($class, $method, $scope, $exception), ['enabled' => true, 'level' => 'error']);
        $reporter->report(new FragmentFailureContext(
            exception: $exception,
            statusCode: 404,
            fragmentUri: '/missing',
            route: 'child',
            parentRoute: 'home',
            parentUri: '/',
            controller: 'App\\C::m',
        ));

        $this->assertSame('error', $scope->level);
        $this->assertSame(['fragment.failure' => 'true', 'fragment.status_code' => '404', 'fragment.suppressed' => 'true'], $scope->tags);
        $this->assertSame([
            'fragment.route'        => 'child',
            'fragment.parent_route' => 'home',
            'fragment.parent_uri'   => '/',
            'fragment.uri'          => '/missing',
            'fragment.controller'   => 'App\\C::m',
        ], $scope->extra);
    }

    #[DataProvider('provideAddresses')]
    public function testAddressesAreReportedWithoutQueryString(string $address, string $expected): void
    {
        $exception = new RuntimeException('x');
        foreach (self::provideServices() as [$class, $method]) {
            $scope    = new RecordingScope();
            $reporter = new SentryFragmentFailureReporter($this->capturing($class, $method, $scope, $exception), ['enabled' => true, 'level' => 'error']);
            $reporter->report(new FragmentFailureContext($exception, 500, fragmentUri: $address, parentUri: $address));

            $this->assertSame(['fragment.parent_uri' => $expected, 'fragment.uri' => $expected], $scope->extra);
        }
    }

    #[DataProvider('provideMessages')]
    public function testAddressesInExceptionMessagesAreCleaned(string $message, string $expected): void
    {
        $exception = new RuntimeException($message);
        foreach (self::provideServices() as [$class, $method]) {
            $scope    = new RecordingScope();
            $reporter = new SentryFragmentFailureReporter($this->capturing($class, $method, $scope, $exception), ['enabled' => true, 'level' => 'error']);
            $reporter->report(new FragmentFailureContext($exception, 500));

            $event = Event::createEvent();
            $event->setExceptions([new ExceptionDataBag($exception)]);
            $this->assertCount(1, $scope->processors);
            $this->assertSame($event, $scope->processors[0]($event));
            $this->assertSame($expected, $event->getExceptions()[0]->getValue());
        }
        $this->assertSame($message, $exception->getMessage());
    }

    public function testAMessageThatCannotBeCleanedIsReplaced(): void
    {
        $exception = new RuntimeException('Error "https://h.test/x?token=S"');
        $scope     = new RecordingScope();
        $reporter  = new SentryFragmentFailureReporter($this->capturing(HubInterface::class, 'withScope', $scope, $exception), ['enabled' => true, 'level' => 'error']);
        $reporter->report(new FragmentFailureContext($exception, 500));
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($exception)]);
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        $scope->processors[0]($event);
        // PHPUnit needs PCRE to report a failure.
        ini_restore('pcre.backtrack_limit');

        $this->assertSame('[message removed: its addresses could not be cleaned]', $event->getExceptions()[0]->getValue());
    }

    /**
     * The time must grow with the length only. 5 MB is enough to notice: without the "or the end of the message" of the quote
     * pattern, 0.2 MB of `"a?x=1 ` took 1.4 s with JIT and 15 s without, four times as long for twice the size.
     */
    #[DataProvider('provideLongMessages')]
    public function testLongMessagesAreCleanedInLinearTime(string $unit, string $jit): void
    {
        ini_set('pcre.jit', $jit);
        $exception = new RuntimeException(str_repeat($unit, intdiv(5_000_000, strlen($unit))) . ' https://u:p@h.test/x?token=S');
        $scope     = new RecordingScope();
        $reporter  = new SentryFragmentFailureReporter($this->capturing(HubInterface::class, 'withScope', $scope, $exception), ['enabled' => true, 'level' => 'error']);
        $reporter->report(new FragmentFailureContext($exception, 500));
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($exception)]);

        $start = hrtime(true);
        $scope->processors[0]($event);
        $seconds = (hrtime(true) - $start) / 1e9;

        $value = $event->getExceptions()[0]->getValue();
        $this->assertLessThan(5.0, $seconds);
        // Not assertStringNotContainsString(): it would print megabytes.
        $this->assertFalse(str_contains($value, 'token=S'), 'The query is still there.');
        $this->assertFalse(str_contains($value, 'u:p@'), 'The credentials are still there.');
        if ($unit !== '"a?x=1 ' || $jit === '1') {
            $this->assertFalse(str_contains($value, 'message removed'), 'PCRE gave up.');
        }
    }

    #[DataProvider('provideSeverityLevels')]
    public function testReportResolvesAllSeverityLevels(string $level, string $expected): void
    {
        $exception = new RuntimeException('x');
        foreach (self::provideServices() as [$class, $method]) {
            $scope    = new RecordingScope();
            $reporter = new SentryFragmentFailureReporter($this->capturing($class, $method, $scope, $exception), ['enabled' => true, 'level' => $level]);
            $reporter->report(new FragmentFailureContext($exception, 500));

            $this->assertSame($expected, $scope->level);
        }
    }

    /**
     * @return iterable<string, array{class-string<HubInterface|Sentry>, string}>
     */
    public static function provideServices(): iterable
    {
        yield 'sentry-symfony 5.x' => [HubInterface::class, 'withScope'];
        yield 'sentry-symfony 6.x' => [Sentry::class, 'withIsolationScope'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'path' => ['/orders/7', '/orders/7'];
        yield 'query' => ['/orders/7?token=abc&next=/x?y', '/orders/7'];
        yield 'fragment' => ['/orders/7#token=abc', '/orders/7'];
        yield 'controller attributes' => ['/_fragment?_path=email%3Da%2540b.c%26_controller%3DApp', '/_fragment'];
        yield 'absolute' => ['https://example.test/orders?token=abc', 'https://example.test/orders'];
        yield 'credentials' => ['https://user:pass@example.test/orders?token=abc', 'https://example.test/orders'];
        yield 'at sign in the path' => ['https://example.test/@user', 'https://example.test/@user'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMessages(): iterable
    {
        yield 'no address' => ['Is "it" broken? "yes"', 'Is "it" broken? "yes"'];
        yield 'fragment handler' => ['Error when rendering "https://example.test/page?token=abc" (Status code is 403).', 'Error when rendering "https://example.test/page" (Status code is 403).'];
        yield 'router' => ['No route found for "GET https://example.test/x" (from "https://example.test/page?token=abc&b=1")', 'No route found for "GET https://example.test/x" (from "https://example.test/page")'];
        yield 'path' => ['Failed: "/page?token=abc"', 'Failed: "/page"'];

        yield 'credentials and query' => ['Error "https://u:p@h.test/x?token=S".', 'Error "https://h.test/x".'];
        yield 'credentials without a query' => ['Error "https://u:p@h.test/x".', 'Error "https://h.test/x".'];
        yield 'credentials without quotes' => ['Error https://u:p@h.test/x failed', 'Error https://h.test/x failed'];
        yield 'credentials with a quote and an at sign' => ["Error https://u:p'w@d@h.test/x failed", 'Error https://h.test/x failed'];
        yield 'credentials without a scheme' => ['Error "//u:p@h.test/x"', 'Error "//h.test/x"'];
        yield 'credentials of another protocol' => ['DSN mysql://u:p@db:3306/app?charset=utf8 failed', 'DSN mysql://db:3306/app failed'];

        yield 'no quotes' => ['GET https://h.test/x?token=S failed', 'GET https://h.test/x failed'];
        yield 'no quotes, end of the message' => ['Cannot open https://h.test/x?token=S', 'Cannot open https://h.test/x'];
        yield 'single quotes' => ["Error 'https://h.test/x?token=S' (403)", "Error 'https://h.test/x' (403)"];
        yield 'backticks (Guzzle)' => ['Client error: `GET https://u:p@h.test/x?token=S` resulted in a `403 Forbidden` response', 'Client error: `GET https://h.test/x` resulted in a `403 Forbidden` response'];
        yield 'angle brackets' => ['See <https://h.test/x?token=S> now', 'See <https://h.test/x> now'];
        yield 'unclosed quote' => ['Error "https://h.test/x?q=a b&token=S', 'Error "https://h.test/x'];
        yield 'relative path' => ['Error "x/y?token=S".', 'Error "x/y".'];
        yield 'relative path without quotes' => ['Error at x/y?token=S now', 'Error at x/y now'];
        yield 'query only' => ['Error "?token=S".', 'Error "".'];
        yield 'space in the path' => ['Error "https://h.test/my file?token=S".', 'Error "https://h.test/my file".'];
        yield 'space in the path without quotes' => ['Error https://h.test/my file?token=S now', 'Error https://h.test/my file now'];
        yield 'space in the query' => ['Error "https://h.test/x?q=a b&token=S" (403)', 'Error "https://h.test/x" (403)'];
        yield 'quote in the query' => ['Error "https://h.test/x?q="a"&token=S" (403)', 'Error "https://h.test/x" (403)'];
        yield 'quote in the query without quotes' => ['Error https://h.test/x?q="a"&token=S now', 'Error https://h.test/x now'];
        yield 'name without a value first' => ['Error "/x?flag&token=S"', 'Error "/x"'];
        yield 'query without a name, with a scheme' => ['Error "https://h.test/x?S" and https://h.test/y?S now', 'Error "https://h.test/x" and https://h.test/y now'];
        yield 'hash, with a scheme' => ['Error "https://h.test/x#token=S" and https://h.test/y#S now', 'Error "https://h.test/x" and https://h.test/y now'];
        yield 'address in a quoted text' => ['Failed "for \'https://h.test/x?token=S\' today"', 'Failed "for \'https://h.test/x\' today"'];
        yield 'several addresses' => ['"/a?b=S" https://h.test/c?S `d?e=S` \'/f?g=S\'', '"/a" https://h.test/c `d` \'/f\''];
        yield 'space in the query, single quotes' => ["Error 'https://h.test/x?q=a b&token=S' (403)", "Error 'https://h.test/x' (403)"];
        yield 'space in the query, backticks' => ['Error `https://h.test/x?q=a b&token=S` (403)', 'Error `https://h.test/x` (403)'];
        yield 'space in the query, angle brackets' => ['Error <https://h.test/x?q=a b&token=S> (403)', 'Error <https://h.test/x> (403)'];
        yield 'JSON with escaped slashes' => ['{"url":"https:\/\/u:p@h.test\/x?S","id":7}', '{"url":"https:\/\/h.test\/x","id":7}'];
        yield 'escaped slashes without quotes' => ['Error https:\/\/u:p@h.test\/x?S now', 'Error https:\/\/h.test\/x now'];
        yield 'JSON' => ['{"url":"https://h.test/x?token=S","id":7}', '{"url":"https://h.test/x","id":7}'];

        foreach ([
            'regular expression with a lookahead' => 'Password must match "/^(?=.*\d)[a-z]+$/".',
            'PHP code'                            => 'Unexpected "$a ??= 1" on line 3, or $a ??= 1',
            'regular expression with ?'           => 'Parameter must match "/^a?b$/".',
            'regular expression with #'           => 'Parameter must match "/#[a-z]+#/i".',
            'path with #'                         => 'Cannot read "/tmp/a#b.php".',
            'question after a quoted text'        => 'Got "yes"/no? Use "x" instead',
            'accent before a quote'               => 'Got "café"/no? Use "x" instead',
            'question'                            => "Isn't it 'here'? a = b",
            'address without a query'             => 'Error "https://h.test/@user/x" and https://h.test/y.',
            'question after an address'           => 'Error "https://h.test/y failed, why?" #5',
            'mail address'                        => 'Mail to a@b.test failed',
        ] as $name => $message) {
            yield $name => [$message, $message];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLongMessages(): iterable
    {
        foreach (['a', '"', '"a', '"a ', '"/a?x=1 ', '"a?x=1" ', '"a?x=1 ', '?', '?a', '?a=', '://', '://a', '"://a', ':', '/', '//a', '//a@', '@', '<', '\'a', 'https://u:p@h.test/x?token=S ', ':\\/\\/', ':\\/\\/a', '\\/'] as $unit) {
            foreach (['1', '0'] as $jit) {
                yield $unit . ' (JIT ' . $jit . ')' => [$unit, $jit];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSeverityLevels(): iterable
    {
        yield 'debug' => ['debug', 'debug'];
        yield 'info' => ['info', 'info'];
        yield 'warning' => ['warning', 'warning'];
        yield 'fatal' => ['fatal', 'fatal'];
        yield 'unknown-defaults-to-warning' => ['notice', 'warning'];
    }

    private function capturing(string $class, string $method, RecordingScope $scope, RuntimeException $exception): (HubInterface&MockObject)|(MockObject&Sentry)
    {
        $service = $this->service($class);
        $service->expects($this->once())
            ->method($method)
            ->willReturnCallback(static function (callable $callback) use ($scope): void {
                $callback($scope);
            });
        $service->expects($this->once())->method('captureException')->with($exception);

        return $service;
    }

    private function service(string $class): (HubInterface&MockObject)|(MockObject&Sentry)
    {
        return $class === HubInterface::class ? $this->createMock(HubInterface::class) : $this->createMock(Sentry::class);
    }
}
