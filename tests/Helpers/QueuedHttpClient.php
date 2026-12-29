<?php

namespace Perfbase\CakePHP\Tests\Helpers;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Answers each upload with the next queued result, or throws it.
 */
class QueuedHttpClient implements HttpClientInterface
{
    /** @var array<int, SubmitResult|\Throwable> */
    public array $results = [];

    /** @var array<int, string> */
    public array $bodies = [];

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->bodies[] = (string)$options['body'];
        $result = array_shift($this->results) ?? SubmitResult::success();

        if ($result instanceof \Throwable) {
            throw $result;
        }

        return $result;
    }
}
