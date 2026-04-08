<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Mockery;
use Perfbase\CakePHP\Lifecycle\QueueJobLifecycle;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class QueueJobLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
        ]);
        PerfbaseConfig::clearCache();
    }

    protected function tearDown(): void
    {
        PerfbaseLocator::clear();
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testQueueLifecycleIsExplicitlyInactiveInV1(): void
    {
        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');

        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $lifecycle = new QueueJobLifecycle();
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertTrue(true);
    }
}
