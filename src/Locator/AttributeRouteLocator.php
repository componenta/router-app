<?php

declare(strict_types=1);

namespace Componenta\Http\Router\App\Locator;

use Componenta\ClassFinder\Attribute\ListenTo;
use Componenta\ClassFinder\ClassListenerInterface;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\ClassFinder\Exception\ListenerAlreadyFinalizedException;
use Componenta\ClassFinder\FinalizableListenerInterface;
use Componenta\ClassFinder\FinalizationStateInterface;
use Componenta\Http\Router\Attribute\Route;
use Componenta\Http\Router\Contract\RouteCollectorInterface;
use Componenta\Http\Router\Contract\RouteLocatorInterface;
use Componenta\Http\Router\Exception\RouteAlreadyExistsException;
use Componenta\Http\Router\Locator\RouteLocator;
use Componenta\Http\Router\RouteRecord;
use Componenta\Http\Router\Routes;
use Componenta\Tokenizer\ClassInfo;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Attribute-based route locator
 */
#[ListenTo(Route::class, deepSearch: true)]
final class AttributeRouteLocator implements RouteLocatorInterface, ClassListenerInterface, FinalizableListenerInterface, FinalizationStateInterface
{
    private ?Routes $routes = null;
    private bool $isFinalized = false;

    public function canOptimize(): bool
    {
        foreach ($this->attributes as [, $route]) {
            if ($route::class !== Route::class) { return false; }
        }
        return true;
    }

    public bool $finalized {
        get => $this->isFinalized;
    }

    /**
     * @var array<int, array{0:string, 1: Route}>
     */
    private array $attributes = [];

    public function __construct(
        private readonly RouteLocator $locator,
        private readonly ?ClassIteratorInterface $source = null,
    ) {
    }

    public function getRoutes(array $context = []): RouteCollectorInterface
    {
        return $context === [] ? ($this->routes ??= $this->loadRoutes()) : $this->loadRoutes($context);
    }

    /**
     * Load current file routes and the shared discovery snapshot without replacing the runtime collection.
     *
     * @param array<string, mixed> $context
     */
    public function loadRoutes(array $context = []): Routes
    {
        if (!$this->isFinalized && $this->source !== null) {
            $previous = $this->attributes;
            try {
                foreach ($this->source as $info) {
                    if ($info->isClass || $info->isEnum) { $this->handle($info); }
                }
                $routes = $this->finalizeRoutes($context);
            } catch (\Throwable $error) {
                // A failed discovery/finalization must not accumulate a
                // partially scanned collection on a subsequent attempt.
                $this->attributes = $previous;
                throw $error;
            }
            return $routes;
        }

        return $this->isFinalized ? $this->createRoutes($context) : $this->sourceRoutes($context);
    }

    public function handle(ClassInfo $info): void
    {
        if ($this->isFinalized) {
            throw ListenerAlreadyFinalizedException::forListener($this);
        }

        // Named metadata queries match the exact attribute only. Ask PHP for
        // Route subclasses too, without constructing unrelated attributes.
        $class = $info->reflector;
        $name = $class->getName();
        $found = [];
        foreach (self::routeTargets($class) as $reflector) {
            foreach ($reflector->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $target = match (true) {
                    $reflector instanceof ReflectionClass => $name,
                    $reflector instanceof ReflectionMethod => $name . '::' . $reflector->getName(),
                    default => throw new \LogicException(sprintf(
                        'Route attributes require a class or method target. Found %s::%s.',
                        $name,
                        $reflector->getName(),
                    )),
                };
                $found[] = [$target, $attribute->newInstance()];
            }
        }

        // A failing constructor must not leave a partially registered class.
        foreach ($found as $entry) {
            $this->attributes[] = $entry;
        }
    }

    /**
     * Keep invalid placements visible instead of silently dropping a route.
     *
     * @param ReflectionClass<covariant object> $class
     * @return \Generator<array-key, ReflectionClass<covariant object>|ReflectionMethod|ReflectionProperty|ReflectionClassConstant>
     */
    private static function routeTargets(ReflectionClass $class): \Generator
    {
        yield $class;
        yield from $class->getMethods();
        foreach ($class->getProperties() as $property) {
            yield $property;
            yield from $property->getHooks();
        }
        yield from $class->getReflectionConstants();
    }

    /** @param array<string, mixed> $context */
    public function finalize(array $context = []): void
    {
        $routes = $this->finalizeRoutes($context);
        $this->routes = $context === [] ? $routes : null;
    }

    /** @param array<string, mixed> $context */
    private function finalizeRoutes(array $context): Routes
    {
        if ($this->isFinalized) {
            throw ListenerAlreadyFinalizedException::forListener($this);
        }

        usort($this->attributes, static fn(array $a, array $b): int => $b[1]->priority <=> $a[1]->priority);

        $routes = $this->createRoutes($context);
        $this->isFinalized = true;
        return $routes;
    }

    /** @param array<string, mixed> $context */
    private function sourceRoutes(array $context): Routes
    {
        $routes = $this->locator->getRoutes($context);
        if (!$routes instanceof Routes) {
            throw new \LogicException('AttributeRouteLocator requires a route source file. Configure RouteLocator with useCache: false.');
        }

        return $routes;
    }

    /** @param array<string, mixed> $context */
    private function createRoutes(array $context): Routes
    {
        $routes = $this->sourceRoutes($context);

        $seen = [];

        foreach ($this->attributes as $attribute) {
            [$target, $route] = $attribute;

            $record = new RouteRecord(
                $route->name,
                $route->path,
                $target,
                $route->methods,
                $route->middlewares,
                $route->tokens,
                $route->defaults,
                $route->group
            );

            $fingerprint = $record->toArray();

            $name = $record->group === null ? $record->name : $record->group . '.' . $record->name;
            if (isset($seen[$name])) {
                if ($seen[$name] === $fingerprint) {
                    continue;
                }

                throw new RouteAlreadyExistsException($name);
            }

            $seen[$name] = $fingerprint;
            $routes->addRoute($record);
        }
        return $routes;
    }
}
