<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use PHPUnit\Framework\TestCase;
use Perfbase\SDK\FeatureFlags;

class PerfbaseConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        PerfbaseConfig::clearCache();
    }

    public function testDefaultsAreReturnedWhenNoConfigExists(): void
    {
        $config = PerfbaseConfig::get();

        $this->assertFalse($config['enabled']);
        $this->assertSame('https://ingress.perfbase.cloud', $config['api_url']);
        $this->assertSame(FeatureFlags::DefaultFlags, $config['flags']);
        $this->assertSame(['*'], $config['include']['http']);
        $this->assertSame([...range(200, 299), ...range(500, 599)], $config['profile_http_status_codes']);
    }

    public function testMergeAndWriteOverridesDefaults(): void
    {
        PerfbaseConfig::mergeAndWrite([
            'enabled' => true,
            'api_key' => 'test-key',
            'include' => [
                'console' => ['migrations*'],
            ],
        ]);

        $config = PerfbaseConfig::get();

        $this->assertTrue($config['enabled']);
        $this->assertSame('test-key', $config['api_key']);
        $this->assertSame(['migrations*'], $config['include']['console']);
        $this->assertSame(['*'], $config['include']['http']);
    }

    public function testSdkConfigContainsOnlySdkFields(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'api_url' => 'https://receiver.example.com',
            'timeout' => 15,
            'proxy' => 'http://proxy.example.com',
            'flags' => 123,
        ]);
        PerfbaseConfig::clearCache();

        $sdkConfig = PerfbaseConfig::sdkConfig();

        $this->assertSame('test-key', $sdkConfig['api_key']);
        $this->assertSame('https://receiver.example.com', $sdkConfig['api_url']);
        $this->assertSame(15, $sdkConfig['timeout']);
        $this->assertSame('http://proxy.example.com', $sdkConfig['proxy']);
        $this->assertSame(123, $sdkConfig['flags']);
    }

    public function testEnabledReflectsBooleanAndApiKeyPresence(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        $this->assertTrue(PerfbaseConfig::enabled());

        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => '',
            'include' => ['http' => 'invalid'],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertFalse(PerfbaseConfig::enabled());
        $this->assertSame([], PerfbaseConfig::includePatterns('http'));
    }

    public function testProfileHttpStatusCodesAreNormalized(): void
    {
        Configure::write('Perfbase', [
            'profile_http_status_codes' => [200, '201', 404, 'invalid'],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertSame([200, 201, 404], PerfbaseConfig::profileHttpStatusCodes());
    }

    public function testProfileHttpStatusCodesFallBackToDefaultWhenInvalid(): void
    {
        Configure::write('Perfbase', [
            'profile_http_status_codes' => 'invalid',
        ]);
        PerfbaseConfig::clearCache();

        $this->assertSame([...range(200, 299), ...range(500, 599)], PerfbaseConfig::profileHttpStatusCodes());
    }
}
