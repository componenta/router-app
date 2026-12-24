<?php

declare(strict_types=1);

use Componenta\Http\Router\App\Console\RouterListCommand;
use Componenta\Http\Router\Contract\RouteLocatorInterface;
use Componenta\Http\Router\RouteRecord;
use Componenta\Http\Router\Routes;
use Symfony\Component\Console\Tester\CommandTester;

it('lists handler descriptions without invoking or converting arbitrary array values', function (): void {
    $locator = new class implements RouteLocatorInterface {
        public function getRoutes(array $context = []): Routes
        {
            $routes = new Routes();
            foreach ([
                'service' => 'Handler',
                'class' => [1 => 'show', 0 => 'Controller'],
                'object' => [new stdClass(), 'index'],
                'invokable' => static fn () => null,
                'options' => ['class' => 'Controller', 'method' => 'index'],
                'nested' => ['Controller', ['method']],
                'invalid' => [null, 'method'],
            ] as $name => $handler) {
                $routes->addRoute(RouteRecord::get($name, '/' . $name, $handler));
            }

            return $routes;
        }
    };

    $command = new CommandTester(new RouterListCommand($locator));
    expect($command->execute([]))->toBe(0);
    $output = $command->getDisplay();
    expect($output)->toContain('Handler', 'Controller::show', 'stdClass::index', 'Closure', '7 route(s)')
        ->and(substr_count($output, 'array'))->toBe(3);
});
