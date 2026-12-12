<?php

declare(strict_types=1);

namespace Componenta\Http\Router\App\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Responder;
use Componenta\Http\Router\App\Resolver\InterceptedRouteHandlerResolver;
use Componenta\Interceptor\PipelineInterface;
use ReflectionClass;

final readonly class InterceptedRouteHandlerResolverFactory
{
    public function __invoke(ContainerValue $container): InterceptedRouteHandlerResolver
    {
        $responder = null;
        if ($container->has(Responder::class)) {
            // DI may know an autowiring candidate without its HTTP factories.
            // Interceptors and handlers returning PSR results do not need it.
            $reflection = new ReflectionClass(Responder::class);
            $responder = $reflection->newLazyProxy(static function () use ($container, $reflection): Responder {
                // An application registration may itself be a native lazy proxy.
                return $reflection->initializeLazyObject($container->service(Responder::class));
            });
        }

        return new InterceptedRouteHandlerResolver(
            resolver: $container->service(CallableExecutorInterface::class),
            pipeline: $container->service(PipelineInterface::class),
            responder: $responder,
        );
    }
}
