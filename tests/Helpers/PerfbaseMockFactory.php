<?php

namespace Perfbase\CakePHP\Tests\Helpers;

use Mockery;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

class PerfbaseMockFactory
{
    public static function create(): Perfbase
    {
        $mock = Mockery::mock(Perfbase::class);
        $mock->shouldReceive('isExtensionAvailable')->byDefault()->andReturn(true);
        $mock->shouldReceive('startTraceSpan')->byDefault()->andReturnNull();
        $mock->shouldReceive('stopTraceSpan')->byDefault()->andReturn(true);
        $mock->shouldReceive('setAttribute')->byDefault()->andReturnNull();
        $mock->shouldReceive('submitTrace')->byDefault()->andReturn(SubmitResult::success());
        $mock->shouldReceive('reset')->byDefault()->andReturnNull();

        return $mock;
    }
}
