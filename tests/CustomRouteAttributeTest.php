<?php

declare(strict_types=1);

use Componenta\ClassFinder\ClassIterator;
use Componenta\Http\Router\App\Build\RouteBuilder;
use Componenta\Http\Router\App\Locator\AttributeRouteLocator;
use Componenta\Http\Router\App\Locator\PreparedRouteLocator;
use Componenta\Http\Router\App\Tests\BuildFixture;
use Componenta\Http\Router\Attribute\Route;
use Componenta\Http\Router\Cache\RouteCacheGenerator;
use Componenta\Http\Router\Locator\RouteLocator;
use Componenta\Tokenizer\ClassInfo;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class CustomRouteForTest extends Route {}

#[Attribute]
final class UnrelatedControllerAttribute
{
    public function __construct()
    {
        throw new LogicException('Unrelated metadata must stay lazy.');
    }
}

#[UnrelatedControllerAttribute]
#[CustomRouteForTest('custom.class', '/custom')]
final class CustomRouteController
{
    #[UnrelatedControllerAttribute]
    public const string LABEL = 'custom';

    public string $label {
        #[UnrelatedControllerAttribute]
        get => self::LABEL;
    }

    public function __invoke(): void {}

    #[Route('ordinary', '/ordinary')]
    public function index(): void {}

    #[CustomRouteForTest('custom.method', '/custom/[id]', priority: 10)]
    public function show(): void {}
}

#[CustomRouteForTest('partial', '/partial')]
final class InvalidRouteTargetController
{
    #[Route('invalid', '/invalid')]
    public string $property;
}

it('rejects invalid attribute targets without registering the rest of that class', function (): void {
    $locator = new AttributeRouteLocator(new RouteLocator(__FILE__));
    expect(fn () => $locator->handle(new ClassInfo(InvalidRouteTargetController::class)))
        ->toThrow(LogicException::class, 'class or method')
        ->and($locator->canOptimize())->toBeTrue();
});

it('keeps derived class and method routes in the source after a failed scan and a rebuild', function (): void {
    $root = sys_get_temp_dir() . '/router-custom-' . bin2hex(random_bytes(8));
    mkdir($root);
    $file = $root . '/routes.php';
    $locator = new RouteLocator($file, useCache: false);
    $generator = new RouteCacheGenerator();
    $source = new AttributeRouteLocator($locator, new ClassIterator([new ClassInfo(CustomRouteController::class)]));
    $builder = new RouteBuilder($source, $generator);

    try {
        file_put_contents($file, '<?php $routes->addRoute(\Componenta\Http\Router\RouteRecord::get("file", "/", "Home"));');
        $previous = BuildFixture::build($root, new RouteBuilder(new AttributeRouteLocator($locator), $generator));
        file_put_contents($file, '<?php throw new RuntimeException("source unavailable");');
        expect(fn () => BuildFixture::build($root, $builder))->toThrow(RuntimeException::class, 'source unavailable')
            ->and($source->finalized)->toBeFalse()
            ->and($source->canOptimize())->toBeTrue()
            ->and(BuildFixture::store($root)->load()->generation)->toBe($previous->generation);

        file_put_contents($file, '<?php');
        $current = BuildFixture::build($root, $builder);
        expect($source->canOptimize())->toBeFalse()
            ->and($current->skipped())->toHaveKey(RouteBuilder::ARTIFACT_ID)
            ->and($current->read(RouteBuilder::ARTIFACT_ID, RouteCacheGenerator::CACHE_VERSION))->toBeNull()
            ->and($previous->read(RouteBuilder::ARTIFACT_ID, RouteCacheGenerator::CACHE_VERSION))->not->toBeNull();

        $routes = (new PreparedRouteLocator($current, static fn () => $source))->getRoutes();
        expect(array_keys($routes->toArray()))->toBe(['custom.method', 'custom.class', 'ordinary'])
            ->and($routes->match($routes, '/custom', 'GET')->handler->value)->toBe(CustomRouteController::class)
            ->and($routes->match($routes, '/custom/42', 'GET')->handler->value)->toBe(CustomRouteController::class . '::show');
    } finally {
        BuildFixture::remove($root);
    }
});
