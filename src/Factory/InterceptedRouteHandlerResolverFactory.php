<?php

declare(strict_types=1);

namespace Componenta\Http\Router\App\Factory;

use Componenta\Config\ContainerValue;
use Componenta\DI\CallableExecutorInterface;
use Componenta\Http\Responder;
use Componenta\Http\Router\App\Resolver\InterceptedRouteHandlerResolver;
use Componenta\Interceptor\PipelineInterface;

final readonly class InterceptedRouteHandlerResolverFactory
{
    public function __invoke(ContainerValue $container): InterceptedRouteHandlerResolver
    {
        $responder = $container->findLazyService(Responder::class);

        return new InterceptedRouteHandlerResolver(
            resolver: $container->service(CallableExecutorInterface::class),
            pipeline: $container->service(PipelineInterface::class),
            responder: $responder,
        );
    }
}
