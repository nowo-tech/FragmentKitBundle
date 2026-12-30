<?php

declare(strict_types=1);

namespace Nowo\FragmentKitBundle\DependencyInjection\Compiler;

use Composer\InstalledVersions;
use LogicException;
use Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface;
use Nowo\FragmentKitBundle\DependencyInjection\Configuration;
use Nowo\FragmentKitBundle\Null\NullFragmentFailureReporter;
use Nowo\FragmentKitBundle\Sentry\SentryFragmentFailureReporter;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

use function array_key_exists;
use function class_exists;
use function in_array;
use function sprintf;

/**
 * Gives {@see SentryFragmentFailureReporter} the Sentry service that the installed sentry-symfony registers:
 * `Sentry\State\HubInterface` (5.x) or `Sentry\SentryBundle\Sentry` (6.x, which removed the hub).
 *
 * The bundle extension cannot do it: it does not see the services of other bundles. Autowiring cannot either: it does not
 * match the two types of the constructor, so definitions of the reporter made by the host are wired here too. A hub chosen
 * by the host (argument, binding or factory, in the definition or in one of its parents) is kept.
 *
 * Limit: the pass runs before optimization with priority -64. A reporter that a later pass adds, or whose class is a
 * parameter that a later pass sets, is not seen, and autowiring gives it null. Such a pass must set `$hub` itself.
 */
final class SentryServicePass extends AbstractRecursivePass
{
    private const ARGUMENT = '$hub';

    private const TYPES = [HubInterface::class, Sentry::class];

    /** @var list<non-empty-list<Definition>> each definition of the reporter, followed by copies of its parents */
    private array $reporters = [];

    /**
     * Wires the reporters, or selects the null reporter when there is no Sentry service.
     *
     * @throws LogicException When SentryBundle is registered and failures would be reported to it, but its service is unknown
     */
    public function process(ContainerBuilder $container): void
    {
        parent::process($container);

        $service    = $this->sentryService($container);
        $withoutHub = [];
        foreach ($this->reporters as $lineage) {
            if (!$this->wire($container, $lineage, $service)) {
                $withoutHub[] = $lineage[0];
            }
        }
        // @igor-ignore - Compile-time collection; the pass never runs at request time
        $this->reporters = [];

        if ($withoutHub !== [] && $this->isReportingEnabled($container)) {
            $this->handleMissingService($container, $withoutHub);
        }
    }

    /**
     * Collects the definitions of the reporter, also the ones written inside another definition.
     */
    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        if ($value instanceof Definition && $this->container instanceof ContainerBuilder) {
            $lineage = $this->lineage($this->container, $value);
            if ($this->isReporter($lineage, $isRoot ? (string) $this->currentId : null)) {
                // @igor-ignore - Compile-time collection; the pass never runs at request time
                $this->reporters[] = $lineage;
            }
        }

