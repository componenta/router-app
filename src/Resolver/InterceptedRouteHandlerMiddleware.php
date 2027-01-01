<?php

declare(strict_types=1);

namespace Componenta\Http\Router\App\Resolver;

use Componenta\Http\Responder;
use Componenta\Http\Router\Resolver\CallableResolver;
use Componenta\Http\Router\Resolver\ResolvesHandlerResult;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\PipelineInterface;
use Componenta\Interceptor\Scope;
use Componenta\Reflection\CallableInspector;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatches a route handler through the HTTP-scoped interceptor pipeline.
 */
final readonly class InterceptedRouteHandlerMiddleware implements MiddlewareInterface
{
    use ResolvesHandlerResult;

    /** @var callable */
    private mixed $handler;

    /** @param callable|array{0: object|class-string, 1: non-empty-string} $handler */
    public function __construct(
        callable|array $handler,
        private PipelineInterface $pipeline,
        private ?Responder $responder = null,
    ) {
        // Inspect arrays before PHP's callable type check can autoload a class
        // and change the selected method through a caller-owned reference.
        $this->handler = is_array($handler)
            ? (CallableInspector::tryInspect($handler, deferAbstractDispatch: false)
                ?? throw new \TypeError('Route handler must be a valid PHP callable.'))
            : $handler;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = new CallableContext(
            $this->handler,
            CallableResolver::arguments($this->handler, $request, $handler),
            [
                ServerRequestInterface::class => $request,
                CallableContext::SCOPE_ATTRIBUTE => Scope::HTTP,
            ],
        );

        $result = $this->pipeline->handle($context);

        return $this->resolveResult($result, $request, $handler);
    }
}
