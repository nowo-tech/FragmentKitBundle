<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\Tests\Unit\DependencyInjection\Compiler;

use LogicException;
use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\DependencyInjection\Compiler\SentryServicePass;
use Nowo\FragmentKitBundle\DependencyInjection\FragmentKitExtension;
use Nowo\FragmentKitBundle\HttpKernel\Fragment\ResilientFragmentHandler;
use Nowo\FragmentKitBundle\Null\NullFragmentFailureReporter;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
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
        self::assertEquals(new Reference($service), $this->boundHub($container->getDefinition(SentryFragmentFailureReporter::class)));
    }

    public function testNamedAutowiringAliasIsPreferred(): void
    {
        $container = $this->container(service: HubInterface::class);
        $container->register(HubInterface::class . ' $hub', stdClass::class);
        (new SentryServicePass())->process($container);

        self::assertEquals(new Reference(HubInterface::class . ' $hub'), $this->boundHub($container->getDefinition(SentryFragmentFailureReporter::class)));
    }

    public function testNullReporterIsSelectedWithoutSentryBundle(): void
    {
        $container = $this->container(sentryBundle: false);
        (new SentryServicePass())->process($container);

        self::assertSame(NullFragmentFailureReporter::class, $this->selected($container));
        self::assertNull($this->boundHub($container->getDefinition(SentryFragmentFailureReporter::class)));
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

        self::assertFalse($container->hasAlias(FragmentFailureReporterInterface::class) && $this->selected($container) !== NullFragmentFailureReporter::class);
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
        $named     = self::hostDefinition()->setArgument('$hub', new Reference(HubInterface::class));
        $indexed   = self::hostDefinition()->setArgument(0, new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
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
        $factory   = self::hostDefinition()->setFactory('app_reporter');
        $bound     = self::hostDefinition()->setBindings(['$hub' => new BoundArgument(new Reference('app.hub'))]);
        $container->setDefinition('app.factory', $factory);
        $container->setDefinition('app.bound', $bound);
        (new SentryServicePass())->process($container);

        self::assertArrayNotHasKey('$hub', $factory->getArguments());
        self::assertArrayNotHasKey('$hub', $bound->getArguments());
        self::assertEquals(new Reference('app.hub'), $this->boundHub($bound));
    }

    #[DataProvider('provideTypeBindings')]
    public function testHostBindingByTypeIsKept(string $key): void
    {
        $container = $this->container(service: HubInterface::class);
        $bound     = self::hostDefinition()->setBindings([$key => new BoundArgument(new Reference('app.hub'))]);
        $container->setDefinition('app.bound', $bound);
        (new SentryServicePass())->process($container);

        self::assertArrayNotHasKey('$hub', $bound->getArguments());
        self::assertEquals($bound->getBindings()[$key], $bound->getBindings()['$hub']);
    }

    /**
     * Whole compilation, with every definition a host can write.
     *
     * @param callable(ContainerBuilder): void $host
     */
    #[DataProvider('provideHostDefinitions')]
    public function testHostDefinitionsGetTheirHub(callable $host, string $expected): void
    {
        foreach (self::provideServices() as $generation => [$service]) {
            $container = new ContainerBuilder();
            (new FragmentKitExtension())->load([], $container);
            $container->setAlias(FragmentFailureReporterInterface::class, NullFragmentFailureReporter::class);
            foreach ([$service, 'app.hub', 'app.other_hub'] as $id) {
                $container->register($id, stdClass::class)->setPublic(true);
            }
            foreach (['fragment.handler', 'request_stack', 'twig'] as $id) {
                $container->register($id, stdClass::class);
            }
            $container->removeDefinition(ResilientFragmentHandler::class);
            $container->setParameter('app.class', SentryFragmentFailureReporter::class);
            $host($container);
            $container->getDefinition('app.reporter')->setPublic(true);
            $container->addCompilerPass(new SentryServicePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -64);
            $container->compile();

            $arguments = $container->getDefinition('app.reporter')->getArguments();
            self::assertSame(['enabled' => true, 'level' => 'error'], $arguments[1] ?? $arguments['$config'], $generation);
            self::assertSame($expected === 'default' ? $service : $expected, (string) ($arguments[0] ?? $arguments['$hub'] ?? 'null'), $generation);
        }
    }

    /**
     * @return iterable<string, array{callable(ContainerBuilder): void, string}>
     */
    public static function provideHostDefinitions(): iterable
    {
        $class = SentryFragmentFailureReporter::class;
        $hub   = new Reference('app.hub');
        $child = static fn (): ChildDefinition => new ChildDefinition('app.parent');
        // The parent comes after or before the child: the order must not matter.
        $both = static function (Definition $parent, Definition $reporter, string $expected): iterable {
            yield 'parent first' => [static function (ContainerBuilder $container) use ($parent, $reporter): void {
                $container->setDefinition('app.parent', clone $parent);
                $container->setDefinition('app.reporter', clone $reporter);
            }, $expected];
            yield 'child first' => [static function (ContainerBuilder $container) use ($parent, $reporter): void {
                $container->setDefinition('app.reporter', clone $reporter);
                $container->setDefinition('app.parent', clone $parent);
            }, $expected];
        };
        $cases = [
            'class parameter'                               => [(new Definition())->setAbstract(true), self::hostDefinition()->setClass('%app.class%')->setAutowired(true), 'default'],
            'class parameter in the parent'                 => [self::hostDefinition()->setClass('%app.class%')->setAutowired(true), $child(), 'default'],
            'explicit class, hub of the parent by name'     => [self::hostDefinition()->setArgument('$hub', $hub), $child()->setClass($class)->setAutowired(true), 'app.hub'],
            'explicit class, hub of the parent by index'    => [new Definition($class, [$hub, ['enabled' => true, 'level' => 'error']]), $child()->setClass($class)->setAutowired(true), 'app.hub'],
            'hub of a parent without a class'               => [(new Definition())->setAbstract(true)->setArguments([$hub, ['enabled' => true, 'level' => 'error']]), $child()->setClass($class)->setAutowired(true), 'app.hub'],
            'hub replaced by the child'                     => [new Definition($class, [new Reference('app.other_hub'), ['enabled' => true, 'level' => 'error']]), $child()->setClass($class)->replaceArgument(0, $hub), 'app.hub'],
            'hub replaced by the child with the hub of 5.x' => [new Definition($class, [new Reference('app.other_hub'), ['enabled' => true, 'level' => 'error']]), $child()->setClass($class)->replaceArgument(0, new Reference(HubInterface::class)), 'default'],
            'binding of the parent'                         => [self::hostDefinition()->setBindings([HubInterface::class => $hub]), $child()->setClass($class)->setAutowired(true), 'app.hub'],
            'binding of the child by type'                  => [self::hostDefinition()->setAutowired(true), $child()->setClass($class)->setBindings([HubInterface::class => $hub]), 'app.hub'],
            'binding of the child by name'                  => [self::hostDefinition()->setAutowired(true), $child()->setClass($class)->setBindings(['$hub' => $hub]), 'app.hub'],
            'binding of both'                               => [self::hostDefinition()->setBindings([HubInterface::class => new Reference('app.other_hub')]), $child()->setBindings([HubInterface::class => $hub]), 'app.hub'],
            'nobody chooses'                                => [self::hostDefinition()->setAutowired(true), $child()->setClass($class), 'default'],
            'argument by type'                              => [(new Definition())->setAbstract(true), self::hostDefinition()->setArgument(HubInterface::class, $hub), 'app.hub'],
            'argument by type in the parent'                => [self::hostDefinition()->setArgument(HubInterface::class, $hub), $child()->setAutowired(true), 'app.hub'],
            'argument by type in the child'                 => [self::hostDefinition()->setAutowired(true), $child()->setArgument(HubInterface::class, $hub), 'app.hub'],
            'argument by type, the hub itself'              => [(new Definition())->setAbstract(true), self::hostDefinition()->setArgument(HubInterface::class, new Reference(HubInterface::class)), 'default'],
            'optional hub of a parent without a class'      => [(new Definition())->setAbstract(true)->setArguments([new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE), ['enabled' => true, 'level' => 'error']]), $child()->setClass($class), 'default'],
            'optional hub in a binding'                     => [(new Definition())->setAbstract(true), self::hostDefinition()->setBindings([HubInterface::class => new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)]), 'default'],
            'empty argument'                                => [(new Definition())->setAbstract(true), (new Definition($class, ['', ['enabled' => true, 'level' => 'error']]))->setAutowired(true), 'default'],
        ];
        foreach ($cases as $name => [$parent, $reporter, $expected]) {
            foreach ($both($parent, $reporter, $expected) as $order => $case) {
                yield $name . ', ' . $order => $case;
            }
        }
    }

    public function testReporterInsideAnotherDefinitionIsWired(): void
    {
        $container = $this->container(service: Sentry::class);
        $inner     = self::hostDefinition()->setAutowired(true);
        $container->register('app.composite', stdClass::class)->setArguments([[$inner]]);
        (new SentryServicePass())->process($container);

        self::assertEquals(new Reference(Sentry::class), $this->boundHub($inner));
    }

    public function testOtherDefinitionsAreNotTouched(): void
    {
        $container = $this->container(service: HubInterface::class);
        $late      = new Definition('%app.set_by_a_later_pass%');
        $factory   = (new Definition(SentryFragmentFailureReporter::class))->setFactory('app_reporter');
        $child     = new ChildDefinition('app.factory');
        $loop      = new ChildDefinition('app.loop');
        $container->addDefinitions(['app.late' => $late, 'app.factory' => $factory, 'app.child' => $child, 'app.loop' => $loop]);
        (new SentryServicePass())->process($container);

        foreach ([$late, $factory, $child, $loop] as $definition) {
            self::assertSame([], $definition->getArguments());
            self::assertSame([], $definition->getBindings());
        }
    }

    /**
     * @param callable(Definition): Definition $hub
     */
    #[DataProvider('provideHostReportersWithoutAService')]
    public function testUnknownSentryBundleStopsTheBuildForAReporterOfTheHost(callable $hub): void
    {
        $container = $this->container();
        $container->setDefinition('app.reporter', $hub(self::hostDefinition()));
        $container->setAlias(FragmentFailureReporterInterface::class, 'app.reporter');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Fragment failures would not reach Sentry');
        (new SentryServicePass())->process($container);
    }

    /**
     * @return iterable<string, array{callable(Definition): Definition}>
     */
    public static function provideHostReportersWithoutAService(): iterable
    {
        $optional = new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        yield 'autowired' => [static fn (Definition $definition): Definition => $definition->setAutowired(true)];
        yield 'optional argument' => [static fn (Definition $definition): Definition => $definition->setArgument('$hub', $optional)];
        yield 'optional binding' => [static fn (Definition $definition): Definition => $definition->setBindings([HubInterface::class => $optional])];
    }

    /**
     * The aliases exist already, the services behind them do not.
     */
    #[DataProvider('provideContainersForLateServices')]
    public function testServicesOfALaterPassAreAllowed(?string $service, bool $sentryBundle): void
    {
        $container = $this->container(service: $service, sentryBundle: $sentryBundle);
        $container->setAlias(FragmentFailureReporterInterface::class, 'app.late_reporter');
        (new SentryServicePass())->process($container);

        self::assertSame('app.late_reporter', $this->selected($container));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function provideContainersForLateServices(): iterable
    {
        yield 'without SentryBundle' => [null, false];
        yield 'SentryBundle 5.x' => [HubInterface::class, true];
        yield 'SentryBundle 6.x' => [Sentry::class, true];
        yield 'SentryBundle of an unknown version' => [null, true];
    }

    public function testAParentOfALaterPassIsAllowed(): void
    {
        $container = $this->container(service: HubInterface::class);
        $container->setAlias('app.late_parent', 'app.late_target');
        $child = (new ChildDefinition('app.late_parent'))->setClass(SentryFragmentFailureReporter::class);
        $container->setDefinition('app.child', $child);
        (new SentryServicePass())->process($container);

        self::assertEquals(new Reference(HubInterface::class), $this->boundHub($child));
    }

    public function testATemplateOfTheHostDoesNotStopTheBuild(): void
    {
        $container = $this->container();
        $container->setDefinition('app.template', self::hostDefinition()->setAbstract(true));
        $container->register('app.reporter', stdClass::class);
        $container->setAlias(FragmentFailureReporterInterface::class, 'app.reporter');
        (new SentryServicePass())->process($container);

        self::assertSame('app.reporter', $this->selected($container));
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

    private static function hostDefinition(): Definition
    {
        return (new Definition(SentryFragmentFailureReporter::class))->setArgument('$config', ['enabled' => true, 'level' => 'error']);
    }

    private function boundHub(Definition $definition): mixed
    {
        return $definition->getBindings()['$hub']->getValues()[0];
    }

    private function selected(ContainerBuilder $container): string
    {
        return (string) $container->getAlias(FragmentFailureReporterInterface::class);
    }
}