        return parent::processValue($value, $isRoot);
    }

    /**
     * The id of the Sentry service of the installed sentry-symfony, null when there is none.
     */
    private function sentryService(ContainerBuilder $container): ?string
    {
        foreach (self::TYPES as $id) {
            if ($container->has($id)) {
                return $id;
            }
        }

        return null;
    }

    private function isReportingEnabled(ContainerBuilder $container): bool
    {
        /** @var array{enabled: bool, level: string} $sentry */
        $sentry = $container->getParameter(Configuration::ALIAS . '.sentry');

        return $container->getParameter(Configuration::ALIAS . '.enabled') && $sentry['enabled'];
    }

    /**
     * @param non-empty-list<Definition> $withoutHub reporters that have no hub because there is no Sentry service
     */
    private function handleMissingService(ContainerBuilder $container, array $withoutHub): void
    {
        $selected = $this->definition($container, FragmentFailureReporterInterface::class);
        $default  = $this->definition($container, SentryFragmentFailureReporter::class);

        if (!$container->hasExtension('sentry')) {
            if ($default instanceof Definition && $selected === $default && in_array($default, $withoutHub, true)) {
                $container->setAlias(FragmentFailureReporterInterface::class, NullFragmentFailureReporter::class);
            }

            return;
        }

        foreach ($withoutHub as $definition) {
            // Not a loss: a template, or the bundle's reporter when the host selected another one.
            if ($definition->isAbstract() || ($definition === $default && $definition !== $selected)) {
                continue;
            }

            throw new LogicException(sprintf('Fragment failures would not reach Sentry: SentryBundle is registered but neither "%s" (sentry-symfony 5.x) nor "%s" (6.x) is a service. Installed sentry/sentry-symfony: %s. Install a version supported by nowo-tech/fragment-kit-bundle, or set "nowo_fragment_kit.sentry.enabled: false".', HubInterface::class, Sentry::class, $this->installedVersion()));
        }
    }

    /**
     * The definition behind an id. Null when it does not exist yet: a later pass may add it, also when an alias to it exists.
     */
    private function definition(ContainerBuilder $container, string $id): ?Definition
    {
        try {
            return $container->findDefinition($id);
        } catch (ServiceNotFoundException) {
            return null;
        }
    }

    /**
     * The definition and copies of its parents, nearest first. Copies, because the parents may be wired before the child:
     * what counts is what the host wrote.
     *
     * @return non-empty-list<Definition>
     */
    private function lineage(ContainerBuilder $container, Definition $definition): array
    {
        $lineage = [$definition];
        $seen    = [];
        while ($definition instanceof ChildDefinition && !isset($seen[$definition->getParent()])) {
            $seen[$definition->getParent()] = true;
            $definition                     = $this->definition($container, $definition->getParent());
            if ($definition instanceof Definition) {
                $lineage[] = clone $definition;
            }
        }

        return $lineage;
    }

    /**
     * Whether the container creates the reporter from this definition. The class is its own, or its nearest parent's, or its id;
     * it may use parameters. A factory of the host creates the reporter by itself.
     *
     * @param non-empty-list<Definition> $lineage
     */
    private function isReporter(array $lineage, ?string $id): bool
    {
        $class = null;
        foreach ($lineage as $definition) {
            if ($definition->getFactory() !== null) {
                return false;
            }
            $class ??= $definition->getClass();
        }

        try {
            return $this->container?->getParameterBag()->resolveValue($class ?? $id) === SentryFragmentFailureReporter::class;
        } catch (ParameterNotFoundException) {
            return false;
        }
    }

    /**
     * Gives a reporter its hub, in the order Symfony uses: argument, binding, autowiring.
     *
     * The hub of autowiring is set as a binding, not as an argument: a child definition inherits it, and an argument would win
     * over the child's own binding.
     *
     * @param non-empty-list<Definition> $lineage
     *
     * @return bool false when the hub is missing because there is no Sentry service
     */
    private function wire(ContainerBuilder $container, array $lineage, ?string $service): bool
    {
        [$definition] = $lineage;
        $key          = $this->hubArgument($lineage);
        if ($key !== null) {
            return $this->wireArgument($lineage, $key, $service);
        }

        $bindings = [];
        foreach ($lineage as $ancestor) {
            $bindings += $ancestor->getBindings();
        }
        foreach ([HubInterface::class . ' ' . self::ARGUMENT, Sentry::class . ' ' . self::ARGUMENT, self::ARGUMENT, ...self::TYPES] as $name) {
            if (!isset($bindings[$name])) {
                continue;
            }
            // The same binding under the argument's name: a binding by type does not match the constructor's union type.
            $values    = $bindings[$name]->getValues();
            $missing   = $service === null && $this->isHubReference($values[0]);
            $values[0] = $this->installedHub($values[0], $service);
            $binding   = clone $bindings[$name];
            // @igor-ignore - Compile-time DI definition wiring; runs once at container build
            $binding->setValues($values);
            // @igor-ignore - Compile-time DI definition wiring; runs once at container build
            $definition->setBindings([self::ARGUMENT => $binding] + $definition->getBindings());

            return !$missing;
        }

        // As autowiring does: an alias for the argument's name first.
        $named = $service . ' ' . self::ARGUMENT;
        $hub   = $service === null ? null : new Reference($container->has($named) ? $named : $service);
        // @igor-ignore - Compile-time DI definition wiring; runs once at container build
        $definition->setBindings([self::ARGUMENT => new BoundArgument($hub, false)] + $definition->getBindings());

        return $service !== null;
    }

    /**
     * Keeps the hub argument of the host. Two things change: a reference to the hub follows the installed version, and a key by
     * type becomes the argument's name, because it does not match the constructor's union type.
     *
     * @param non-empty-list<Definition> $lineage
     * @param array{int, int|string} $position see {@see hubArgument()}
     */
    private function wireArgument(array $lineage, array $position, ?string $service): bool
    {
        [$definition]  = $lineage;
        [$owner, $key] = $position;
        $written       = $lineage[$owner]->getArguments()[$key];
        $hub           = $this->installedHub($written, $service);
        $byType        = in_array($key, self::TYPES, true);

        if ($owner === 0 && $byType) {
            $arguments = $definition->getArguments();
            unset($arguments[$key]);
            // @igor-ignore - Compile-time DI definition wiring; runs once at container build
            $definition->setArguments($arguments + [self::ARGUMENT => $hub]);
        } elseif ($hub !== $written) {
            // @igor-ignore - Compile-time DI definition wiring; runs once at container build
            $definition->setArgument($owner === 0 ? $key : self::ARGUMENT, $hub);
        }

        return $service !== null || !$this->isHubReference($written);
    }

    /**
     * Where the host wrote the hub argument: position in the lineage and key. Null when it did not, or left it empty ('') for
     * autowiring.
     *
     * @param non-empty-list<Definition> $lineage
     *
     * @return array{int, int|string}|null
     */
    private function hubArgument(array $lineage): ?array
    {
        foreach ($lineage as $owner => $definition) {
            $arguments = $definition->getArguments();
            // "index_0" is what replaceArgument(0, …) writes in a child definition.
            foreach ([self::ARGUMENT, 'index_0', 0, ...self::TYPES] as $key) {
                if (array_key_exists($key, $arguments)) {
                    return $arguments[$key] === '' ? null : [$owner, $key];
                }
            }
        }

        return null;
    }

    private function installedHub(mixed $hub, ?string $service): mixed
    {
        return $service !== null && $service !== HubInterface::class && $this->isHubReference($hub)
            ? new Reference($service, $hub->getInvalidBehavior())
            : $hub;
    }

    /**
     * @phpstan-assert-if-true Reference $hub
     */
    private function isHubReference(mixed $hub): bool
    {
        return $hub instanceof Reference && (string) $hub === HubInterface::class;
    }

    private function installedVersion(): string
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('sentry/sentry-symfony')
            ? (string) InstalledVersions::getPrettyVersion('sentry/sentry-symfony')
            : 'unknown';
    }
}
