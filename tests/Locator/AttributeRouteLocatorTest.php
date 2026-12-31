<?php

declare(strict_types=1);

use Componenta\Http\Router\App\Locator\AttributeRouteLocator;
use Componenta\ClassFinder\Exception\ListenerAlreadyFinalizedException;
use Componenta\Http\Router\Attribute\Route;
use Componenta\Http\Router\Cache\RouteCacheGenerator;
use Componenta\Http\Router\Exception\RouteAlreadyExistsException;
use Componenta\Http\Router\Locator\RouteLocator;
use Componenta\Http\Router\Routes;
use Componenta\Tokenizer\ClassInfo;

#[Route('low_priority', '/{value}', 'GET', tokens: ['value' => '[a-z]+'], priority: 0)]
final readonly class AttributeRouteLocatorLowPriorityController {}

#[Route('high_priority', '/{slug}', 'GET', tokens: ['slug' => '[a-z]+'], priority: 10)]
final readonly class AttributeRouteLocatorHighPriorityController {}

#[Route('conflicting_route', '/first', 'GET')]
final readonly class AttributeRouteLocatorFirstConflictController {}

#[Route('conflicting_route', '/second', 'GET')]
final readonly class AttributeRouteLocatorSecondConflictController {}

function routerAppRoutesFile(): string
{
    $file = tempnam(sys_get_temp_dir(), 'router-app-routes-');

    expect($file)->toBeString();

    file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n");

    return $file;
}

describe('AttributeRouteLocator', function () {
    it('adds higher priority attribute routes before lower priority routes', function () {
        $routesFile = routerAppRoutesFile();
        $locator = new AttributeRouteLocator(new RouteLocator($routesFile));

        try {
            $locator->handle(new ClassInfo(AttributeRouteLocatorLowPriorityController::class));
            $locator->handle(new ClassInfo(AttributeRouteLocatorHighPriorityController::class));
            $locator->finalize();

            $routes = $locator->getRoutes();

            expect($routes->match($routes, '/abc', 'GET')->name)->toBe('high_priority');
        } finally {
            @unlink($routesFile);
        }
    });

    it('ignores exact duplicate attribute notifications', function () {
        $routesFile = routerAppRoutesFile();
        $locator = new AttributeRouteLocator(new RouteLocator($routesFile));

        try {
            $locator->handle(new ClassInfo(AttributeRouteLocatorLowPriorityController::class));
            $locator->handle(new ClassInfo(AttributeRouteLocatorLowPriorityController::class));
            $locator->finalize();

            $routes = $locator->getRoutes();

            expect($routes->count())->toBe(1)
                ->and($routes->match($routes, '/abc', 'GET')->name)->toBe('low_priority');
        } finally {
            @unlink($routesFile);
        }
    });

    it('rejects a compiled map as an attribute source and can retry with the source file', function () {
        $routesFile = routerAppRoutesFile();
        $source = new RouteLocator($routesFile, useCache: true);
        $locator = new AttributeRouteLocator($source);

        try {
            (new RouteCacheGenerator())->generate(new Routes(), $routesFile);
            expect(fn () => $locator->getRoutes())->toThrow(LogicException::class, 'source');

            $locator->handle(new ClassInfo(AttributeRouteLocatorLowPriorityController::class));
            expect(fn () => $locator->finalize())->toThrow(LogicException::class, 'source')
                ->and($locator->finalized)->toBeFalse();

            $source->useCache = false;
            file_put_contents($routesFile, "<?php\n");
            $locator->finalize();
            expect($locator->getRoutes()->has('low_priority'))->toBeTrue();
        } finally {
            @unlink($routesFile);
        }
    });

    it('only caches the default route collection after finalization', function (array $context): void {
        $routesFile = routerAppRoutesFile();
        try {
            file_put_contents($routesFile, <<<'PHP'
                <?php
                $routes->addRoute(\Componenta\Http\Router\RouteRecord::get('index', $prefix ?? '/original', 'Home'));
                PHP);
            $locator = new AttributeRouteLocator(new RouteLocator($routesFile));
            $locator->finalize($context);
            file_put_contents($routesFile, <<<'PHP'
                <?php
                $routes->addRoute(\Componenta\Http\Router\RouteRecord::get('index', $prefix ?? '/updated', 'Home'));
                PHP);

            $routes = $locator->getRoutes();
            expect($routes->getRoute('index')->path)->toBe($context === [] ? '/original' : '/updated')
                ->and($locator->getRoutes(['prefix' => '/custom'])->getRoute('index')->path)->toBe('/custom')
                ->and($locator->getRoutes())->toBe($routes);
        } finally {
            unlink($routesFile);
        }
    })->with(['default' => [[]], 'explicit context' => [['prefix' => '/preview']]]);

    it('rejects repeated finalization', function () {
        $routesFile = routerAppRoutesFile();
        $locator = new AttributeRouteLocator(new RouteLocator($routesFile));

        try {
            $locator->finalize();

            expect(fn () => $locator->finalize())
                ->toThrow(ListenerAlreadyFinalizedException::class, AttributeRouteLocator::class);
        } finally {
            @unlink($routesFile);
        }
    });

    it('keeps rejecting conflicting duplicate route names', function () {
        $routesFile = routerAppRoutesFile();
        $locator = new AttributeRouteLocator(new RouteLocator($routesFile));

        try {
            $locator->handle(new ClassInfo(AttributeRouteLocatorFirstConflictController::class));
            $locator->handle(new ClassInfo(AttributeRouteLocatorSecondConflictController::class));

            $locator->finalize();
        } finally {
            @unlink($routesFile);
        }
    })->throws(RouteAlreadyExistsException::class);
});
