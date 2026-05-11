<?php

namespace Perfbase\CakePHP\Tests\Integration;

use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Http\MiddlewareQueue;
use Mockery;
use Perfbase\CakePHP\PerfbaseMiddleware;
use Perfbase\CakePHP\PerfbasePlugin;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\PerfbaseLocator;
use Perfbase\CakePHP\Tests\Helpers\PerfbaseMockFactory;
use PHPUnit\Framework\TestCase;

class PerfbasePluginTest extends TestCase
{
    private ?string $temporaryConfigDir = null;

    protected function tearDown(): void
    {
        if ($this->temporaryConfigDir !== null) {
            $file = $this->temporaryConfigDir . DIRECTORY_SEPARATOR . 'perfbase.php';
            if (is_file($file)) {
                unlink($file);
            }
            @rmdir($this->temporaryConfigDir);
            $this->temporaryConfigDir = null;
        }

        PerfbasePlugin::resetForTests();
        Mockery::close();
        parent::tearDown();
    }

    public function testMiddlewareHookAddsPerfbaseMiddlewareWhenEnabled(): void
    {
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $queue = $plugin->middleware(new MiddlewareQueue());
        $middlewares = iterator_to_array($queue);

        $this->assertCount(1, $middlewares);
        $this->assertInstanceOf(PerfbaseMiddleware::class, $middlewares[0]);
    }

    public function testDisabledConfigRegistersNoMiddleware(): void
    {
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => false,
            'api_key' => null,
        ]);
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $queue = $plugin->middleware(new MiddlewareQueue());

        $this->assertCount(0, iterator_to_array($queue));
    }

    public function testServicesMethodIsNoOp(): void
    {
        $plugin = new PerfbasePlugin();

        $this->assertNull($plugin->services(Mockery::mock(ContainerInterface::class)));
    }

    public function testBootstrapOnlyRegistersOneConsoleListener(): void
    {
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $app = Mockery::mock(PluginApplicationInterface::class);
        $plugin->bootstrap($app);
        $plugin->bootstrap($app);

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldReceive('startTraceSpan')->once();
        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $command, ['args' => []]));

        $this->assertTrue(true);
    }

    public function testResetForTestsRemovesConsoleListener(): void
    {
        Configure::clear();
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'sample_rate' => 1.0,
            'include' => [
                'http' => ['*'],
                'console' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'console' => [],
            ],
            'log_errors' => false,
        ]);
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $perfbase = PerfbaseMockFactory::create();
        $perfbase->shouldNotReceive('startTraceSpan');
        PerfbaseLocator::setFactory(static function () use ($perfbase): \Perfbase\SDK\Perfbase {
            return $perfbase;
        });

        PerfbasePlugin::resetForTests();

        $command = new class {
            public function getName(): string
            {
                return 'cache clear';
            }
        };

        EventManager::instance()->dispatch(new Event('Command.beforeExecute', $command, ['args' => []]));

        $this->assertTrue(true);
    }

    public function testBootstrapHandlesNonArrayConfigByApplyingDefaults(): void
    {
        Configure::clear();
        Configure::write('Perfbase', 'invalid');
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $config = Configure::read('Perfbase');

        $this->assertIsArray($config);
        $this->assertArrayHasKey('enabled', $config);
    }

    public function testBootstrapLoadsAppPerfbaseConfigAndPreservesExplicitOverrides(): void
    {
        $this->writeAppConfigFile(<<<'PHP'
<?php

return [
    'Perfbase' => [
        'enabled' => true,
        'api_key' => 'file-key',
        'environment' => 'staging',
        'profile_http_status_codes' => [200, 404],
    ],
];
PHP
        );

        Configure::clear();
        Configure::write('Perfbase', [
            'api_key' => 'runtime-key',
            'app_version' => '1.2.3',
            'profile_http_status_codes' => [200, 422],
        ]);
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $config = Configure::read('Perfbase');

        $this->assertTrue($config['enabled']);
        $this->assertSame('runtime-key', $config['api_key']);
        $this->assertSame('staging', $config['environment']);
        $this->assertSame('1.2.3', $config['app_version']);
        $this->assertSame([200, 422], $config['profile_http_status_codes']);
    }

    public function testBootstrapHandlesMissingAppConfigFile(): void
    {
        $this->ensureConfigDirectory();

        Configure::clear();
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $config = Configure::read('Perfbase');

        $this->assertIsArray($config);
        $this->assertFalse($config['enabled']);
        $this->assertSame('production', $config['environment']);
    }

    public function testBootstrapIgnoresInvalidAppConfigFileContents(): void
    {
        $this->writeAppConfigFile(<<<'PHP'
<?php

return 'invalid';
PHP
        );

        Configure::clear();
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $config = Configure::read('Perfbase');

        $this->assertIsArray($config);
        $this->assertFalse($config['enabled']);
        $this->assertSame('production', $config['environment']);
    }

    public function testBootstrapLoadsFlatAppConfigArray(): void
    {
        $this->writeAppConfigFile(<<<'PHP'
<?php

return [
    'enabled' => true,
    'api_key' => 'flat-key',
    'environment' => 'testing',
];
PHP
        );

        Configure::clear();
        PerfbaseConfig::clearCache();

        $plugin = new PerfbasePlugin();
        $plugin->bootstrap(Mockery::mock(PluginApplicationInterface::class));

        $config = Configure::read('Perfbase');

        $this->assertTrue($config['enabled']);
        $this->assertSame('flat-key', $config['api_key']);
        $this->assertSame('testing', $config['environment']);
    }

    private function writeAppConfigFile(string $contents): void
    {
        $this->ensureConfigDirectory();

        file_put_contents($this->temporaryConfigDir . DIRECTORY_SEPARATOR . 'perfbase.php', $contents);
    }

    private function ensureConfigDirectory(): void
    {
        $this->temporaryConfigDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'perfbase-cakephp-config-tests';

        if (!is_dir($this->temporaryConfigDir)) {
            mkdir($this->temporaryConfigDir, 0777, true);
        }

        $file = $this->temporaryConfigDir . DIRECTORY_SEPARATOR . 'perfbase.php';
        if (is_file($file)) {
            unlink($file);
        }

        if (!defined('CONFIG')) {
            define('CONFIG', $this->temporaryConfigDir . DIRECTORY_SEPARATOR);
        }
    }
}
