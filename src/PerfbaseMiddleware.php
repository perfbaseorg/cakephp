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
            $lifecycle->setResponse($response);

            return $response;
        } catch (\Throwable $exception) {
            $lifecycle->setException($exception->getMessage());
            throw $exception;
        } finally {
            $lifecycle->stopProfiling();
        }
    }
}
