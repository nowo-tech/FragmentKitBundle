<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Integration\HttpKernel;

use LogicException;
use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\DependencyInjection\Compiler\SentryServicePass;
use Nowo\FragmentKitBundle\Model\FragmentFailureContext;
use Nowo\FragmentKitBundle\Null\NullFragmentFailureReporter;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures\FragmentTestController;
use Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures\SentryTestKernel;
use Nowo\FragmentKitBundle\Tests\Support\RecordingTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use const ARRAY_FILTER_USE_KEY;

/**
 * Fragment failures reach Sentry through the real SentryBundle. CI runs this class on sentry-symfony 5.x and 6.x.
 */
#[CoversClass(SentryFragmentFailureReporter::class)]
#[CoversClass(SentryServicePass::class)]
final class SentryReportKernelTest extends TestCase
{
    private ?SentryTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove(SentryTestKernel::baseDir());
        parent::tearDown();
    }

    public function testFailedFragmentsAreReported(): void
    {
        $this->boot(new SentryTestKernel('reported'));
        $this->assertPageIsServed();

        [$boom, $forbidden] = $this->events(2);

        self::assertSame(LogicException::class, $boom->getExceptions()[0]->getType());
        foreach ([[$boom, '500', 'boom'], [$forbidden, '403', 'forbidden']] as [$event, $status, $action]) {
            self::assertSame('warning', (string) $event->getLevel());
            self::assertSame(['fragment.failure' => 'true', 'fragment.status_code' => $status, 'fragment.suppressed' => 'true'], $this->fragmentTags($event));
            self::assertSame('page_tolerant', $event->getExtra()['fragment.parent_route']);
            self::assertSame('/tolerant', $event->getExtra()['fragment.parent_uri']);
            self::assertStringStartsWith('/_fragment', $event->getExtra()['fragment.uri']);
            self::assertSame(FragmentTestController::class . '::' . $action, $event->getExtra()['fragment.controller']);
        }
    }

    public function testReportedAddressesHaveNoQueryString(): void
    {
        $this->boot(new SentryTestKernel('query'));
        $this->assertPageIsServed('/tolerant?token=s3cret-value');

        foreach ($this->events(2) as $event) {
            self::assertSame('/tolerant', $event->getExtra()['fragment.parent_uri']);
            self::assertSame('/_fragment', $event->getExtra()['fragment.uri']);
            self::assertStringNotContainsString('s3cret-value', (string) json_encode($event->getExtra()));
            foreach ($event->getExceptions() as $exception) {
                self::assertStringNotContainsString('s3cret-value', $exception->getValue());
            }
        }
    }

    public function testConfiguredLevelIsSent(): void
    {
        $this->boot(new SentryTestKernel('level', ['level' => 'error']));
        $this->assertPageIsServed();

        self::assertSame('error', (string) $this->events(2)[0]->getLevel());
    }

    /**
     * One booted kernel, no services reset (FrankenPHP worker with kernel reuse).
     */
    public function testNothingOfAFailureStaysForLaterEvents(): void
    {
        $this->boot(new SentryTestKernel('leak'));
        $this->assertPageIsServed();

        $reporter = $this->service('test.reporter');
        self::assertInstanceOf(FragmentFailureReporterInterface::class, $reporter);
        $reporter->report(new FragmentFailureContext(new RuntimeException('first'), 503, '/f', 'child', 'home', '/p', 'App\C::m'));
        $reporter->report(new FragmentFailureContext(new RuntimeException('second'), 404));

        $sentry = $this->service('test.sentry');
        self::assertTrue(method_exists($sentry, 'captureException'));
        $sentry->captureException(new RuntimeException('unrelated'));

        $events = $this->events(5);
        self::assertSame('503', $this->fragmentTags($events[2])['fragment.status_code']);
        self::assertCount(5, $this->fragmentExtra($events[2]));
        self::assertSame('404', $this->fragmentTags($events[3])['fragment.status_code']);
        self::assertSame([], $this->fragmentExtra($events[3]));
        self::assertSame([], $this->fragmentTags($events[4]));
        self::assertSame([], $this->fragmentExtra($events[4]));
        self::assertNotSame('warning', (string) $events[4]->getLevel());
    }

    public function testReporterDefinedByTheHostIsAutowired(): void
    {
        $this->boot(new SentryTestKernel('host'));

        $reporter = $this->service(SentryTestKernel::HOST_REPORTER);
        self::assertInstanceOf(SentryFragmentFailureReporter::class, $reporter);
        $reporter->report(new FragmentFailureContext(new RuntimeException('host'), 500));

        self::assertSame('fatal', (string) $this->events(1)[0]->getLevel());
    }

    public function testNothingIsSentWhenReportingIsDisabled(): void
    {
        $this->boot(new SentryTestKernel('disabled', ['enabled' => false]));
        $this->assertPageIsServed();

        $this->events(0);
        self::assertInstanceOf(NullFragmentFailureReporter::class, $this->service('test.reporter'));
    }

    public function testPageWorksWithoutSentryBundle(): void
    {
        $this->boot(new SentryTestKernel('absent', sentryBundle: false));
        $this->assertPageIsServed();

        self::assertInstanceOf(NullFragmentFailureReporter::class, $this->service('test.reporter'));
    }

    public function testBuildStopsWhenTheSentryVersionIsUnknown(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Fragment failures would not reach Sentry');

        (new SentryTestKernel('unknown', knownService: false))->boot();
    }

    private function boot(SentryTestKernel $kernel): void
    {
        $this->kernel = $kernel;
        $kernel->boot();
    }

    private function assertPageIsServed(string $uri = '/tolerant'): void
    {
        $httpKernel = $this->service('http_kernel');
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $request  = Request::create($uri);
        $response = $httpKernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
        $httpKernel->terminate($request, $response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, substr_count((string) $response->getContent(), 'FALLBACK('));
        self::assertStringContainsString('[ALT-OK]', (string) $response->getContent());
    }

    /**
     * @return list<Event>
     */
    private function events(int $count): array
    {
        $transport = $this->service(RecordingTransport::class);
        self::assertInstanceOf(RecordingTransport::class, $transport);
        self::assertCount($count, $transport->events);

        return $transport->events;
    }

    /**
     * @return array<string, string>
     */
    private function fragmentTags(Event $event): array
    {
        return array_filter($event->getTags(), static fn (string $key): bool => str_starts_with($key, 'fragment.'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function fragmentExtra(Event $event): array
    {
        return array_filter($event->getExtra(), static fn (string $key): bool => str_starts_with($key, 'fragment.'), ARRAY_FILTER_USE_KEY);
    }

    private function service(string $id): object
    {
        self::assertNotNull($this->kernel);

        return $this->kernel->getContainer()->get($id);
    }
}
