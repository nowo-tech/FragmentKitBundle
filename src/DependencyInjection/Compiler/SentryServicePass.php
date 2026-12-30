<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\DependencyInjection\Compiler;

use Composer\InstalledVersions;
use LogicException;
use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\Null\NullFragmentFailureReporter;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_key_exists;
use function class_exists;
use function sprintf;

/**
 * Gives {@see SentryFragmentFailureReporter} the Sentry service that the installed sentry-symfony registers:
 * `Sentry\State\HubInterface` (5.x) or `Sentry\SentryBundle\Sentry` (6.x, which removed the hub).
 *
 * The bundle extension cannot do it: it does not see the services of other bundles. Autowiring cannot either: it does not
 * match the two types of the constructor, so definitions of the reporter made by the host are wired here too. A hub chosen
 * by the host (argument, binding or factory) is kept.
 */
final class SentryServicePass implements CompilerPassInterface
{
    private const ARGUMENT = '$hub';

    /**
     * Wires the reporter, or selects the null reporter when there is no Sentry service.
     *
     * @throws LogicException When SentryBundle is registered and failures would be reported to it, but its service is unknown
     */
    public function process(ContainerBuilder $container): void
    {
        $service = $this->sentryService($container);

        foreach ($container->getDefinitions() as $id => $definition) {
            if (($definition->getClass() ?? $id) === SentryFragmentFailureReporter::class && $definition->getFactory() === null) {
                $this->wire($container, $definition, $service);
            }
        }

        if ($service !== null || !$this->reportsWithoutHub($container)) {
            return;
        }

        if ($container->hasExtension('sentry')) {
            throw new LogicException(sprintf('Fragment failures would not reach Sentry: SentryBundle is registered but neither "%s" (sentry-symfony 5.x) nor "%s" (6.x) is a service. Installed sentry/sentry-symfony: %s. Install a version supported by nowo-tech/fragment-kit-bundle, or set "nowo_fragment_kit.sentry.enabled: false".', HubInterface::class, Sentry::class, $this->installedVersion()));
        }

        $container->setAlias(FragmentFailureReporterInterface::class, NullFragmentFailureReporter::class);
    }

    /**
     * The id of the Sentry service of the installed sentry-symfony, null when there is none.
     */
    private function sentryService(ContainerBuilder $container): ?string
    {
        foreach ([HubInterface::class, Sentry::class] as $id) {
            if ($container->has($id)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Whether failures go to the bundle's Sentry reporter (not to an adapter of the host) and it has no hub.
     */
    private function reportsWithoutHub(ContainerBuilder $container): bool
    {
        if (!$container->hasAlias(FragmentFailureReporterInterface::class)
            || (string) $container->getAlias(FragmentFailureReporterInterface::class) !== SentryFragmentFailureReporter::class
            || !$container->hasDefinition(SentryFragmentFailureReporter::class)) {
            return false;
        }

        $arguments = $container->getDefinition(SentryFragmentFailureReporter::class)->getArguments();

        return array_key_exists(self::ARGUMENT, $arguments) && $arguments[self::ARGUMENT] === null;
    }

    private function wire(ContainerBuilder $container, Definition $definition, ?string $service): void
    {
        $arguments = $definition->getArguments();
        foreach ([self::ARGUMENT, 0] as $key) {
            if (!array_key_exists($key, $arguments)) {
                continue;
            }
            if ($service !== null && $arguments[$key] instanceof Reference && (string) $arguments[$key] === HubInterface::class) {
                // @igor-ignore - Compile-time DI definition wiring; runs once at container build
                $definition->setArgument($key, new Reference($service, $arguments[$key]->getInvalidBehavior()));
            }

            return;
        }

        $bindings = $definition->getBindings();
        if (array_key_exists(self::ARGUMENT, $bindings)) {
            return;
        }
        foreach ([HubInterface::class, Sentry::class] as $type) {
            $binding = $bindings[$type . ' ' . self::ARGUMENT] ?? $bindings[$type] ?? null;
            if ($binding !== null) {
                // The same binding under the argument's name: a binding by type does not match the constructor's union type.
                // @igor-ignore - Compile-time DI definition wiring; runs once at container build
                $definition->setBindings($bindings + [self::ARGUMENT => $binding]);

                return;
            }
        }

        // As autowiring does: an alias for the argument's name first.
        $named = $service . ' ' . self::ARGUMENT;
        // @igor-ignore - Compile-time DI definition wiring; runs once at container build
        $definition->setArgument(self::ARGUMENT, $service === null ? null : new Reference($container->has($named) ? $named : $service));
    }

    private function installedVersion(): string
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('sentry/sentry-symfony')
            ? (string) InstalledVersions::getPrettyVersion('sentry/sentry-symfony')
            : 'unknown';
    }
}
