<?php

declare(strict_types=1);

use Componenta\App\Console\ConfigKey as ConsoleConfigKey;
use Componenta\App\ConfigKey as AppConfigKey;
use Componenta\App\Boot\BootContext;
use Componenta\App\Boot\Target\HttpBootTargetInterface;
use Componenta\App\Scope;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Config\ConfigKey as DependencyConfigKey;
use Componenta\Http\Middleware\ConfigKey as MiddlewareConfigKey;
use Componenta\Http\Router\App\Boot\RoutingBootloader;
use Componenta\Http\Router\App\Build\RouteBuilder;
use Componenta\Http\Router\App\Build\RouteBuilderFactory;
use Componenta\Http\Router\App\Console\RouterListCommand;
use Componenta\Http\Router\App\ConfigProvider;
use Componenta\Http\Router\App\Factory\AttributeRouteLocatorFactory;
use Componenta\Http\Router\App\Factory\InterceptedRouteHandlerResolverFactory;
use Componenta\Http\Router\App\Factory\RouteLocatorFactory;
use Componenta\Http\Router\App\Locator\AttributeRouteLocator;
use Componenta\Http\Router\App\Resolver\InterceptedRouteHandlerMiddleware;
use Componenta\Http\Router\App\Resolver\InterceptedRouteHandlerResolver;
use Componenta\Http\Router\ConfigKey as RouterConfigKey;
use Componenta\Http\Router\Contract\RouteLocatorInterface;
use Componenta\Http\Router\Middleware\DispatchRouteMiddleware;
use Componenta\Http\Router\Middleware\MatchRouteMiddleware;
use Componenta\DI\CallableExecutorInterface;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\InterceptorInterface;
use Componenta\Interceptor\PipelineInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RouterAppFactoryTestContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(private array $entries) {}

    public function get(string $id): mixed
    {
        if (!$this->has($id)) {
            throw new RuntimeException("Missing container entry: {$id}");
        }

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }
}

final class RouterAppFactoryCallableExecutor implements CallableExecutorInterface
{
    public function resolve(mixed $callable): callable
    {
        if (!is_callable($callable)) {
            throw new InvalidArgumentException('Callable expected.');
        }

        return $callable(...);
    }

    public function call(mixed $callable, array $params = []): mixed
    {
        return $this->resolve($callable)(...$params);
    }
}

final class RouterAppBootTarget implements HttpBootTargetInterface
{
    /** @var list<array{middleware: mixed, priority: int}> */
    public array $pipes = [];

    public function pipe(mixed $middleware, int $priority = 0): void
    {
        $this->pipes[] = [
            'middleware' => $middleware,
            'priority' => $priority,
        ];
    }
}

describe('router app ConfigProvider', function () {
    it('registers the route builder and runtime factories', function () {
        $config = (new ConfigProvider())();

        expect($config[AppConfigKey::BUILDERS])->toBe([RouteBuilder::class])
            ->and($config[AppConfigKey::BOOTLOADERS])->toBe([RoutingBootloader::class])
            ->and($config)->not->toHaveKey(MiddlewareConfigKey::RESOLVERS)
            ->and($config[DependencyConfigKey::DEPENDENCIES][DependencyConfigKey::ALIASES][RouterConfigKey::HANDLER_RESOLVER])
            ->toBe(InterceptedRouteHandlerResolver::class)
            ->and($config[ConsoleConfigKey::COMMANDS])->toBe([
            RouterListCommand::class,
        ])->and($config[RouterConfigKey::ROUTES_FILE])->toBe('config/routes.php')
            ->and($config[DependencyConfigKey::DEPENDENCIES])->not->toHaveKey('autowires')
            ->and($config[DependencyConfigKey::DEPENDENCIES][DependencyConfigKey::FACTORIES])
            ->toBe([
                RouteBuilder::class => RouteBuilderFactory::class,
                AttributeRouteLocator::class => AttributeRouteLocatorFactory::class,
                RouteLocatorInterface::class => RouteLocatorFactory::class,
                InterceptedRouteHandlerResolver::class => InterceptedRouteHandlerResolverFactory::class,
            ]);
    });

    it('builds the intercepted route handler resolver from the interceptor pipeline service', function () {
        $services = new RouterAppFactoryTestContainer([
            CallableExecutorInterface::class => new RouterAppFactoryCallableExecutor(),
            PipelineInterface::class => $this->createStub(PipelineInterface::class),
        ]);
        $resolver = (new InterceptedRouteHandlerResolverFactory())(
            new ContainerValue($services, new Config([], new Environment([]))),
        );

        expect($resolver)->toBeInstanceOf(InterceptedRouteHandlerResolver::class);
    });

    it('reports the pipeline ID when its service has the wrong type', function (): void {
        $services = new RouterAppFactoryTestContainer([
            CallableExecutorInterface::class => new RouterAppFactoryCallableExecutor(),
            PipelineInterface::class => new stdClass(),
        ]);
        $container = new ContainerValue($services, new Config([], new Environment([])));

        expect(fn () => (new InterceptedRouteHandlerResolverFactory())($container))
            ->toThrow(InvalidContainerValueException::class, PipelineInterface::class);
    });

    it('registers match and dispatch in order at routing priority', function () {
        $target = new RouterAppBootTarget();
        $bootloader = new RoutingBootloader();

        $bootloader->boot(new BootContext(
            new ContainerValue(new RouterAppFactoryTestContainer([]), new Config([], new \Componenta\Config\Environment([]))),
            Scope::HTTP,
            $target,
        ));

        expect($target->pipes)->toBe([
            [
                'middleware' => MatchRouteMiddleware::class,
                'priority' => 50,
            ],
            [
                'middleware' => DispatchRouteMiddleware::class,
                'priority' => 50,
            ],
        ]);
    });
});


