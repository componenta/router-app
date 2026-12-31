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
                'incomplete' => ['Controller'],
            ] as $name => $handler) {
                $routes->addRoute(RouteRecord::get($name, '/' . $name, $handler));
            }

            return $routes;
        }
    };

    $command = new CommandTester(new RouterListCommand($locator));
    expect($command->execute([]))->toBe(0);
    $output = $command->getDisplay();
    expect($output)->toContain('Controller::show', 'stdClass::index', 'Closure', '8 route(s)')
        ->and(substr_count($output, 'array'))->toBe(4);
});

it('lists the effective name, path and methods of grouped routes next to ungrouped routes', function (): void {
    $locator = new class implements RouteLocatorInterface {
        public function getRoutes(array $context = []): Routes
        {
            $routes = new Routes();
            $routes->group('site', '/web');
            $routes->addRoute(new RouteRecord('edit', '/item', 'EditItem', ['GET', 'POST'], group: 'site'));
            $routes->addRoute(RouteRecord::get('home', '/', 'ShowHome'));

            return $routes;
        }
    };

    $command = new CommandTester(new RouterListCommand($locator));
    expect($command->execute([]))->toBe(0);
    $output = preg_replace('/\h+/', ' ', $command->getDisplay());
    expect($output)->toContain(
        'Method Path Name Group Handler',
        'GET|POST /web/item site.edit site EditItem',
        'GET / home ShowHome',
        '2 route(s)',
    );
});
