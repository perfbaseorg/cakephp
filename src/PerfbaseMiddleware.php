<?php

namespace Perfbase\CakePHP;

use Perfbase\CakePHP\Lifecycle\HttpRequestLifecycle;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class PerfbaseMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $lifecycle = new HttpRequestLifecycle($request);
        $lifecycle->startProfiling();

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $exception) {
            // Application exception: record it, finish the trace, and rethrow
            // the application's exception, never a profiling one.
            try {
                $lifecycle->setException($exception->getMessage());
                $lifecycle->stopProfiling();
            } catch (\Throwable $profilingError) {
                // Only reachable in debug mode; the application's exception wins.
            }

            throw $exception;
        }

        $lifecycle->setResponse($response);
        $lifecycle->stopProfiling();

        return $response;
    }
}
