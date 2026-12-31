<?php

declare(strict_types=1);

use Componenta\ClassFinder\ClassIterator;
use Componenta\Http\Router\App\Locator\AttributeRouteLocator;
use Componenta\Http\Router\Attribute\Route;
use Componenta\Http\Router\Locator\RouteLocator;
use Componenta\Tokenizer\ClassInfo;
use Componenta\Tokenizer\DeclarationType;

final readonly class AttributeRouteActionInputForTest {}

final readonly class AttributeRouteControllerForTest
{
    #[Route('compiled.action', '/compiled-action')]
    public function action(AttributeRouteActionInputForTest $input): void {}
}

interface AttributeRouteContractForTest
{
    #[Route('contract', '/contract')]
    public function show(): void;
}

enum AttributeRouteEnumForTest
{
    #[Route('status', '/status')]
    public static function status(): void {}
}

it('keeps discovering enum methods after a duplicate class and ignores interface declarations', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'router-enum-');
    expect($file)->toBeString();
    try {
        file_put_contents($file, '<?php');
        $controller = new ClassInfo(AttributeRouteControllerForTest::class);
        $source = new ClassIterator([
            $controller,
            $controller,
            new ClassInfo(AttributeRouteContractForTest::class, DeclarationType::Interface_),
            new ClassInfo(AttributeRouteEnumForTest::class, DeclarationType::Enum_),
        ]);
        $locator = new AttributeRouteLocator(new RouteLocator($file), $source);
        $routes = $locator->getRoutes();

        expect(array_keys($routes->toArray()))->toBe(['compiled.action', 'status'])
            ->and($routes->match($routes, '/status', 'GET')->handler->value)
            ->toBe(AttributeRouteEnumForTest::class . '::status');
    } finally {
        unlink($file);
    }
});

it('resolves the route method target through its public collection', function (): void {
    $routesFile = tempnam(sys_get_temp_dir(), 'router-autowire-');
    expect($routesFile)->toBeString();
    file_put_contents($routesFile, "<?php\n\ndeclare(strict_types=1);\n");

    try {
        $locator = new AttributeRouteLocator(new RouteLocator($routesFile));
        $locator->handle(new ClassInfo(AttributeRouteControllerForTest::class));

        $locator->finalize();
        $routes = $locator->getRoutes();

        expect($routes->match($routes, '/compiled-action', 'GET')->handler->value)
            ->toBe(AttributeRouteControllerForTest::class . '::action');
    } finally {
        @unlink($routesFile);
    }
});