it('selects exactly one intercepted route resolver and executes it in the composed middleware chain', function (): void {
    $interceptor = new class implements InterceptorInterface {
        public int $calls = 0;

        public function intercept(CallableContextInterface $context, ContextHandlerInterface $handler): mixed
        {
            ++$this->calls;
            return $handler->handle($context);
        }
    };
    $responseFactory = $this->createStub(ResponseFactoryInterface::class);
    $streamFactory = $this->createStub(StreamFactoryInterface::class);
    $composition = (new \Componenta\Config\ConfigFactory())->create(
        new \Componenta\Config\Environment([]),
        new \Componenta\Http\Middleware\ConfigProvider(),
        new \Componenta\Http\ResponderConfigProvider(),
        new \Componenta\Interceptor\ConfigProvider(),
        new \Componenta\Http\Router\ConfigProvider(),
        new ConfigProvider(),
        static fn (): array => [
            \Componenta\Interceptor\ConfigKey::HTTP_INTERCEPTORS => [$interceptor],
            DependencyConfigKey::DEPENDENCIES => [DependencyConfigKey::SERVICES => [
                ResponseFactoryInterface::class => $responseFactory,
                StreamFactoryInterface::class => $streamFactory,
            ]],
        ],
    );
    expect($composition->config->get(MiddlewareConfigKey::RESOLVERS))->toBe([RouterConfigKey::HANDLER_RESOLVER])
        ->and($composition->dependencies->sections[DependencyConfigKey::ALIASES][RouterConfigKey::HANDLER_RESOLVER])
        ->toBe(InterceptedRouteHandlerResolver::class);

    // CallableExecutorInterface belongs to DI's protected core services.
    // Use the actual container and interceptor provider instead of binding
    // a conflicting executor or a stub of the older pipeline contract.
    $container = (new \Componenta\DI\ContainerFactory())->create($composition->config, $composition->dependencies);
    expect($container->service(CallableExecutorInterface::class))->toBeInstanceOf(CallableExecutorInterface::class)
        ->and($container->service(PipelineInterface::class))->toBeInstanceOf(PipelineInterface::class)
        ->and($container->service(InterceptedRouteHandlerResolver::class)->resolve(new stdClass()))->toBeNull();

    $request = $this->createStub(ServerRequestInterface::class);
    $response = $this->createStub(ResponseInterface::class);
    $next = $this->createMock(RequestHandlerInterface::class);
    $next->expects($this->never())->method('handle');

    $resolved = $container->service(\Componenta\Http\Middleware\MiddlewareFactory::class)->createMiddleware(
        new \Componenta\Http\Router\RouteHandler(
            static function (#[\Componenta\DI\Attribute\CurrentRequest] ServerRequestInterface $actual) use ($request, $response): ResponseInterface {
                if ($actual !== $request) {
                    throw new LogicException('Route handler did not receive the current request.');
                }
                return $response;
            },
        ),
    );
    expect($resolved)->toBeInstanceOf(InterceptedRouteHandlerMiddleware::class)
        ->and($resolved->process($request, $next))->toBe($response)
        ->and($interceptor->calls)->toBe(1);
});


