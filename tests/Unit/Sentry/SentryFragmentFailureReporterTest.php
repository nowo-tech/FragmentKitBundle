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
    public function testAddressesInExceptionMessagesHaveNoQueryString(string $message, string $expected): void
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
