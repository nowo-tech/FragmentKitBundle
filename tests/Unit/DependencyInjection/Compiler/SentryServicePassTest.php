<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Unit\DependencyInjection\Compiler;

use LogicException;
use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\DependencyInjection\Compiler\SentryServicePass;
use Nowo\FragmentKitBundle\DependencyInjection\FragmentKitExtension;
use Nowo\FragmentKitBundle\Null\NullFragmentFailureReporter;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(SentryServicePass::class)]
final class SentryServicePassTest extends TestCase
{
    #[DataProvider('provideServices')]
    public function testReporterGetsTheRegisteredSentryService(string $service): void
    {
        $container = $this->container(service: $service);
        (new SentryServicePass())->process($container);

        self::assertSame(SentryFragmentFailureReporter::class, $this->selected($container));
        self::assertEquals(new Reference($service), $container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    public function testNamedAutowiringAliasIsPreferred(): void
    {
        $container = $this->container(service: HubInterface::class);
        $container->register(HubInterface::class . ' $hub', stdClass::class);
        (new SentryServicePass())->process($container);

        self::assertEquals(new Reference(HubInterface::class . ' $hub'), $container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    public function testNullReporterIsSelectedWithoutSentryBundle(): void
    {
        $container = $this->container(sentryBundle: false);
        (new SentryServicePass())->process($container);

        self::assertSame(NullFragmentFailureReporter::class, $this->selected($container));
        self::assertNull($container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    public function testUnknownSentryBundleStopsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/SentryBundle is registered but neither .+ Installed sentry\/sentry-symfony: .+ or set "nowo_fragment_kit\.sentry\.enabled: false"/');

        (new SentryServicePass())->process($this->container());
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideDisabled')]
    public function testUnknownSentryBundleIsIgnoredWhenNothingIsReported(array $config): void
    {
        $container = $this->container($config);
        (new SentryServicePass())->process($container);

        self::assertNull($container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    public function testUnknownSentryBundleIsIgnoredWhenTheHostHasItsOwnReporter(): void
    {
        $container = $this->container();
        $container->register('app.reporter', stdClass::class);
        $container->setAlias(FragmentFailureReporterInterface::class, 'app.reporter');
        (new SentryServicePass())->process($container);

        self::assertSame('app.reporter', $this->selected($container));
    }

    public function testUnknownSentryBundleIsIgnoredWhenTheHostChoosesTheHub(): void
    {
        $container = $this->container();
        $container->getDefinition(SentryFragmentFailureReporter::class)->setArgument('$hub', new Reference('app.hub'));
        (new SentryServicePass())->process($container);

        self::assertSame(SentryFragmentFailureReporter::class, $this->selected($container));
        self::assertEquals(new Reference('app.hub'), $container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    #[DataProvider('provideServices')]
    public function testReporterIsNotWiredWhenReportingIsDisabled(string $service): void
    {
        $container = $this->container(['sentry' => ['enabled' => false]], $service);
        (new SentryServicePass())->process($container);

        self::assertSame(NullFragmentFailureReporter::class, $this->selected($container));
        self::assertNull($container->getDefinition(SentryFragmentFailureReporter::class)->getArgument('$hub'));
    }

    public function testHostReferenceToTheHubFollowsTheInstalledVersion(): void
    {
        $container = $this->container(service: Sentry::class);
        $named     = $this->hostDefinition()->setArgument('$hub', new Reference(HubInterface::class));
        $indexed   = $this->hostDefinition()->setArgument(0, new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
        $container->setDefinition('app.named', $named);
        $container->setDefinition('app.indexed', $indexed);
        (new SentryServicePass())->process($container);

        self::assertEquals(new Reference(Sentry::class), $named->getArgument('$hub'));
        self::assertEquals(new Reference(Sentry::class, ContainerInterface::NULL_ON_INVALID_REFERENCE), $indexed->getArgument(0));
        self::assertArrayNotHasKey('$hub', $indexed->getArguments());
    }

    public function testHostFactoryAndBindingByNameAreKept(): void
    {
        $container = $this->container(service: HubInterface::class);
        $factory   = $this->hostDefinition()->setFactory('app_reporter');
        $bound     = $this->hostDefinition()->setBindings(['$hub' => new BoundArgument(new Reference('app.hub'))]);
        $container->setDefinition('app.factory', $factory);
        $container->setDefinition('app.bound', $bound);
        (new SentryServicePass())->process($container);

        self::assertArrayNotHasKey('$hub', $factory->getArguments());
        self::assertArrayNotHasKey('$hub', $bound->getArguments());
    }

    #[DataProvider('provideTypeBindings')]
    public function testHostBindingByTypeIsKept(string $key): void
    {
        $container = $this->container(service: HubInterface::class);
        $bound     = $this->hostDefinition()->setBindings([$key => new BoundArgument(new Reference('app.hub'))]);
        $container->setDefinition('app.bound', $bound);
        (new SentryServicePass())->process($container);

        self::assertArrayNotHasKey('$hub', $bound->getArguments());
        self::assertSame($bound->getBindings()[$key], $bound->getBindings()['$hub']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideServices(): iterable
    {
        yield 'sentry-symfony 5.x' => [HubInterface::class];
        yield 'sentry-symfony 6.x' => [Sentry::class];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideDisabled(): iterable
    {
        yield 'reporting off' => [['sentry' => ['enabled' => false]]];
        yield 'bundle off' => [['enabled' => false]];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTypeBindings(): iterable
    {
        yield 'type' => [HubInterface::class];
        yield 'type and name' => [HubInterface::class . ' $hub'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function container(array $config = [], ?string $service = null, bool $sentryBundle = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new FragmentKitExtension())->load([$config], $container);

        if ($sentryBundle) {
            $container->registerExtension(new class extends Extension {
                public function load(array $configs, ContainerBuilder $container): void
                {
                }

                public function getAlias(): string
                {
                    return 'sentry';
                }
            });
        }
        if ($service !== null) {
            $container->register($service, stdClass::class);
        }

        return $container;
    }

    private function hostDefinition(): Definition
    {
        return (new Definition(SentryFragmentFailureReporter::class))->setArgument('$config', ['enabled' => true, 'level' => 'error']);
    }

    private function selected(ContainerBuilder $container): string
    {
        return (string) $container->getAlias(FragmentFailureReporterInterface::class);
    }
}