it('keeps the selected callable across intercepted requests despite changes to caller references', function (): void {
    $expected = $this->createStub(ResponseInterface::class);
    $alternative = $this->createStub(ResponseInterface::class);
    $controller = new class($expected, $alternative) {
        public function __construct(private ResponseInterface $first, private ResponseInterface $second) {}
        public function show(): ResponseInterface { return $this->first; }
        public function delete(): ResponseInterface { return $this->second; }
    };
    $original = $controller;
    $method = 'show';
    $pipeline = $this->createMock(PipelineInterface::class);
    $pipeline->expects($this->exactly(4))->method('handle')->willReturnCallback(
        static function (CallableContextInterface $context) use ($original): ResponseInterface {
            expect($context->getCallable())->toBe([$original, 'show'])
                ->and($context->getAttribute(CallableContextInterface::SCOPE_ATTRIBUTE))->toBe(\Componenta\Interceptor\Scope::HTTP);
            return ($context->getCallable())();
        },
    );
    $middleware = new InterceptedRouteHandlerMiddleware([&$controller, &$method], $pipeline);
    $request = $this->createStub(ServerRequestInterface::class);
    $next = $this->createMock(RequestHandlerInterface::class);
    $next->expects($this->never())->method('handle');
    expect($middleware->process($request, $next))->toBe($expected);
    $method = 'delete';
    expect($middleware->process($request, $next))->toBe($expected);
    $method = 'show';
    $controller = new class($alternative) {
        public function __construct(private ResponseInterface $response) {}
        public function show(): ResponseInterface { return $this->response; }
    };
    expect($middleware->process($request, $next))->toBe($expected);
    $method = 'missing';
    expect($middleware->process($request, $next))->toBe($expected);
});

it('keeps the selected HTTP handler when its autoloader changes class and method references', function (bool $reversed): void {
    $target = new class {
        public static function selected(): ResponseInterface { return new \Nyholm\Psr7\Response(201); }
        public static function changed(): ResponseInterface { return new \Nyholm\Psr7\Response(410); }
    };
    $replacement = new class {
        public static function selected(): ResponseInterface { return new \Nyholm\Psr7\Response(202); }
        public static function changed(): ResponseInterface { return new \Nyholm\Psr7\Response(403); }
    };
    $alias = 'PendingInterceptedHandler_' . bin2hex(random_bytes(6));
    $owner = $alias;
    $method = 'selected';
    $route = $reversed ? [1 => &$method, 0 => &$owner] : [&$owner, &$method];
    $loader = static function (string $name) use ($alias, $target, $replacement, &$owner, &$method): void {
        if ($name === $alias) {
            class_alias($target::class, $alias);
            $owner = $replacement::class;
            $method = 'changed';
        }
    };
    $pipeline = $this->createMock(PipelineInterface::class);
    $pipeline->expects($this->once())->method('handle')->willReturnCallback(
        static fn (CallableContextInterface $context): ResponseInterface => ($context->getCallable())(),
    );
    spl_autoload_register($loader);
    try {
        $middleware = new InterceptedRouteHandlerMiddleware($route, $pipeline);
    } finally {
        spl_autoload_unregister($loader);
    }

    $response = $middleware->process(new \Nyholm\Psr7\ServerRequest('GET', '/'), $this->createStub(RequestHandlerInterface::class));
    expect($owner)->toBe($replacement::class)
        ->and($method)->toBe('changed')
        ->and($response->getStatusCode())->toBe(201);
})->with([false, true]);

it('rejects inaccessible HTTP handlers before entering the interceptor pipeline', function (): void {
    $target = new class {
        private function hidden(): void {}
    };
    $pipeline = $this->createMock(PipelineInterface::class);
    $pipeline->expects($this->never())->method('handle');

    expect(fn () => new InterceptedRouteHandlerMiddleware([$target, 'hidden'], $pipeline))
        ->toThrow(TypeError::class);
});
