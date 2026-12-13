<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Integration\HttpKernel;

use LogicException;
use Nowo\FragmentKitBundle\HttpKernel\Fragment\ResilientFragmentHandler;
use Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures\FragmentTestController;
use Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures\FragmentTestKernel;
use Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures\RecordingFragmentFailureReporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * Renders real Twig fragments whose controllers throw or return HTTP errors.
 */
#[CoversClass(ResilientFragmentHandler::class)]
final class ResilientFragmentKernelTest extends TestCase
{
    private const BOOM = FragmentTestController::class . '::boom';

    private ?FragmentTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-fragment-kit-tests');
        parent::tearDown();
    }

    public function testThrowingFragmentControllerGetsFallbackAndIsReported(): void
    {
        $content = $this->request('/tolerant');

        self::assertStringContainsString('[FALLBACK(500|' . self::BOOM . '|page_tolerant|no-route)', $content);
        self::assertStringContainsString('[FALLBACK(403|' . FragmentTestController::class . '::forbidden|page_tolerant|no-route)', $content);
        self::assertStringContainsString('[ALT-OK]', $content);

        $reports = $this->reporter()->reports;
        self::assertCount(2, $reports);
        self::assertInstanceOf(LogicException::class, $reports[0]->exception);
        self::assertSame('/tolerant', $reports[0]->parentUri);
    }

    public function testAltIsTriedBeforeFallback(): void
    {
        $content = $this->request('/alt');

        self::assertStringContainsString('[ALT-OK]', $content);
        self::assertStringContainsString('[FALLBACK(403|' . self::BOOM . '|page_alt|no-route)', $content);
        self::assertCount(1, $this->reporter()->reports);
    }

    public function testIgnoreErrorsFalseStillFailsTheParentPage(): void
    {
        try {
            $this->request('/strict');
            self::fail('Expected the fragment exception to propagate.');
        } catch (Throwable $exception) {
            self::assertTrue($this->chainContains($exception, LogicException::class));
        }

        self::assertSame([], $this->reporter()->reports);
    }

    public function testIgnoreErrorsDefaultsToTrueWhenKernelIsNotInDebug(): void
    {
        self::assertStringContainsString('[FALLBACK(500|' . self::BOOM, $this->request('/default'));
    }

    public function testIgnoreErrorsDefaultsToFalseWhenKernelIsInDebug(): void
    {
        try {
            $this->request('/default', debug: true);
            self::fail('Expected the fragment exception to propagate in debug.');
        } catch (Throwable $exception) {
            self::assertTrue($this->chainContains($exception, LogicException::class));
        }
    }

    /**
     * The reporter SPI is replaced by a plain host `services` alias (no compiler pass): the host alias wins over the
     * alias the bundle extension sets, so a standard or DDD host plugs its own adapter in with one line of config.
     */
    public function testHostServicesAliasReplacesTheReporter(): void
    {
        $this->kernel = new FragmentTestKernel('test', false, hostAlias: true);
        $this->kernel->boot();

        $response = $this->kernel->handle(Request::create('/tolerant'), HttpKernelInterface::MAIN_REQUEST, false);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('[FALLBACK(500|' . self::BOOM . '|page_tolerant|no-route)', (string) $response->getContent());
        self::assertCount(2, $this->reporter()->reports);
    }

    public function testThrowingHostReporterDoesNotBreakTheParentPage(): void
    {
        $content = $this->request('/tolerant', reporterThrows: true);

        self::assertStringContainsString('[FALLBACK(500|' . self::BOOM . '|page_tolerant|no-route)', $content);
        self::assertStringContainsString('[ALT-OK]', $content);
        self::assertCount(2, $this->reporter()->reports);
    }

    /**
     * REQ-RUNTIME-002 worker test: one booted kernel serves 1,100 pages through the `http_kernel` service directly, so
     * the services resetter never runs between them (`Kernel::handle()` would call it before every request). The
     * fragments fail while the host reporter throws; every page still renders its own fallback, every report carries
     * its own request, and memory stays flat.
     */
    public function testManyRequestsWithAThrowingReporterOnOneKernelKeepMemoryFlat(): void
    {
        $this->kernel = new FragmentTestKernel('test', false);
        $this->kernel->boot();
        $reporter        = $this->reporter();
        $reporter->throw = true;
        self::assertNotNull($this->kernel);
        $httpKernel = $this->kernel->getContainer()->get('http_kernel');
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $page = static function (string $path) use ($reporter, $httpKernel): string {
            $request  = Request::create($path);
            $response = $httpKernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
            $httpKernel->terminate($request, $response);
            self::assertSame(200, $response->getStatusCode());
            $last = end($reporter->reports);
            self::assertNotFalse($last);
            self::assertSame($path, $last->parentUri, 'the report carries this request, not a previous one');
            $reporter->reports = [];

            return (string) $response->getContent();
        };

        for ($i = 0; $i < 100; ++$i) {
            $page($i % 2 === 0 ? '/tolerant' : '/alt');
        }
        gc_collect_cycles();
        $baseline = memory_get_usage();

        for ($i = 0; $i < 1000; ++$i) {
            $content = $page($i % 2 === 0 ? '/tolerant' : '/alt');
            self::assertStringContainsString($i % 2 === 0 ? '|page_tolerant|' : '|page_alt|', $content);
        }
        gc_collect_cycles();

        self::assertLessThan(512 * 1024, memory_get_usage() - $baseline);
    }

    private function request(string $path, bool $debug = false, bool $reporterThrows = false): string
    {
        $this->kernel = new FragmentTestKernel($debug ? 'test_debug' : 'test', $debug);
        $this->kernel->boot();
        $this->reporter()->throw = $reporterThrows;

        self::assertNotNull($this->kernel);
        $response = $this->kernel->handle(Request::create($path), HttpKernelInterface::MAIN_REQUEST, false);
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getContent();
    }

    private function reporter(): RecordingFragmentFailureReporter
    {
        self::assertNotNull($this->kernel);
        $reporter = $this->kernel->getContainer()->get(RecordingFragmentFailureReporter::class);
        self::assertInstanceOf(RecordingFragmentFailureReporter::class, $reporter);

        return $reporter;
    }

    /**
     * @param class-string<Throwable> $class
     */
    private function chainContains(Throwable $exception, string $class): bool
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
