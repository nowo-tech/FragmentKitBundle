<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Integration\HttpKernel\Fixtures;

use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\NowoFragmentKitBundle;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use Nowo\FragmentKitBundle\Tests\Support\RecordingTransport;
use Nowo\FragmentKitBundle\Tests\Support\SentryApi;
use Psr\Log\NullLogger;
use Sentry\SentryBundle\SentryBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A host with the real SentryBundle (whichever version is installed) and the bundle's own reporter. Events stay in
 * {@see RecordingTransport}; there is no DSN.
 */
final class SentryTestKernel extends Kernel
{
    use MicroKernelTrait;

    /** Definition of the reporter written by a host for the constructor it had with sentry-symfony 5 only. */
    public const HOST_REPORTER = 'app.host_reporter';

    /**
     * @param array<string, mixed> $sentry nowo_fragment_kit.sentry configuration
     * @param bool $sentryBundle register SentryBundle
     * @param bool $knownService false removes the service of SentryBundle, as an unknown later version could do
     */
    public function __construct(
        private readonly string $id,
        private readonly array $sentry = [],
        private readonly bool $sentryBundle = true,
        private readonly bool $knownService = true,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new NowoFragmentKitBundle();
        if ($this->sentryBundle) {
            yield new SentryBundle();
        }
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/cache';
    }

    public function getLogDir(): string
    {
        return self::baseDir() . '/' . $this->id . '/log';
    }

    public static function baseDir(): string
    {
        return sys_get_temp_dir() . '/nowo-fragment-kit-sentry-tests';
    }

    protected function build(ContainerBuilder $container): void
    {
        if (!$this->knownService) {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->removeDefinition(SentryApi::serviceId());
                }
            });
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'router'                => ['utf8' => true],
        ]);
        $container->extension('twig', ['default_path' => __DIR__ . '/templates']);
        $container->extension('nowo_fragment_kit', [
            'fallback' => ['template' => 'fallback.html.twig'],
            'sentry'   => $this->sentry,
        ]);

        // Kernels with the same configuration would share one container class.
        $container->parameters()->set('test.kernel_id', $this->id);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(FragmentTestController::class)->autowire()->public()->tag('controller.service_arguments');
        $services->alias('test.reporter', FragmentFailureReporterInterface::class)->public();
        $services->set(self::HOST_REPORTER, SentryFragmentFailureReporter::class)
            ->autowire()
            ->arg('$config', ['enabled' => true, 'level' => 'fatal'])
            ->public();

        if ($this->sentryBundle) {
            $container->extension('sentry', ['register_error_handler' => false, 'options' => ['transport' => RecordingTransport::class]]);
            $services->set(RecordingTransport::class)->public();
            if ($this->knownService) {
                $services->alias('test.sentry', SentryApi::serviceId())->public();
            }
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('page_tolerant', '/tolerant')
            ->controller([FragmentTestController::class, 'page'])
            ->defaults(['template' => 'tolerant.html.twig']);
    }
}
